<?php

namespace Tests\Feature;

use App\Domain\Odoo\OdooStockPull;
use App\Models\InventoryLevel;
use App\Models\ProductVariant;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OdooStockPullTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $variant;

    private InventoryLevel $level;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
        $this->variant = ProductVariant::orderBy('id')->firstOrFail();
        $this->level = $this->variant->inventoryLevels()->firstOrFail();
        config(['odoo.url' => 'http://odoo.test', 'odoo.channel_key' => 'test-key', 'odoo.channel_code' => 'wibu']);
        Http::preventStrayRequests();
    }

    private function firstSkuResponses(): ResponseSequence
    {
        $sequence = Http::sequence();
        Http::fake(['odoo.test/api/v1/channel/stock_check' => fn ($req) => $req['sku'] === $this->variant->sku
            ? $sequence($req)
            : Http::response(['success' => true, 'data' => [
                'sku' => $req['sku'], 'shop_qty' => 20, 'qty' => 20, 'apply_allowed' => false,
            ]])]);

        return $sequence;
    }

    public function test_available_stock_is_compared_before_adjusting_and_repeats_converge(): void
    {
        $this->level->update(['reserved' => 2]);
        $response = ['sku' => $this->variant->sku, 'qty' => 7.0, 'mismatch' => true, 'apply_allowed' => true];
        $this->firstSkuResponses()
            ->push(['success' => true, 'data' => ['shop_qty' => 18] + $response])
            ->push(['success' => true, 'data' => ['shop_qty' => 7, 'mismatch' => false] + $response])
            ->push(['success' => true, 'data' => ['shop_qty' => 7, 'qty' => 0] + $response]);
        $pull = app(OdooStockPull::class);
        $this->assertSame(['checked' => ProductVariant::count(), 'updated' => 1], $pull->pull());
        Http::assertSent(fn ($req) => $req->method() === 'POST' && $req->hasHeader('X-Channel-Key', 'test-key')
            && $req->data() === ['channel_code' => 'wibu', 'sku' => $this->variant->sku, 'shop_qty' => 18]);
        $this->assertSame(9, $this->level->refresh()->on_hand);
        $this->assertSame(0, $pull->pull()['updated']);
        $this->assertSame(1, $pull->pull()['updated']);
        $this->assertSame(2, $this->level->refresh()->on_hand);
        $this->assertSame(2, $this->level->reserved);
        $this->assertDatabaseCount('inventory_movements', 2);
    }

    public function test_every_sku_is_compared_but_only_an_explicitly_allowed_mapping_changes_stock(): void
    {
        $skus = ProductVariant::orderBy('id')->take(3)->pluck('sku');
        $data = ['shop_qty' => 20, 'qty' => 7, 'mismatch' => true];
        Http::fakeSequence('odoo.test/api/v1/channel/stock_check')
            ->push(['success' => true, 'data' => ['sku' => $skus[0], 'apply_allowed' => true] + $data])
            ->push(['success' => true, 'data' => ['sku' => $skus[1], 'apply_allowed' => false] + $data])
            ->push(['success' => true, 'data' => ['sku' => $skus[2]] + $data]);

        $this->assertSame(['checked' => 3, 'updated' => 1], app(OdooStockPull::class)->pull(3, 1));
        Http::assertSentCount(3);
        foreach ($skus as $sku) {
            Http::assertSent(fn ($req) => $req['sku'] === $sku && $req['shop_qty'] === 20);
        }
        $this->assertSame([7, 20, 20], InventoryLevel::orderBy('variant_id')->take(3)->pluck('on_hand')->all());
        $this->assertDatabaseCount('inventory_movements', 1);
    }

    public function test_rate_limit_stops_the_scan_then_retries_the_same_sku_after_the_wait(): void
    {
        $skus = ProductVariant::orderBy('id')->take(3)->pluck('sku');
        $this->freezeTime();
        $data = ['shop_qty' => 20, 'qty' => 4, 'apply_allowed' => true];
        Http::fakeSequence('odoo.test/*')
            ->push(['success' => true, 'data' => ['sku' => $skus[0]] + $data])
            ->pushStatus(429, ['Retry-After' => '600'])
            ->push(['success' => true, 'data' => ['sku' => $skus[1]] + $data])
            ->push(['success' => true, 'data' => ['sku' => $skus[2]] + $data]);

        $this->assertSame(['checked' => 2, 'updated' => 1], app(OdooStockPull::class)->pull());
        $this->travel(599)->seconds();
        $this->assertSame(['checked' => 0, 'updated' => 0], app(OdooStockPull::class)->pull());
        Http::assertSentCount(2);
        $this->travel(1)->second();
        $this->assertSame(['checked' => 2, 'updated' => 2], app(OdooStockPull::class)->pull(2, 1));
        Http::assertSentInOrder([
            fn ($req) => $req['sku'] === $skus[0],
            fn ($req) => $req['sku'] === $skus[1],
            fn ($req) => $req['sku'] === $skus[1],
            fn ($req) => $req['sku'] === $skus[2],
        ]);
    }

    public function test_each_channel_continues_at_the_batch_cap_and_wraps_after_the_last_page(): void
    {
        $skus = ProductVariant::orderBy('id')->pluck('sku')->all();
        Http::fake(['odoo.test/*' => fn ($req) => Http::response(['success' => true, 'data' => [
            'sku' => $req['sku'], 'shop_qty' => 20, 'qty' => 20, 'apply_allowed' => false,
        ]])]);
        app(OdooStockPull::class)->pull(1, 2);
        config(['odoo.channel_code' => 'other']);
        app(OdooStockPull::class)->pull(1, 1);
        config(['odoo.channel_code' => 'wibu']);
        app(OdooStockPull::class)->pull(count($skus) - 2, 1);
        app(OdooStockPull::class)->pull(1, 1);

        $actual = Http::recorded()->map(fn ($pair) => $pair[0]['sku'])->all();
        $this->assertSame([$skus[0], $skus[1], $skus[0], ...array_slice($skus, 2), $skus[0]], $actual);
    }

    public function test_retry_after_date_pauses_only_the_throttled_channel(): void
    {
        $this->freezeTime();
        Http::fakeSequence('odoo.test/*')
            ->pushStatus(429, ['Retry-After' => now()->addMinutes(10)->toRfc7231String()])
            ->pushStatus(404)->pushStatus(404);
        app(OdooStockPull::class)->pull();
        config(['odoo.channel_code' => 'other']);
        $this->assertSame(1, app(OdooStockPull::class)->pull(1, 1)['checked']);
        config(['odoo.channel_code' => 'wibu']);
        $this->travel(5)->minutes();
        $this->assertSame(0, app(OdooStockPull::class)->pull()['checked']);
        $this->travel(5)->minutes();
        $this->assertSame(1, app(OdooStockPull::class)->pull(1, 1)['checked']);
        Http::assertSentCount(3);
    }

    public function test_failed_or_inconsistent_responses_cannot_change_stock(): void
    {
        $data = ['shop_qty' => 20, 'sku' => $this->variant->sku, 'qty' => 0, 'mismatch' => true, 'apply_allowed' => true];
        $this->firstSkuResponses()
            ->push(['success' => false, 'data' => $data], 404)
            ->push(['success' => false, 'data' => $data])
            ->push(['success' => true, 'data' => ['sku' => 'OTHER'] + $data])
            ->push(['success' => true, 'data' => ['qty' => -1] + $data])
            ->push(['success' => true, 'data' => ['qty' => 0.1] + $data])
            ->push(['success' => true, 'data' => ['shop_qty' => 15] + $data])
            ->push(['success' => true, 'data' => ['qty' => null] + $data])
            ->push(['success' => true, 'data' => ['apply_allowed' => 1] + $data])
            ->push(['success' => true, 'data' => ['apply_allowed' => 'true'] + $data])
            ->pushFailedConnection();
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(0, app(OdooStockPull::class)->pull()['updated']);
        }
        $this->assertSame(20, $this->level->refresh()->on_hand);
        $this->assertDatabaseCount('inventory_movements', 0);
        Http::assertSequencesAreEmpty();
    }

    public function test_new_local_holds_win_over_a_delayed_stock_response(): void
    {
        Http::fake(['odoo.test/*' => function () {
            $this->level->update(['reserved' => 3]);

            return Http::response(['success' => true, 'data' => [
                'shop_qty' => 20, 'sku' => $this->variant->sku, 'qty' => 4, 'mismatch' => true, 'apply_allowed' => true,
            ]]);
        }]);
        $this->assertSame(0, app(OdooStockPull::class)->pull(1, 1)['updated']);
        $this->assertSame(17, $this->level->refresh()->available);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_remote_stock_cannot_put_local_reservations_back_on_sale(): void
    {
        $this->level->update(['reserved' => 3]);
        Http::fake(['odoo.test/*' => Http::response(['success' => true, 'data' => [
            'shop_qty' => 17, 'sku' => $this->variant->sku, 'qty' => 20, 'mismatch' => true, 'apply_allowed' => true,
        ]])]);
        $this->assertSame(0, app(OdooStockPull::class)->pull(1, 1)['updated']);
        $this->assertSame(17, $this->level->refresh()->available);
        $this->assertDatabaseCount('inventory_movements', 0);
    }
}
