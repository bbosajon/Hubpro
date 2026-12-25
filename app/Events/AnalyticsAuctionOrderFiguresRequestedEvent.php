<?php

namespace App\Events;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Pagination\LengthAwarePaginator;

class AnalyticsAuctionOrderFiguresRequestedEvent
{
    use Dispatchable;

    public const STATUS_READY_TO_CLAIM = 'ready_to_claim';

    public const STATUS_READY_TO_DELIVERY = 'ready_to_delivery';

    public const STATUS_CANCELED = 'canceled';

    public const STATUS_UNSOLD = 'unsold';

    public const STATUS_DELIVERED = 'delivered';

    public const STORE_KEY_ADMIN = 'admin';

    public const STORE_KEY_CUSTOMER = 'customer';

    public array $statusCounts = ['current' => [], 'previous' => []];

    public array $salesTrend = ['current' => [], 'previous' => []];

    public array $soldTrend = ['current' => [], 'previous' => []];

    public array $storeSales = ['current' => [], 'previous' => []];

    public ?LengthAwarePaginator $soldList = null;

    public function __construct(
        public readonly CarbonInterface $from,
        public readonly CarbonInterface $to,
        public readonly CarbonInterface $previousFrom,
        public readonly CarbonInterface $previousTo,
        public readonly string $interval,
        public readonly ?int $sellerId,
        public readonly bool $needsSoldList = false,
        public readonly ?string $searchValue = null,
        public readonly ?string $sortBy = null,
        public readonly string $direction = 'desc',
        public readonly int $dataLimit = 10,
        public readonly ?int $page = null,
        public readonly ?string $sellerIs = null,
        public readonly bool $needsStoreSales = false,
    ) {}
}
