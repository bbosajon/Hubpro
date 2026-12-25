<?php

namespace App\Http\Resources\V6\Vendor;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DeliverymanWalletResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'cash_in_hand' => (float) $this['cash_in_hand'],
            'adjusted_with_earnings' => (float) $this['adjustable_amount'],
            'collectable_cash' => (float) $this['collectable_cash'],
            'current_balance' => (float) $this['current_balance'],
            'withdrawable_balance' => (float) $this['withdrawable_balance'],
            'pending_withdraw' => (float) $this['pending_withdraw'],
            'total_withdraw' => (float) $this['total_withdraw'],
            'total_earn' => (float) $this['total_earn'],
        ];
    }
}
