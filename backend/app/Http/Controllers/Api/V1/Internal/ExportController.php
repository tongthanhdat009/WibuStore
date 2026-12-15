<?php

namespace App\Http\Controllers\Api\V1\Internal;

use App\Domain\Odoo\OdooOrderPayload;
use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExportController extends Controller
{
    public function snapshots(Request $request): JsonResponse
    {
        $key = (string) config('odoo.channel_key');
        if (blank($key) || ! hash_equals($key, (string) $request->header('X-Channel-Key'))) {
            return response()->json(['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Invalid channel key']], 401);
        }

        $request->validate(['after' => ['sometimes', 'integer', 'min:0'], 'limit' => ['sometimes', 'integer', 'between:1,100']]);
        $limit = $request->integer('limit', 100);
        $orders = Order::query()
            ->select(['id', 'order_number', 'placed_at', 'created_at', 'order_status', 'subtotal_amount',
                'discount_amount', 'shipping_amount', 'paid_amount', 'total_amount'])
            ->with('payments:id,order_id,kind,status,amount,method,provider_reference,confirmed_at')
            ->where('id', '>', $request->integer('after'))
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();

        return response()->json([
            'items' => $orders->take($limit)->map(fn (Order $order) => OdooOrderPayload::snapshot($order)),
            'has_more' => $orders->count() > $limit,
        ]);
    }

    /** Legacy connector export uses X-Source-Token and a composite updated_at|id cursor. */
    public function orders(Request $request): JsonResponse
    {
        $limit = max(1, min(500, $request->integer('limit', 200)));

        $query = Order::query()
            ->where('payment_status', 'paid')
            ->whereNotIn('order_status', ['cancelled', 'expired'])
            ->with(['items', 'payments', 'addresses'])
            ->orderBy('updated_at')
            ->orderBy('id');

        $rawSince = (string) $request->query('since', '');
        [$sinceAt, $sinceId] = $this->parseCursor($rawSince);
        if ($sinceAt) {
            $query->where(function ($q) use ($sinceAt, $sinceId): void {
                $q->where('updated_at', '>', $sinceAt)
                    ->orWhere(fn ($qq) => $qq->where('updated_at', '=', $sinceAt)->where('id', '>', $sinceId));
            });
        }

        $orders = $query->take($limit)->get();
        $data = $orders->map(fn (Order $o) => OdooOrderPayload::build($o))->values()->all();

        $last = $orders->last();
        $cursor = $last?->updated_at instanceof \DateTimeInterface
            ? $last->updated_at->format(DATE_ATOM).'|'.$last->id
            : $rawSince;

        return response()->json(['data' => $data, 'cursor' => $cursor]);
    }

    /** Cursor "iso|id"; iso thuan (cu) -> since_id 0. Parse loi -> null (full export). */
    private function parseCursor(string $value): array
    {
        if ($value === '') {
            return [null, 0];
        }
        $sinceId = 0;
        if (str_contains($value, '|')) {
            [$value, $idPart] = explode('|', $value, 2);
            $sinceId = is_numeric($idPart) ? (int) $idPart : 0;
        }

        return [$this->parseDate($value), $sinceId];
    }

    private function parseDate(string $value): ?\DateTimeInterface
    {
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
