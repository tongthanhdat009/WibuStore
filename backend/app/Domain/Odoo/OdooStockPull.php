<?php

namespace App\Domain\Odoo;

use App\Domain\Inventory\InventoryService;
use App\Models\InventoryLevel;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class OdooStockPull
{
    public function __construct(private InventoryService $inventory) {}

    /** @return array{checked: int, updated: int} */
    public function pull(int $limit = 200, int $maxBatches = 5): array
    {
        $checked = 0;
        $updated = 0;
        if (blank(config('odoo.channel_key'))) {
            return ['checked' => 0, 'updated' => 0];
        }

        $base = rtrim((string) config('odoo.url'), '/');
        $channel = config('odoo.channel_code');
        $key = 'odoo:stock:'.sha1($base.'|'.$channel);
        $cursor = Cache::get($key);
        if (($cursor['retry_at'] ?? 0) > now()->timestamp) {
            return ['checked' => 0, 'updated' => 0];
        }

        $warehouseId = Warehouse::where('code', 'default')->value('id');
        $lastId = $cursor['last_id'] ?? 0;
        $client = Http::withHeaders(['X-Channel-Key' => (string) config('odoo.channel_key')])
            ->timeout((int) config('odoo.timeout', 10));
        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $variants = ProductVariant::where('id', '>', $lastId)
                ->with(['inventoryLevels' => fn ($levels) => $levels->where('warehouse_id', $warehouseId)])
                ->orderBy('id')->take($limit + 1)->get();
            foreach ($variants->take($limit) as $variant) {
                $checked++;
                try {
                    $level = $variant->inventoryLevels->first();
                    $available = $level?->available ?? 0;
                    $response = $client->post($base.'/api/v1/channel/stock_check', [
                        'channel_code' => $channel,
                        'sku' => $variant->sku,
                        'shop_qty' => $available,
                    ]);
                    if ($response->tooManyRequests()) {
                        $retryAfter = $response->header('Retry-After');
                        break;
                    }
                    $qty = $this->allowedStock($response, $variant->sku, $available);
                    if ($qty !== null && $qty !== $available && $this->setStock($variant, $level, $qty)) {
                        $updated++;
                    }
                } catch (\Throwable $e) {
                    Log::warning('OdooStockPull failed: '.$e->getMessage(), ['sku' => $variant->sku]);
                }
                $lastId = $variant->id;
            }
            if (isset($retryAfter)) {
                Cache::forever($key, ['last_id' => $lastId, 'retry_at' => $this->retryAt($retryAfter)]);
                break;
            }
            if ($variants->count() <= $limit) {
                Cache::forget($key);
                break;
            }
            Cache::forever($key, ['last_id' => $lastId]);
        }

        return ['checked' => $checked, 'updated' => $updated];
    }

    private function retryAt(string $header): int
    {
        if (ctype_digit($header)) {
            return now()->timestamp + (int) $header;
        }

        return strtotime($header) ?: now()->addMinute()->timestamp;
    }

    private function allowedStock(Response $res, string $sku, int $available): ?int
    {
        $qty = $res->json('data.qty');
        if (! $res->successful() || $res->json('success') !== true || $res->json('data.sku') !== $sku
            || $res->json('data.shop_qty') !== $available || (! is_int($qty) && ! is_float($qty))
            || $qty < 0 || $qty > 2147483647 || (int) $qty != $qty) {
            Log::warning('Odoo stock comparison rejected', ['sku' => $sku, 'status' => $res->status()]);

            return null;
        }

        return $res->json('data.apply_allowed') === true ? (int) $qty : null;
    }

    private function setStock(ProductVariant $variant, ?InventoryLevel $before, int $qty): bool
    {
        return DB::transaction(function () use ($variant, $before, $qty) {
            if (ProductVariant::whereKey($variant->id)->lockForUpdate()->value('sku') !== $variant->sku) {
                return false;
            }
            $warehouseId = $this->inventory->defaultWarehouseId();
            $level = InventoryLevel::where('warehouse_id', $warehouseId)->where('variant_id', $variant->id)
                ->lockForUpdate()->first();
            if ($level?->on_hand !== $before?->on_hand || $level?->reserved !== $before?->reserved) {
                return false;
            }
            $delta = $qty - ($level?->available ?? 0);
            // Unpaid holds are local only. A larger remote free_qty must not release them.
            if ($delta > 0 && $level?->reserved > 0) {
                return false;
            }

            $this->inventory->adjust(
                $warehouseId,
                $variant->id,
                $delta,
                'odoo pull',
                'odoo:'.$variant->sku,
                'odoo-pull:'.Str::uuid()
            );

            return true;
        });
    }
}
