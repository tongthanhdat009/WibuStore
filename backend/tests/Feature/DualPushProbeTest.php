<?php

namespace Tests\Feature;

use App\Domain\Payments\PaymentService;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductVariant;
use Database\Seeders\DemoSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DualPushProbeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(DemoSeeder::class);
        config([
            'odoo.url' => 'http://odoo-direct.test',
            'odoo.channel_key' => 'test-key',
            'odoo.channel_code' => 'wibu',
            'services.odoo.connector_url' => 'http://odoo-legacy.test',
            'services.odoo.webhook_secret' => 'test-secret',
        ]);
        Http::fake([
            'odoo-direct.test/*' => Http::response(['success' => true], 200),
            'odoo-legacy.test/*' => Http::response(['ok' => true], 200),
        ]);
    }

    public function test_only_the_direct_channel_fires_after_payment_when_both_are_configured(): void
    {
        $v = ProductVariant::where('sku', 'GSC-MEGUMI-18-STD')->firstOrFail();
        $res = $this->postJson('/api/v1/orders', [
            'items' => [['variant_id' => $v->id, 'quantity' => 1]],
            'customer' => ['name' => 'T', 'email' => 't@t.vn', 'phone' => '0901'],
            'payment_method' => 'cod',
            'addresses' => [['type' => 'shipping', 'recipient_name' => 'T', 'phone' => '0901', 'line1' => '1 LL']],
        ], ['Idempotency-Key' => 'k-dual-1']);
        $res->assertCreated();
        $orderNumber = $res->json('data.order_number');

        Http::assertNothingSent();
        $order = Order::where('order_number', $orderNumber)->firstOrFail();
        $payment = Payment::where('order_id', $order->id)->firstOrFail();
        app(PaymentService::class)->confirm($payment->id, null);
        app(PaymentService::class)->confirm($payment->id, null);

        Http::assertSent(fn ($r) => str_contains($r->url(), 'odoo-direct.test/api/channel/order_push')
            && str_contains($r->body(), $orderNumber));

        Http::assertSentCount(1);
    }
}
