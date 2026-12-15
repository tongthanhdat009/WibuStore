<?php

namespace Tests\Feature;

use App\Domain\Orders\CheckoutService;
use App\Domain\Orders\OrderService;
use App\Domain\Payments\PaymentService;
use App\Domain\Preorders\PreorderService;
use App\Jobs\PushOrderToOdoo;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\PaymentEvent;
use App\Models\PreorderCampaign;
use App\Models\PreorderReservation;
use App\Models\ProductVariant;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OdooSnapshotsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/internal/odoo/snapshots';

    private const HEADERS = ['X-Channel-Key' => 'test-key'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
        config(['odoo.url' => 'http://odoo.test', 'odoo.channel_key' => 'test-key', 'odoo.channel_code' => 'wibu']);
        Http::preventStrayRequests();
        Http::fake(['odoo.test/*' => function ($request) {
            if ($request->method() === 'GET') {
                return Http::response(['success' => true, 'data' => [
                    'external_id' => basename(parse_url($request->url(), PHP_URL_PATH)),
                    'currency' => 'VND',
                    'stage' => 'paid',
                    'invoices' => [['state' => 'posted', 'name' => 'INV/1', 'amount_total' => 1110011]],
                ]]);
            }

            return Http::response(['success' => true]);
        }]);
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

    public function test_channel_key_is_mandatory_and_cursor_and_page_size_are_validated(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->getJson(self::URL, ['X-Channel-Key' => 'wrong'])->assertUnauthorized();
        $this->getJson(self::URL.'?after=-1', self::HEADERS)->assertUnprocessable();
        $this->getJson(self::URL.'?limit=0', self::HEADERS)->assertUnprocessable();
        config(['odoo.channel_key' => '']);
        $this->getJson(self::URL, ['X-Channel-Key' => ''])->assertUnauthorized();
    }

    public function test_snapshots_are_cursor_ordered_and_match_the_captured_total_without_customer_fields(): void
    {
        $first = $this->checkout();
        $second = $this->checkout();
        $payment = $first->payments->first();
        $event = ['event_id' => 'evt-1', 'payment_id' => $payment->id, 'status' => 'paid', 'amount' => 1110011];
        $url = '/api/v1/webhooks/payments/test';
        $this->postJson($url, ['amount' => 1] + $event)->assertStatus(409);
        Http::assertNothingSent();
        $this->postJson($url, $event)->assertOk()->assertJsonPath('data.deduped', false);
        $this->postJson($url, $event)->assertOk()->assertJsonPath('data.deduped', true);
        $this->assertEquals(['status' => 'paid', 'amount' => 1110011], PaymentEvent::sole()->payload_redacted);

        $this->getJson(self::URL.'?after=0&limit=1', self::HEADERS)->assertOk()->assertExactJson([
            'items' => [[
                'id' => $first->id, 'external_id' => $first->order_number,
                'ordered_at' => $first->placed_at->toIso8601String(), 'status' => 'paid',
                'gross' => 1200012, 'discount' => 120001, 'services' => 30000,
                'paid' => 1110011, 'refunded' => 0, 'payment_method' => 'bank', 'transaction_id' => 'evt-1',
            ]],
            'has_more' => true,
        ]);
        $this->getJson(self::URL.'?after='.$first->id, self::HEADERS)->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $second->id)
            ->assertJsonPath('items.0.status', 'pending')->assertJsonPath('items.0.paid', 0)
            ->assertJsonPath('has_more', false);
        $this->getJson(self::URL.'?after='.$second->id, self::HEADERS)
            ->assertExactJson(['items' => [], 'has_more' => false]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => $req['payment_method'] === 'bank' && $req['external_id'] === $first->order_number
            && $req['items'] === [
                ['sku' => 'GSC-MEGUMI-18-STD', 'qty' => 1, 'price_vnd' => 370003],
                ['sku' => 'GSC-MEGUMI-18-STD', 'qty' => 2, 'price_vnd' => 370004],
            ]);
    }

    public function test_cancel_before_payment_blocks_late_events_and_releases_stock(): void
    {
        $order = $this->checkout();
        app(OrderService::class)->transition($order, 'cancelled', null);
        $this->postJson('/api/v1/webhooks/payments/test', [
            'event_id' => 'late', 'payment_id' => $order->payments->first()->id, 'status' => 'paid',
        ])->assertStatus(409);
        (new PushOrderToOdoo($order->id))->handle();

        $this->assertSame(0, $order->fresh()->paid_amount);
        $this->assertSame(0, InventoryLevel::where('variant_id', $order->items->first()->variant_id)->sole()->reserved);
        $this->getJson(self::URL, self::HEADERS)->assertJsonPath('items.0.status', 'cancelled')
            ->assertJsonPath('items.0.refunded', 0);
        Http::assertNothingSent();
    }

    public function test_cancel_after_payment_never_invents_a_refund_or_recreates_the_order(): void
    {
        $order = $this->checkout();
        app(PaymentService::class)->confirm($order->payments->first()->id, null);
        app(OrderService::class)->cancel($order, null);
        (new PushOrderToOdoo($order->id))->handle();
        Http::assertSentCount(2);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), "/order/{$order->order_number}/cancel")
            && $req['channel_code'] === 'wibu');
        $this->getJson(self::URL, self::HEADERS)->assertJsonPath('items.0.status', 'cancelled')
            ->assertJsonPath('items.0.paid', 1110011)->assertJsonPath('items.0.refunded', 0);
    }

    public function test_only_a_full_refund_requests_a_credit_note_for_the_matching_posted_invoice(): void
    {
        $order = $this->checkout();
        $payments = app(PaymentService::class);
        $payments->confirm($order->payments->first()->id, null, 'transfer');
        $refund = $order->payments()->create(['kind' => 'refund', 'amount' => 110011, 'method' => 'bank_transfer']);
        $payments->confirm($refund->id, null);
        $this->assertSame(1000000, $order->fresh()->paid_amount);
        $this->assertSame('partially_refunded', $order->fresh()->payment_status);
        $this->getJson(self::URL, self::HEADERS)->assertJsonPath('items.0.status', 'partial_refund')
            ->assertJsonPath('items.0.paid', 1110011)->assertJsonPath('items.0.refunded', 110011);
        Http::assertSentCount(1);

        $rest = $order->payments()->create(['kind' => 'refund', 'amount' => 1000000, 'method' => 'bank_transfer']);
        $payments->confirm($rest->id, null);
        $payments->confirm($rest->id, null);
        $this->assertSame(0, $order->fresh()->paid_amount);
        $this->assertSame('refunded', $order->fresh()->payment_status);
        $this->getJson(self::URL, self::HEADERS)->assertJsonPath('items.0.status', 'refunded')
            ->assertJsonPath('items.0.paid', 1110011)->assertJsonPath('items.0.refunded', 1110011)
            ->assertJsonPath('items.0.transaction_id', 'transfer');
        Http::assertSentCount(3);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), "/order/{$order->order_number}/refund")
            && $req['invoice'] === 'INV/1' && $req['post'] === false);
    }

    public function test_deposit_and_balance_are_one_sale_only_when_both_are_received(): void
    {
        $order = $this->checkout(PreorderCampaign::firstOrFail());
        $payments = app(PaymentService::class);
        $payments->confirm($order->payments->first()->id, null);
        $this->assertSame(1000000, $order->fresh()->paid_amount);
        $this->assertSame('partially_paid', $order->fresh()->payment_status);
        $this->getJson(self::URL, self::HEADERS)->assertJsonPath('items.0.status', 'pending')
            ->assertJsonPath('items.0.paid', 1000000);
        Http::assertNothingSent();

        app(PreorderService::class)->markBalanceDue(PreorderReservation::sole()->id, null);
        $payments->confirm($order->payments()->where('kind', 'balance')->sole()->id, null, 'balance');
        $this->assertSame(8900000, $order->fresh()->paid_amount);
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->getJson(self::URL, self::HEADERS)->assertJsonPath('items.0.transaction_id', 'balance')
            ->assertJsonPath('items.0.paid', 8900000);
        Http::assertSentCount(1);
    }
}
