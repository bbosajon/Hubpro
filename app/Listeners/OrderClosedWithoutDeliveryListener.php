<?php

namespace App\Listeners;

use App\Events\OrderClosedWithoutDeliveryEvent;
use App\Exceptions\InsufficientLoyaltyPointException;
use App\Services\New\CustomerService;
use App\Services\New\LoyaltyPointTransactionService;
use App\Services\New\OrderEditHistoryService;
use App\Services\New\OrderService;
use App\Services\New\OrderSettlementService;
use App\Services\New\OrderTransactionService;
use App\Services\New\ReferralCustomerService;
use App\Services\New\VendorWalletService;
use Illuminate\Database\Eloquent\Model;

class OrderClosedWithoutDeliveryListener
{
    public function __construct(
        private readonly OrderService $orderService,
        private readonly OrderTransactionService $orderTransactionService,
        private readonly ReferralCustomerService $referralCustomerService,
        private readonly OrderSettlementService $orderSettlementService,
        private readonly LoyaltyPointTransactionService $loyaltyPointTransactionService,
        private readonly CustomerService $customerService,
        private readonly VendorWalletService $vendorWalletService,
        private readonly OrderEditHistoryService $orderEditHistoryService,
    ) {}

    public function handle(OrderClosedWithoutDeliveryEvent $event): void
    {
        $order = $event->order;

        $this->orderTransactionService->voidHoldForOrder(orderId: $order['id']);

        if (in_array($order['order_status'], OrderService::CLOSED_WITHOUT_DELIVERY_STATUSES, true) && $this->orderTransactionService->markDisbursedAsReturned(orderId: $order['id'])) {
            $this->reverseVendorWalletSettlement(orderId: $order['id']);
            $this->reverseEarnedLoyaltyPoints(order: $order);
        }

        if ($order['is_guest'] || (float) $order['refer_and_earn_discount'] <= 0) {
            return;
        }

        if ($this->orderService->countOpenOrdersForCustomer(customerId: $order['customer_id']) === 0) {
            $this->referralCustomerService->releaseFirstOrderReferral(customerId: $order['customer_id']);
        }
    }

    private function reverseVendorWalletSettlement(int|string $orderId): void
    {
        $order = $this->orderSettlementService->find(id: $orderId);

        if ($order === null || ! $this->orderSettlementService->isVendorOrder(order: $order)) {
            return;
        }

        $this->vendorWalletService->applySettlementDeltas(
            sellerId: (int) $order['seller_id'],
            deltas: $this->orderSettlementService->getVendorWalletSettlementDeltas(
                order: $order,
                orderSummary: getOrderSummary(order: $order),
                cashOnDeliveryEditDuePaid: $this->orderEditHistoryService->sumCashOnDeliveryDuePaid(orderId: $order['id']),
            ),
            direction: VendorWalletService::DIRECTION_DEBIT,
        );
    }

    private function reverseEarnedLoyaltyPoints(Model $order): void
    {
        $customer = $order['is_guest'] ? null : $this->customerService->findForWalletUpdate(id: $order['customer_id']);

        if ($customer === null) {
            return;
        }

        $points = min(
            $this->loyaltyPointTransactionService->getUnreversedOrderPoints(customerId: $customer->id, orderId: $order['id']),
            max(0, (float) $customer->loyalty_point),
        );

        $pointTransaction = $points > 0 ? $this->loyaltyPointTransactionService->createPointEntry(
            customerId: $customer->id,
            currentPoint: (float) $customer->loyalty_point,
            amount: $points,
            transactionType: LoyaltyPointTransactionService::TRANSACTION_TYPE_REFUND_ORDER,
            reference: (string) $order['id'],
            businessModule: $order['business_module'],
        ) : null;

        if ($pointTransaction !== null && ! $this->customerService->applyLoyaltyPointTransaction(id: $customer->id, credit: (float) $pointTransaction->credit, debit: (float) $pointTransaction->debit)) {
            throw new InsufficientLoyaltyPointException;
        }
    }
}
