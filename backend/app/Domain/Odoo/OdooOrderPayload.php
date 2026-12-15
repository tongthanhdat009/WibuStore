<?php

namespace App\Domain\Odoo;

use App\Models\Order;

class OdooOrderPayload
{
    public static function snapshot(Order $order): array
    {
        $payments = $order->payments->whereIn('kind', ['full', 'deposit', 'balance']);
        $captured = $payments->where('status', 'confirmed');
        $latest = $captured->sortBy([['confirmed_at', 'desc'], ['id', 'desc']])->first();
        $refunded = (int) $order->payments->where('kind', 'refund')->where('status', 'refunded')->sum('amount');
        // Older imports can have a net paid_amount without the original payment rows.
        $paid = $captured->isEmpty() ? (int) $order->paid_amount + $refunded : (int) $captured->sum('amount');
        $method = $latest?->method ?? $payments->first()?->method ?? 'cod';

        return [
            'id' => (int) $order->id,
            'external_id' => $order->order_number,
            'ordered_at' => ($order->placed_at ?? $order->created_at)->toIso8601String(),
            'status' => match (true) {
                $refunded > 0 => $refunded >= $paid ? 'refunded' : 'partial_refund',
                in_array($order->order_status, ['cancelled', 'expired'], true) => 'cancelled',
                $paid > 0 && $paid >= $order->total_amount => 'paid',
                default => 'pending',
            },
            'gross' => (int) $order->subtotal_amount,
            'discount' => (int) $order->discount_amount,
            'services' => (int) $order->shipping_amount,
            'paid' => $paid,
            'refunded' => $refunded,
            'payment_method' => $method === 'bank_transfer' ? 'bank' : $method,
            'transaction_id' => (string) ($latest?->provider_reference ?: ($paid > 0 ? $order->order_number : '')),
        ];
    }

    public static function direct(Order $order, array $snapshot): array
    {
        // The channel accepts only SKU, quantity and non-negative integer unit price.
        // Apply the net adjustment in stable item order and split indivisible VND.
        $adjustment = $snapshot['services'] - $snapshot['discount'];
        $items = [];
        foreach ($order->items->sortBy('id') as $item) {
            $quantity = (int) $item->quantity;
            $adjusted = $quantity * (int) $item->unit_price_amount + $adjustment;
            $adjustment = min(0, $adjusted);
            $amount = max(0, $adjusted);
            $price = intdiv($amount, $quantity);
            $remainder = $amount % $quantity;
            $items[] = ['sku' => $item->sku_snapshot, 'qty' => $quantity - $remainder, 'price_vnd' => $price];
            if ($remainder > 0) {
                $items[] = ['sku' => $item->sku_snapshot, 'qty' => $remainder, 'price_vnd' => $price + 1];
            }
        }
        $total = array_sum(array_map(fn ($item) => $item['qty'] * $item['price_vnd'], $items));
        if ($total !== $snapshot['paid'] || $total !== (int) $order->total_amount) {
            throw new \RuntimeException('Odoo item total differs from the captured order total.');
        }

        return [
            'channel_code' => config('odoo.channel_code'),
            'external_id' => $snapshot['external_id'],
            'items' => $items,
            'customer' => [
                'name' => $order->customer_name,
                'phone' => $order->phone,
                'email' => $order->email,
            ],
            'payment_method' => $snapshot['payment_method'],
        ];
    }

    /** UnifiedOrder for the legacy connector and its export endpoint. */
    public static function build(Order $order): array
    {
        $order->loadMissing(['items', 'payments', 'addresses']);
        $pay = $order->payments->where('status', 'confirmed')->sortByDesc('confirmed_at')->first();

        return [
            'source' => 'wibu',
            'source_order_id' => $order->order_number,
            'customer_name' => $order->customer_name,
            'customer_email' => $order->email,
            'customer_phone' => $order->phone ?? '',
            'address' => (string) ($order->addresses->firstWhere('type', 'shipping')?->line1 ?? ''),
            'lines' => $order->items->map(fn ($i) => [
                'sku' => $i->sku_snapshot,
                'name' => $i->product_name_snapshot,
                'qty' => (int) $i->quantity,
                'unit_price_vnd' => (int) $i->unit_price_amount,
                'is_service' => false,
            ])->values()->all(),
            'discount_vnd' => (int) $order->discount_amount,
            'shipping_vnd' => (int) $order->shipping_amount,
            'paid_vnd' => (int) $order->paid_amount,
            'payment_method' => $pay?->method ?? 'cod',
            'provider_ref' => (string) ($pay?->provider_reference ?? ''),
            'origin_note' => "wibu:orders:{$order->id}",
        ];
    }
}
