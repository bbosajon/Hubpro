<?php

namespace App\Services\New\Analytics;

use App\Services\New\VendorService;
use App\Traits\ComparablePeriodTrait;
use Carbon\CarbonInterface;

class VendorAnalyticsService extends VendorService
{
    use ComparablePeriodTrait;

    public function getSignupTrend(CarbonInterface $from, CarbonInterface $to, string $interval): array
    {
        return $this->countByInterval(query: $this->query()->whereBetween('created_at', [$from, $to]), column: 'created_at', interval: $interval);
    }
}
