<?php

namespace App\Listeners;

use App\Enums\BusinessModule;
use App\Enums\DealExposureType;
use App\Enums\DealType;
use App\Events\OrderLinePromotionsRequestedEvent;
use App\Services\New\Deal\DealOfTheDayService;
use App\Services\New\Deal\FlashDealProductService;

class OrderLineDealExposureListener
{
    public function __construct(
        private readonly FlashDealProductService $flashDealProductService,
        private readonly DealOfTheDayService $dealOfTheDayService,
    ) {}

    public function handle(OrderLinePromotionsRequestedEvent $event): void
    {
        if ($event->businessModule !== BusinessModule::RETAIL || $event->productIds === []) {
            return;
        }

        $exposureByType = [
            DealExposureType::DEAL_OF_THE_DAY => $this->dealOfTheDayService->getRunningDealsByProduct(productIds: $event->productIds),
            DealExposureType::FLASH => $this->flashDealProductService->getRunningDealsByProduct(productIds: $event->productIds, dealType: DealType::FLASH, at: $event->at),
            DealExposureType::FEATURED => $this->flashDealProductService->getRunningDealsByProduct(productIds: $event->productIds, dealType: DealType::FEATURED, at: $event->at),
        ];

        foreach ($event->productIds as $productId) {
            foreach ($exposureByType as $type => $dealsByProduct) {
                if (isset($dealsByProduct[$productId])) {
                    $event->deals[$productId] = ['type' => $type] + $dealsByProduct[$productId];

                    break;
                }
            }
        }
    }
}
