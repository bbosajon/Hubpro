<?php

namespace App\Services\New\Analytics;

use App\Services\New\DeliveryManService;
use App\Services\New\DeliverymanWalletService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class DeliverymanWalletAnalyticsService extends DeliverymanWalletService
{
    public function getTotalCashInHand(?string $ownerIs = null): float
    {
        return (float) $this->query()->whereHas('deliveryMan', fn (Builder $deliveryMan) => $deliveryMan->ownedBy($ownerIs))->sum('cash_in_hand');
    }

    public function getInHouseCashInHand(): float
    {
        return (float) $this->query()->whereHas('deliveryMan', fn (Builder $deliveryMan) => $deliveryMan->where('seller_id', DeliveryManService::SELLER_ADMIN))->sum('cash_in_hand');
    }

    public function getTotalWithdrawableBalance(?string $ownerIs = null): float
    {
        return (float) $this->query()->whereHas('deliveryMan', fn (Builder $deliveryMan) => $deliveryMan->ownedBy($ownerIs))->sum(DB::raw('GREATEST(current_balance - cash_in_hand - pending_withdraw, 0)'));
    }

    public function getWithdrawableBalanceOf(?Model $wallet): float
    {
        if ($wallet === null) {
            return 0.0;
        }

        return max((float) $wallet->current_balance - (float) $wallet->cash_in_hand - (float) $wallet->pending_withdraw, 0.0);
    }
}
