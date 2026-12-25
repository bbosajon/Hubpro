<?php

namespace App\Events;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;

class AnalyticsCustomerTaxRequestedEvent
{
    use Dispatchable;

    public ?array $report = null;

    public function __construct(
        public readonly CarbonInterface $from,
        public readonly CarbonInterface $to,
        public readonly ?int $customerId,
        public readonly string $dates,
    ) {}

    public function respond(array $customers, array $totals, array $rows, string $exportUrl): void
    {
        $this->report = ['customers' => $customers, 'totals' => $totals, 'rows' => $rows, 'export_url' => $exportUrl];
    }
}
