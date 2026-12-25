<?php

namespace App\Events;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;

class AnalyticsParticipantSalesRequestedEvent
{
    use Dispatchable;

    public array $sales = [];

    public array $bidderIds = [];

    public function __construct(
        public readonly CarbonInterface $from,
        public readonly CarbonInterface $to,
    ) {}

    public function addSales(array $sales): void
    {
        $this->sales = array_merge($this->sales, $sales);
    }

    public function addBidderIds(array $bidderIds): void
    {
        $this->bidderIds = array_merge($this->bidderIds, $bidderIds);
    }
}
