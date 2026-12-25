<?php

namespace App\Events;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;

class AnalyticsAuctionEntryFeeRequestedEvent
{
    use Dispatchable;

    public ?array $entryFee = null;

    public function __construct(
        public readonly CarbonInterface $from,
        public readonly CarbonInterface $to,
        public readonly array $reportQuery,
    ) {}

    public function respond(float $amount, string $detailsUrl, string $exportUrl): void
    {
        $this->entryFee = ['amount' => $amount, 'details_url' => $detailsUrl, 'export_url' => $exportUrl];
    }
}
