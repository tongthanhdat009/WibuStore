<?php

namespace Tests\Feature;

use App\Domain\Orders\CheckoutService;
use App\Domain\Orders\OrderService;
use App\Domain\Payments\PaymentService;
use App\Domain\Preorders\PreorderService;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PreorderCampaign;
use App\Models\PreorderReservation;
use App\Models\ProductVariant;
use Database\Seeders\DemoSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(DemoSeeder::class);
    }

    public function test_confirm_idempotent_and_webhook_replay_deduped(): void
    {
        $v = ProductVariant::where('sku', 'GSC-MEGUMI-18-STD')->firstOrFail();
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['variant_id' => $v->id, 'quantity' => 1]],
            'customer' => ['name' => 'P', 'email' => 'p@p.vn', 'phone' => '0901'],
            'payment_method' => 'bank_transfer',
            'addresses' => [['type' => 'shipping', 'recipient_name' => 'P', 'phone' => '0901', 'line1' => '1 Le Loi']],
        ], ['Idempotency-Key' => 'k-pay-1'])->assertCreated()->json('data');

        $payment = Payment::where('order_id', Order::where('public_id', $order['id'])->first()->id)->firstOrFail();
        $svc = app(PaymentService::class);
        $svc->confirm($payment->id, null);
        $svc->confirm($payment->id, null); // replay: no double count

        $fresh = Order::where('public_id', $order['id'])->first();
        $this->assertSame('paid', $fresh->payment_status);
        $this->assertSame($fresh->total_amount, $fresh->paid_amount);

        $r1 = $svc->handleWebhook('testpay', 'evt-1', ['payment_id' => $payment->id, 'status' => 'paid', 'amount' => 1]);
        $r2 = $svc->handleWebhook('testpay', 'evt-1', ['payment_id' => $payment->id, 'status' => 'paid', 'amount' => 1]);
        $this->assertFalse($r1['deduped']);
        $this->assertTrue($r2['deduped']);
        Http::assertNothingSent();
    }

    private function checkout(?PreorderCampaign $campaign = null): Order
    {
        $variant = ProductVariant::where('sku', 'GSC-MEGUMI-18-STD')->firstOrFail();
        $variant->update(['price_amount' => 400004]);

        return app(CheckoutService::class)->checkout([
            'checkout_type' => $campaign ? 'preorder' : 'regular',
            'items' => [[
                'variant_id' => $campaign?->variant_id ?? $variant->id,
                'quantity' => $campaign ? 1 : 3,
                'preorder_campaign_id' => $campaign?->id,
            ]],
            'customer' => ['name' => 'Buyer', 'email' => 'customer@example.test', 'phone' => '0912345678'],
            'payment_method' => 'bank_transfer',
            'coupon_code' => $campaign ? null : 'WIBU10',
        ], null, 'idem-'.uniqid());
    }

    public function test_webhook_checks_amount_and_settles_the_order_once(): void
    {
        $order = $this->checkout();
        $payment = $order->payments->sole();
        $event = ['event_id' => 'evt-1', 'payment_id' => $payment->id, 'status' => 'paid', 'amount' => 1110011];
        $url = '/api/v1/webhooks/payments/test';
        $this->postJson($url, ['amount' => 1] + $event)->assertStatus(409);
        $this->postJson($url, $event)->assertOk()->assertJsonPath('data.deduped', false);
        $this->postJson($url, $event)->assertOk()->assertJsonPath('data.deduped', true);
        $this->assertEquals(['status' => 'paid', 'amount' => 1110011], PaymentEvent::sole()->payload_redacted);
        $this->assertSame('evt-1', $payment->fresh()->provider_reference);
        $this->assertSame(1110011, $order->refresh()->paid_amount);
        $this->assertSame('paid', $order->payment_status);
        Http::assertNothingSent();
    }

    public function test_rolled_back_payment_leaves_the_order_unpaid(): void
    {
        $order = $this->checkout();
        DB::beginTransaction();
        try {
            app(PaymentService::class)->confirm($order->payments->sole()->id, null);
        } finally {
            DB::rollBack();
        }
        $this->assertSame('unpaid', $order->fresh()->payment_status);
        Http::assertNothingSent();
    }

    public function test_cancel_before_payment_blocks_late_events_and_releases_stock(): void
    {
        $order = $this->checkout();
        app(OrderService::class)->transition($order, 'cancelled', null);
        $this->postJson('/api/v1/webhooks/payments/test', [
            'event_id' => 'late', 'payment_id' => $order->payments->sole()->id, 'status' => 'paid',
        ])->assertStatus(409);

        $this->assertSame(0, $order->fresh()->paid_amount);
        $this->assertSame(0, InventoryLevel::where('variant_id', $order->items->sole()->variant_id)->sole()->reserved);
        Http::assertNothingSent();
    }

    public function test_cancel_after_payment_preserves_the_payment_until_refunded(): void
    {
        $order = $this->checkout();
        app(PaymentService::class)->confirm($order->payments->sole()->id, null);
        app(OrderService::class)->cancel($order, null);
        $this->assertSame('cancelled', $order->refresh()->order_status);
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame(1110011, $order->paid_amount);
        $this->assertFalse($order->payments()->where('kind', 'refund')->exists());
        Http::assertNothingSent();
    }

    public function test_partial_then_full_refund_updates_the_net_amount_once(): void
    {
        $order = $this->checkout();
        $payments = app(PaymentService::class);
        $payments->confirm($order->payments->sole()->id, null, 'transfer');
        $refund = $order->payments()->create(['kind' => 'refund', 'amount' => 110011, 'method' => 'bank_transfer']);
        $payments->confirm($refund->id, null);
        $this->assertSame(1000000, $order->refresh()->paid_amount);
        $this->assertSame('partially_refunded', $order->payment_status);

        $rest = $order->payments()->create(['kind' => 'refund', 'amount' => 1000000, 'method' => 'bank_transfer']);
        $payments->confirm($rest->id, null);
        $payments->confirm($rest->id, null);
        $this->assertSame(0, $order->refresh()->paid_amount);
        $this->assertSame('refunded', $order->payment_status);
        Http::assertNothingSent();
    }

    public function test_preorder_is_paid_only_after_both_deposit_and_balance_are_received(): void
    {
        $order = $this->checkout(PreorderCampaign::firstOrFail());
        $payments = app(PaymentService::class);
        $payments->confirm($order->payments->sole()->id, null);
        $this->assertSame(1000000, $order->refresh()->paid_amount);
        $this->assertSame('partially_paid', $order->payment_status);

        app(PreorderService::class)->markBalanceDue(PreorderReservation::sole()->id, null);
        $payments->confirm($order->payments()->where('kind', 'balance')->sole()->id, null, 'balance');
        $this->assertSame(8900000, $order->refresh()->paid_amount);
        $this->assertSame('paid', $order->payment_status);
        Http::assertNothingSent();
    }
}
