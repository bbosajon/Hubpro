<?php

namespace App\Traits;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Events\AnalyticsParticipantSalesRequestedEvent;
use App\Services\Cache\AppCache;
use App\Services\New\OrderService;
use Carbon\CarbonInterface;

trait AnalyticsParticipantSalesTrait
{
    private const PARTICIPANT_PERIOD_FORMAT = 'Y-m-d H:i:s.u';

    private array $participantActivities = [];

    private function participantActivity(CarbonInterface $from, CarbonInterface $to, ?string $businessModule): AnalyticsParticipantSalesRequestedEvent
    {
        if ($businessModule !== null && $businessModule !== BusinessModule::AUCTION) {
            return new AnalyticsParticipantSalesRequestedEvent(from: $from, to: $to);
        }

        $activityKey = implode('|', [...AppCache::groupVersions(CacheGroup::AUCTION_REPORTS), $from->format(self::PARTICIPANT_PERIOD_FORMAT), $to->format(self::PARTICIPANT_PERIOD_FORMAT)]);

        return $this->participantActivities[$activityKey] ??= $this->requestParticipantActivity(from: $from, to: $to);
    }

    private function requestParticipantActivity(CarbonInterface $from, CarbonInterface $to): AnalyticsParticipantSalesRequestedEvent
    {
        $event = new AnalyticsParticipantSalesRequestedEvent(from: $from, to: $to);

        event($event);

        return $event;
    }

    private function participantSales(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, ?string $sellerIs = null): array
    {
        $sales = $this->participantActivity(from: $from, to: $to, businessModule: $businessModule)->sales;

        if ($sellerIs === null) {
            return $sales;
        }

        $isInHouse = $sellerIs === OrderService::SELLER_IS_ADMIN;

        return array_values(array_filter($sales, fn (array $sale): bool => ($sale['store_key'] === OrderService::SELLER_IS_ADMIN) === $isInHouse));
    }

    private function vendorParticipantSales(CarbonInterface $from, CarbonInterface $to, ?string $businessModule): array
    {
        return $this->vendorSales(sales: $this->participantSales(from: $from, to: $to, businessModule: $businessModule));
    }

    private function vendorSales(array $sales): array
    {
        return array_values(array_filter(
            $sales,
            fn (array $sale): bool => $sale['store_key'] !== null && $sale['store_key'] !== 'admin',
        ));
    }
}
