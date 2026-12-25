<?php

namespace App\Events;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;

class AnalyticsModuleFiguresRequestedEvent
{
    use Dispatchable;

    public const FIGURES_WHOLESALE = 'wholesale';

    public const FIGURES_AUCTION = 'auction';

    public array $figures = [];

    public function __construct(
        public readonly CarbonInterface $from,
        public readonly CarbonInterface $to,
        public readonly CarbonInterface $previousFrom,
        public readonly CarbonInterface $previousTo,
        public readonly ?string $businessModule,
        public readonly bool $needsLegacyMoney,
        public readonly bool $needsTax = false,
        public readonly bool $needsCampaigns = false,
        public readonly ?int $sellerId = null,
        public readonly ?string $sellerIs = null,
        public readonly ?string $interval = null,
    ) {}

    public function covers(string $businessModule): bool
    {
        return $this->businessModule === null || $this->businessModule === $businessModule;
    }

    public function addFigures(string $key, array $figures): void
    {
        $this->figures[$key] = $figures;
    }
}
