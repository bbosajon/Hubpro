<?php

namespace App\Listeners;

use App\Events\OrderSettlementRequestedEvent;
use App\Services\New\OrderEditHistoryService;
use App\Services\New\OrderSettlementService;
use App\Services\New\OrderTransactionService;
use App\Services\New\ShopService;
use App\Services\New\VendorWalletService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class OrderSettlementRequestedListener
{
    public function __construct(
        private readonly OrderSettlementService $orderSettlementService,
        private readonly OrderTransactionService $orderTransactionService,
        private readonly ShopService $shopService,
        private readonly OrderEditHistoryService $orderEditHistoryService,
        private readonly VendorWalletService $vendorWalletService,
    ) {}

    public function handle(OrderSettlementRequestedEvent $event): void
    {
        DB::transaction(fn () => $this->settleOrder(orderId: $event->order['id'], receivedBy: $event->receivedBy));
    }

    private function settleOrder(int|string $orderId, string $receivedBy): void
    {
        $order = $this->orderSettlementService->lockForSettlement(id: $orderId);

        if ($order === null || $this->orderTransactionService->isSettled(orderId: $order['id'])) {
            return;
        }

        $orderSummary = getOrderSummary(order: $order);

        $this->disburseOrderTransaction(order: $order, receivedBy: $receivedBy, tax: $orderSummary['total_tax']);

        if (! $this->orderSettlementService->isVendorOrder(order: $order)) {
            return;
        }

        $this->vendorWalletService->applySettlementDeltas(
            sellerId: (int) $order['seller_id'],
            deltas: $this->orderSettlementService->getVendorWalletSettlementDeltas(
                order: $order,
                orderSummary: $orderSummary,
                cashOnDeliveryEditDuePaid: $this->orderEditHistoryService->sumCashOnDeliveryDuePaid(orderId: $order['id']),
            ),
            direction: VendorWalletService::DIRECTION_CREDIT,
        );
    }

    private function disburseOrderTransaction(Model $order, string $receivedBy, float|int $tax): void
    {
        if (! $this->orderSettlementService->isPaidOnDelivery(order: $order)) {
            $this->orderTransactionService->markDisbursedOnDelivery(order: $order);

            return;
        }

        $this->orderTransactionService->createDisbursedOnDelivery(
            order: $order,
            shop: $this->shopService->findForOrderSeller(sellerIs: (string) $order['seller_is'], sellerId: $order['seller_id']),
            receivedBy: $receivedBy,
            tax: $tax,
        );
    }
}
