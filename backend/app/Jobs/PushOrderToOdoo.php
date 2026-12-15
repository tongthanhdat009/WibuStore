<?php

namespace App\Jobs;

use App\Domain\Odoo\OdooHookService;
use App\Domain\Odoo\OdooOrderPayload;
use App\Models\OdooSyncLog;
use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PushOrderToOdoo implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @return array<int> */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function __construct(public int $orderId) {}

    public static function schedule(int $orderId): void
    {
        DB::afterCommit(function () use ($orderId) {
            try {
                if (filled(config('odoo.channel_key'))) {
                    self::dispatch($orderId);

                    return;
                }
                $secret = config('services.odoo.webhook_secret');
                if (blank($secret) || $secret === 'change-me') {
                    return;
                }
                $order = Order::whereKey($orderId)->where('payment_status', 'paid')
                    ->whereNotIn('order_status', ['cancelled', 'expired'])->first();
                if ($order) {
                    OdooHookService::firePaid($order);
                }
            } catch (\Throwable $e) {
                Log::warning('Odoo dispatch failed: '.$e->getMessage(), ['order' => $orderId]);
            }
        });
    }

    public function handle(): void
    {
        $log = $this->send();
        if ($log && $log->status !== 'success') {
            throw new \RuntimeException($log->error);
        }
    }

    /** Re-read the order so queued jobs and admin retries cannot revive a cancelled sale. */
    public function send(?OdooSyncLog $retry = null): ?OdooSyncLog
    {
        $order = Order::with(['items', 'payments'])->find($this->orderId);
        if (! $order || blank(config('odoo.channel_key'))) {
            return null;
        }
        $snapshot = OdooOrderPayload::snapshot($order);
        $status = $snapshot['status'];
        if (! in_array($status, ['paid', 'cancelled', 'refunded'], true)) {
            return null;
        }
        if ($status === 'paid' && $order->payment_status !== 'paid') {
            return null;
        }
        $event = $status === 'paid' ? $order->order_number : $order->order_number.':'.$status;
        $logs = OdooSyncLog::where('order_id', $order->id);
        if ((clone $logs)->where('event_id', $event)->where('status', 'success')->exists()) {
            return null;
        }

        $uncertain = false;
        if ($status !== 'paid') {
            // A timeout or gateway failure can hide a committed sale. Exclude definitive client rejections.
            $sales = $logs->where('event_id', $order->order_number)->where('endpoint', 'like', '%/channel/order_push')
                ->where(fn ($query) => $query->where('status', '!=', 'rejected')
                    ->orWhereNotBetween('http_status', [400, 499])->orWhereIn('http_status', [408, 409]))
                ->pluck('status');
            if ($sales->isEmpty()) {
                return null;
            }
            $uncertain = ! $sales->contains('success');
        }

        $attempt = [
            'direction' => $retry ? 'retry' : 'push',
            'event_id' => $event,
            'order_id' => $order->id,
            'attempts' => $retry ? $retry->attempts + 1 : $this->attempts(),
            'actor_user_id' => $retry ? auth()->id() : null,
        ];
        $log = null;
        $started = microtime(true);
        $channel = ['channel_code' => config('odoo.channel_code')];
        $base = rtrim((string) config('odoo.url'), '/');
        $orderUrl = $base.'/api/v1/channel/order/'.rawurlencode($order->order_number);
        $endpoint = match ($status) {
            'paid' => $base.'/api/channel/order_push',
            'cancelled' => $orderUrl.'/cancel',
            'refunded' => $orderUrl.'/refund',
        };
        $payload = $channel;
        $response = null;
        $error = null;
        $client = Http::withHeaders(['X-Channel-Key' => config('odoo.channel_key')])
            ->timeout((int) config('odoo.timeout', 10));
        try {
            if ($uncertain || $status === 'refunded') {
                $remote = $this->lookupOrder($client, $orderUrl, $snapshot['external_id']);
                if ($uncertain && $remote === null) {
                    return null;
                }
                if ($remote === null) {
                    throw new \RuntimeException('Confirmed Odoo order not found.');
                }
            }
            if ($status === 'paid') {
                $payload = OdooOrderPayload::direct($order, $snapshot);
                // Preserve evidence of the attempt even if the worker dies before recording the response.
                $log = OdooSyncLog::record($attempt + ['endpoint' => $endpoint, 'payload' => $payload]);
            } elseif ($status === 'refunded') {
                $invoice = $this->refundInvoice($remote, $snapshot['refunded']);
                if ($invoice === null) {
                    $endpoint = $orderUrl.'/cancel';
                } else {
                    $payload += ['invoice' => $invoice, 'post' => false, 'reason' => 'WibuStore '.$order->order_number];
                }
            }
            $response = $client->post($endpoint, $payload);
            if (! $response->successful() || $response->json('success') !== true) {
                $error = 'Odoo push rejected: HTTP '.$response->status();
            }
        } catch (\Throwable $e) {
            $error = 'Odoo push failed: '.$e->getMessage();
        }

        $result = [
            'status' => $error === null ? 'success' : ($response ? 'rejected' : 'failed'),
            'http_status' => $response?->status(),
            'response_body' => $response ? mb_substr($response->body(), 0, 2000) : null,
            'error' => $error ? mb_substr($error, 0, 2000) : null,
            'duration_ms' => (int) ((microtime(true) - $started) * 1000),
        ];
        if ($log) {
            $log->update($result);
        } else {
            $log = OdooSyncLog::record($attempt + $result + ['endpoint' => $endpoint, 'payload' => $payload]);
        }

        // A concurrent cancellation can see not_found while order_push is still in flight.
        if ($status === 'paid' && Order::whereKey($order->id)
            ->where(fn ($query) => $query->whereIn('order_status', ['cancelled', 'expired'])->orWhere('payment_status', 'refunded'))->exists()) {
            self::schedule($order->id);
        }

        return $log;
    }

    private function lookupOrder(PendingRequest $client, string $orderUrl, string $externalId): ?array
    {
        $remote = $client->get($orderUrl, ['channel_code' => config('odoo.channel_code')]);
        $code = $remote->json('error.code') ?? $remote->json('code') ?? $remote->json('error');
        if ($remote->notFound() && $code === 'not_found') {
            return null;
        }
        if (! $remote->successful() || $remote->json('success') !== true || $remote->json('data.external_id') !== $externalId) {
            throw new \RuntimeException('Invalid Odoo order response: HTTP '.$remote->status());
        }

        return $remote->json('data');
    }

    /** A quotation can be cancelled. A credit note requires one matching posted invoice. */
    private function refundInvoice(array $remote, int $refunded): ?string
    {
        if (in_array($remote['stage'] ?? null, ['draft', 'cancel'], true)) {
            return null;
        }
        $invoices = collect($remote['invoices'] ?? [])->where('state', 'posted');
        $invoice = $invoices->first();
        $amount = $invoice['amount_total'] ?? null;
        if ($invoices->count() !== 1 || empty($invoice['name']) || ($remote['currency'] ?? null) !== 'VND'
            || (! is_int($amount) && ! is_float($amount)) || $amount != $refunded) {
            throw new \RuntimeException('Odoo refund requires one matching posted invoice.');
        }

        return $invoice['name'];
    }
}
