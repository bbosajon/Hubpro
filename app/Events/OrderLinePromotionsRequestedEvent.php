<?php

namespace App\Events;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;

class OrderLinePromotionsRequestedEvent
{
    use Dispatchable;

    /** @var array<int, array{type: string, id: int, title: ?string}> */
    public array $deals = [];

    /** @var array<int, array{id: int, title: ?string}> */
    public array $campaigns = [];

    /** @param  array<int, int>  $productIds */
    public function __construct(
        public readonly array $productIds,
        public readonly string $businessModule,
        public readonly CarbonInterface $at,
    ) {}
}
