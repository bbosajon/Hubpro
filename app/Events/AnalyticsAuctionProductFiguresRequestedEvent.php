<?php

namespace App\Events;

use App\Enums\AnalyticsPeriod;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Pagination\LengthAwarePaginator;

class AnalyticsAuctionProductFiguresRequestedEvent
{
    use Dispatchable;

    public const STATUS_PENDING = 'pending';

    public const STATUS_DENIED = 'denied';

    public const STATUS_CANCELED = 'canceled';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUS_UPCOMING = 'upcoming';

    public const STATUS_LIVE = 'live';

    public const STATUS_READY_TO_CLAIM = 'ready_to_claim';

    public const STATUS_SOLD = 'sold';

    public const STATUS_UNSOLD = 'unsold';

    public array $figures = [];

    public ?LengthAwarePaginator $details = null;

    public function __construct(
        public readonly CarbonInterface $from,
        public readonly CarbonInterface $to,
        public readonly CarbonInterface $previousFrom,
        public readonly CarbonInterface $previousTo,
        public readonly ?int $sellerId,
        public readonly ?string $searchValue,
        public readonly ?string $sortBy,
        public readonly string $direction,
        public readonly int $dataLimit,
        public readonly ?int $page = null,
        public readonly bool $isDetailsOnly = false,
        public readonly int $topLimit = 0,
        public readonly int $savedLimit = 0,
        public readonly ?CarbonInterface $savedTrendFrom = null,
        public readonly ?string $sellerIs = null,
        public readonly string $savedTrendInterval = AnalyticsPeriod::INTERVAL_MONTHLY,
    ) {}
}
