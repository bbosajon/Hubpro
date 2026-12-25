<?php

namespace App\Listeners;

use App\Enums\CacheGroup;
use App\Events\OrderFiguresChangedEvent;
use App\Services\Cache\AppCache;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\OrderDiscountDailySummaryService;
use App\Services\New\OrderProductDailySummaryService;
use App\Services\New\OrderService;
use App\Services\New\OrderTransactionDailySummaryService;
use App\Services\New\OrderTransactionService;
use Illuminate\Support\Facades\DB;

class OrderDailySummaryRefreshListener
{
    public function __construct(
        private readonly OrderDailySummaryService $orderDailySummaryService,
        private readonly OrderProductDailySummaryService $orderProductDailySummaryService,
        private readonly OrderDiscountDailySummaryService $orderDiscountDailySummaryService,
        private readonly OrderTransactionDailySummaryService $orderTransactionDailySummaryService,
        private readonly OrderTransactionService $orderTransactionService,
        private readonly OrderService $orderService,
    ) {}

    public function handle(OrderFiguresChangedEvent $event): void
    {
        $transactionDays = $event->transactionOrderIds === []
            ? $event->transactionDays
            : [...$event->transactionDays, ...$this->orderTransactionService->getPastCreatedDaysForOrders(orderIds: $event->transactionOrderIds)];

        $orderDays = $event->orderIds === []
            ? $event->orderDays
            : [...$event->orderDays, ...$this->orderService->getPastCreatedDaysForOrders(orderIds: $event->orderIds)];

        $this->orderDailySummaryService->refreshDaysAfterCommit(days: $orderDays);
        $this->orderProductDailySummaryService->refreshDaysAfterCommit(days: $orderDays);
        $this->orderDiscountDailySummaryService->refreshDaysAfterCommit(days: $orderDays);
        $this->orderTransactionDailySummaryService->refreshDaysAfterCommit(days: $transactionDays);

        if ($orderDays !== [] || $transactionDays !== []) {
            $vendorIds = [...$event->vendorIds, ...$this->orderService->getVendorIdsOfOrders(orderIds: [...$event->orderIds, ...$event->transactionOrderIds])];

            DB::afterCommit(fn () => AppCache::forgetGroup(CacheGroup::REPORTS, ...array_map(
                fn (int $vendorId): string => CacheGroup::vendorReports(vendorId: $vendorId),
                array_values(array_unique(array_map(intval(...), $vendorIds))),
            )));
        }
    }
}
