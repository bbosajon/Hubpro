<?php

namespace App\Services\New\Analytics;

use App\Services\New\VendorWalletService;

class VendorWalletAnalyticsService extends VendorWalletService
{
    public function getTotalWithdrawableBalance(): float
    {
        return (float) $this->query()->whereHas('seller')->sum('total_earning');
    }

    public function getTotalCommissionDue(): float
    {
        return (float) $this->query()->where('commission_due', '>', 0)->sum('commission_due');
    }
}
