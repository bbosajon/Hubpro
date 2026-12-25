<?php

namespace App\Observers;

use App\Models\OrderDetail;
use Illuminate\Support\Facades\DB;

class OrderDetailAggregateObserver
{
    public function created(OrderDetail $detail): void
    {
        if ($detail->delivery_status === 'delivered') {
            $this->adjust(productId: $detail->product_id, lines: 1, units: (int) $detail->qty);
        }
    }

    public function updated(OrderDetail $detail): void
    {
        if (! $detail->isDirty('delivery_status')) {
            return;
        }
        $was = $detail->getOriginal('delivery_status');
        $now = $detail->delivery_status;

        if ($now === 'delivered' && $was !== 'delivered') {
            $this->adjust(productId: $detail->product_id, lines: 1, units: (int) $detail->qty);
        } elseif ($was === 'delivered' && $now !== 'delivered') {
            $this->adjust(productId: $detail->product_id, lines: -1, units: -(int) $detail->getOriginal('qty'));
        }
    }

    public function deleted(OrderDetail $detail): void
    {
        if ($detail->delivery_status === 'delivered') {
            $this->adjust(productId: $detail->product_id, lines: -1, units: -(int) $detail->qty);
        }
    }

    private function adjust(int|string|null $productId, int $lines, int $units): void
    {
        $productId = (int) $productId;
        if ($productId === 0) {
            return;
        }

        DB::table('products')->where('id', $productId)->update([
            'order_count' => DB::raw('GREATEST(CAST(order_count AS SIGNED) + '.$lines.', 0)'),
            'sold_qty' => DB::raw('GREATEST(CAST(sold_qty AS SIGNED) + '.$units.', 0)'),
        ]);
    }
}
