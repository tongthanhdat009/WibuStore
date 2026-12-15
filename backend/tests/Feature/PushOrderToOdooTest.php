<?php

namespace Tests\Feature;

use App\Domain\Orders\CheckoutService;
use App\Domain\Orders\OrderService;
use App\Domain\Payments\PaymentService;
use App\Jobs\PushOrderToOdoo;
use App\Models\OdooSyncLog;
use App\Models\Order;
use App\Models\ProductVariant;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PushOrderToOdooTest extends TestCase
{
    use RefreshDatabase;

    private ResponseSequence $responses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
        config([
            'odoo.url' => 'http://odoo-direct.test',
            'odoo.channel_key' => 'test-key',
            'odoo.channel_code' => 'wibu',
        ]);
        Http::preventStrayRequests();
        $this->responses = Http::fakeSequence('odoo-direct.test/*')->whenEmpty(Http::response(['success' => true]));
    }

    private function placeOrder(): Order
    {
        $variantId = ProductVariant::where('sku', 'GSC-MEGUMI-18-STD')->value('id');

        return app(CheckoutService::class)->checkout([
            'items' => [['variant_id' => $variantId, 'quantity' => 2]],
            'customer' => ['name' => 'Tester', 'email' => 't@t.vn', 'phone' => '0901'],
            'payment_method' => 'cod',
            'addresses' => [['type' => 'shipping', 'recipient_name' => 'Tester', 'phone' => '0901', 'line1' => '1 Le Loi']],
        ], null, 'idem-'.uniqid());
    }

    public function test_job_pushes_contract_payload(): void
    {
        $order = $this->placeOrder();

        (new PushOrderToOdoo($order->id))->handle();
        Http::assertNothingSent();
        app(PaymentService::class)->confirm($order->payments->first()->id, null);
        (new PushOrderToOdoo($order->id))->handle();
        Http::assertSentCount(1);

        Http::assertSent(function ($req) use ($order) {
            $body = $req->data();

            return $req->url() === 'http://odoo-direct.test/api/channel/order_push'
                && $req->header('X-Channel-Key') === ['test-key']
                && $body['channel_code'] === 'wibu'
                && $body['external_id'] === $order->order_number
                && $body['items'][0]['qty'] === 2
                && $body['customer']['email'] === 't@t.vn'
                && $body['payment_method'] === 'cod';
        });
    }

    public function test_rejected_push_throws_for_retry(): void
    {
        $this->responses->pushStatus(500)->pushStatus(500);
        $order = $this->placeOrder();
        app(PaymentService::class)->confirm($order->payments->first()->id, null);
        $this->assertSame('paid', $order->fresh()->payment_status);
        Http::assertSentCount(1);

        $this->expectException(\RuntimeException::class);
        (new PushOrderToOdoo($order->id))->handle();
    }

    public function test_a_rolled_back_payment_never_reaches_odoo(): void
    {
        $order = $this->placeOrder();
        DB::beginTransaction();
        try {
            app(PaymentService::class)->confirm($order->payments->first()->id, null);
            Http::assertNothingSent();
        } finally {
            DB::rollBack();
        }
        $this->assertSame('unpaid', $order->fresh()->payment_status);
        Http::assertNothingSent();
    }

    public function test_retry_skips_a_sale_cancelled_after_a_rejection(): void
    {
        $this->responses->pushStatus(422);
        $order = $this->placeOrder();
        app(PaymentService::class)->confirm($order->payments->first()->id, null);
        $log = OdooSyncLog::where('status', 'rejected')->sole();
        app(OrderService::class)->cancel($order, null);
        $this->assertNull((new PushOrderToOdoo($order->id))->send($log));
        Http::assertSentCount(1);
    }

    public function test_cancel_retries_a_failed_lookup_after_the_sale_response_was_lost(): void
    {
        $order = $this->placeOrder();
        $this->responses->pushFailedConnection('Timeout')->pushStatus(503)
            ->push(['success' => true, 'data' => ['external_id' => $order->order_number, 'stage' => 'draft']]);
        app(PaymentService::class)->confirm($order->payments->first()->id, null);
        app(OrderService::class)->cancel($order, null);

        $event = $order->order_number.':cancelled';
        $this->assertDatabaseHas('odoo_sync_logs', ['event_id' => $event, 'status' => 'failed']);
        $job = new PushOrderToOdoo($order->id);
        $job->handle();
        $job->handle();

        $url = "http://odoo-direct.test/api/v1/channel/order/{$order->order_number}";
        Http::assertSentInOrder([
            'http://odoo-direct.test/api/channel/order_push',
            fn ($req) => $req->method() === 'GET' && $req->url() === $url.'?channel_code=wibu',
            fn ($req) => $req->method() === 'GET' && $req->url() === $url.'?channel_code=wibu',
            fn ($req) => $req->method() === 'POST' && $req->url() === $url.'/cancel' && $req['channel_code'] === 'wibu',
        ]);
        $this->assertDatabaseHas('odoo_sync_logs', ['event_id' => $event, 'status' => 'success']);
    }

    public function test_refund_after_a_gateway_failure_uses_one_lookup_and_the_matching_posted_invoice(): void
    {
        $order = $this->placeOrder();
        $this->responses->pushStatus(502)->push(['success' => true, 'data' => [
            'external_id' => $order->order_number, 'stage' => 'paid', 'currency' => 'VND',
            'invoices' => [['state' => 'posted', 'name' => 'INV/2', 'amount_total' => $order->total_amount]],
        ]]);
        $payments = app(PaymentService::class);
        $payments->confirm($order->payments->first()->id, null);
        $refund = $order->payments()->create(['kind' => 'refund', 'amount' => $order->total_amount, 'method' => 'cod']);
        $payments->confirm($refund->id, null);
        (new PushOrderToOdoo($order->id))->handle();

        Http::assertSentInOrder([
            'http://odoo-direct.test/api/channel/order_push',
            fn ($req) => $req->method() === 'GET' && str_ends_with($req->url(), "/order/{$order->order_number}?channel_code=wibu"),
            fn ($req) => str_ends_with($req->url(), "/order/{$order->order_number}/refund")
                && $req['invoice'] === 'INV/2' && $req['post'] === false,
        ]);
    }

    public function test_explicit_not_found_skips_a_cancel_after_an_uncertain_sale(): void
    {
        $order = $this->placeOrder();
        $this->responses->pushStatus(504)->push(['success' => false, 'error' => ['code' => 'not_found']], 404);
        app(PaymentService::class)->confirm($order->payments->first()->id, null);
        app(OrderService::class)->cancel($order, null);

        Http::assertSentCount(2);
        Http::assertSent(fn ($req) => $req->method() === 'GET');
        $this->assertDatabaseMissing('odoo_sync_logs', ['event_id' => $order->order_number.':cancelled']);
    }

    public function test_unrecognised_404_and_mismatched_order_remain_retryable_without_cancelling(): void
    {
        $order = $this->placeOrder();
        $this->responses->pushStatus(504)->pushStatus(404)
            ->push(['success' => true, 'data' => ['external_id' => 'OTHER', 'stage' => 'draft']]);
        app(PaymentService::class)->confirm($order->payments->first()->id, null);
        app(OrderService::class)->cancel($order, null);
        $log = OdooSyncLog::where('event_id', $order->order_number.':cancelled')->sole();
        $this->assertSame('failed', $log->status);
        $retry = (new PushOrderToOdoo($order->id))->send($log);
        $this->assertSame('failed', $retry->status);
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($req) => str_ends_with($req->url(), '/cancel'));
    }

    public function test_cancel_during_a_timed_out_push_is_rechecked_after_the_push_finishes(): void
    {
        $order = $this->placeOrder();
        $this->responses->pushResponse(function () use ($order) {
            app(OrderService::class)->cancel($order, null);

            return Http::response([], 504);
        })->push(['success' => false, 'error' => ['code' => 'not_found']], 404)
            ->push(['success' => true, 'data' => ['external_id' => $order->order_number, 'stage' => 'draft']]);
        app(PaymentService::class)->confirm($order->payments->first()->id, null);

        Http::assertSentCount(4);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), "/order/{$order->order_number}/cancel"));
    }
}
