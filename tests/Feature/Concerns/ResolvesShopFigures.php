<?php

namespace Tests\Feature\Concerns;

use App\Services\New\OrderDailySummaryService;
use App\Services\New\ProductRetailService;
use Closure;

trait ResolvesShopFigures
{
    protected function ownerProductFigures(): Closure
    {
        return app(ProductRetailService::class)->getActiveOwnerFigureResolver();
    }

    protected function orderCount(): Closure
    {
        return app(OrderDailySummaryService::class)->getOrderCountResolver();
    }

    protected function sellerOrderCounts(): Closure
    {
        return app(OrderDailySummaryService::class)->getSellerOrderCountResolver();
    }
}
