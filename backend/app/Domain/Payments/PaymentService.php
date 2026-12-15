<?php

namespace App\Domain\Payments;

use App\Domain\Preorders\PreorderService;
use App\Jobs\PushOrderToOdoo;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEvent;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    public function confirm(int $paymentId, ?int $actorId, ?string $providerRef = null): Payment
    {
        return DB::transaction(function () use ($paymentId, $actorId, $providerRef) {
            $payment = Payment::where('id', $paymentId)->lockForUpdate()->firstOrFail();
            if (in_array($payment->status, ['confirmed', 'refunded'], true)) {
                return $payment;
            }
            if ($payment->status !== 'pending') {
                abort(response()->json(['error' => ['code' => 'INVALID_STATE', 'message' => 'Payment khong o trang thai pending']], 409));
            }
            if ($providerRef && Payment::where('provider', $payment->provider)->where('provider_reference', $providerRef)->exists()) {
                abort(response()->json(['error' => ['code' => 'INVALID_STATE', 'message' => 'Trung provider reference']], 409));
            }
            $this->settle($payment, $providerRef, $actorId);
            ActivityLog::record('payment.confirmed', 'payment', (string) $payment->id, [], ['order_id' => $payment->order_id, 'amount' => $payment->amount], $actorId);

            return $payment->fresh();
        });
    }

    public function reject(int $paymentId, ?int $actorId, string $reason): Payment
    {
        return DB::transaction(function () use ($paymentId, $actorId, $reason) {
            $payment = Payment::where('id', $paymentId)->lockForUpdate()->firstOrFail();
            if ($payment->status !== 'pending') {
                abort(response()->json(['error' => ['code' => 'INVALID_STATE', 'message' => 'Payment khong o trang thai pending']], 409));
            }
            $payment->update(['status' => 'failed', 'reject_reason' => $reason]);
            ActivityLog::record('payment.rejected', 'payment', (string) $payment->id, [], ['reason' => $reason], $actorId);

            return $payment->fresh();
        });
    }

    public function handleWebhook(string $provider, string $eventId, array $payload): array
    {
        return DB::transaction(function () use ($provider, $eventId, $payload) {
            $paymentId = $payload['payment_id'] ?? null;
            $payment = $paymentId ? Payment::whereKey($paymentId)->lockForUpdate()->first() : null;
            $event = PaymentEvent::firstOrCreate(['provider' => $provider, 'event_id' => $eventId], [
                'payment_id' => $payment?->id,
                'payload_redacted' => ['status' => $payload['status'] ?? null, 'amount' => $payload['amount'] ?? null],
                'processing_status' => 'processed',
            ]);
            if (! $event->wasRecentlyCreated) {
                return ['deduped' => true, 'event_id' => $eventId];
            }
            if ($payment?->status === 'pending' && in_array($payload['status'] ?? null, ['paid', 'refunded'], true)) {
                $expected = $payment->kind === 'refund' ? 'refunded' : 'paid';
                if ($payload['status'] !== $expected || (isset($payload['amount']) && (int) $payload['amount'] !== (int) $payment->amount)) {
                    abort(response()->json(['error' => ['code' => 'INVALID_STATE', 'message' => 'Giao dich khong khop thanh toan']], 409));
                }
                $this->settle($payment, $eventId, null);
            }
            ActivityLog::record('payment.webhook', 'payment_event', $event->event_id, [], ['provider' => $provider, 'payment_id' => $paymentId, 'status' => $payload['status'] ?? null]);

            return ['deduped' => false, 'event_id' => $event->event_id];
        });
    }

    private function settle(Payment $payment, ?string $providerRef, ?int $actorId): void
    {
        $order = Order::whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
        $refund = $payment->kind === 'refund';
        if ($refund && ($payment->amount <= 0 || $payment->amount > $order->paid_amount)) {
            abort(response()->json(['error' => ['code' => 'INVALID_STATE', 'message' => 'So tien hoan khong hop le']], 409));
        }
        if (! $refund && in_array($order->order_status, ['cancelled', 'expired'], true)) {
            abort(response()->json(['error' => ['code' => 'INVALID_STATE', 'message' => 'Don da huy hoac het han']], 409));
        }
        $payment->update([
            'status' => $refund ? 'refunded' : 'confirmed',
            'confirmed_at' => now(),
            'confirmed_by' => $actorId,
            'provider_reference' => $providerRef ?? $payment->provider_reference,
        ]);
        $this->updateTotals($order);
        $this->syncPreorder($payment);
    }

    public function syncPreorder(Payment $payment): void
    {
        if ($payment->kind === 'deposit') {
            app(PreorderService::class)->markDepositPaid($payment->order_id);
        } elseif ($payment->kind === 'balance') {
            app(PreorderService::class)->markBalancePaid($payment->order_id);
        }
    }

    public function reconcile(int $orderId): void
    {
        DB::transaction(function () use ($orderId) {
            $this->updateTotals(Order::whereKey($orderId)->lockForUpdate()->firstOrFail());
        });
    }

    private function updateTotals(Order $order): void
    {
        $paid = (int) $order->payments()->where('status', 'confirmed')->whereIn('kind', ['full', 'deposit', 'balance'])->sum('amount');
        $refunded = (int) $order->payments()->where('status', 'refunded')->where('kind', 'refund')->sum('amount');
        $net = max(0, $paid - $refunded);
        $status = match (true) {
            $refunded > 0 => $net === 0 ? 'refunded' : 'partially_refunded',
            $net === 0 => 'unpaid',
            $net >= $order->total_amount => 'paid',
            default => 'partially_paid',
        };
        $order->update(['paid_amount' => $net, 'payment_status' => $status]);
        if ($order->wasChanged('payment_status') && in_array($status, ['paid', 'refunded'], true)) {
            PushOrderToOdoo::schedule($order->id);
        }
    }
}
