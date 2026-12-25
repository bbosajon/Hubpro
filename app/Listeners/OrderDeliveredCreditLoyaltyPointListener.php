<?php

namespace App\Listeners;

use App\Events\OrderDeliveredEvent;
use App\Services\New\CustomerService;
use App\Services\New\LoyaltyPointTransactionService;
use App\Services\New\OrderDetailsRewardsService;

class OrderDeliveredCreditLoyaltyPointListener
{
    private const SETTING_LOYALTY_POINT_STATUS = 'loyalty_point_status';

    private const SETTING_LOYALTY_POINT_FOR_EACH_ORDER = 'loyalty_point_for_each_order';

    public function __construct(
        private readonly OrderDetailsRewardsService $orderDetailsRewardsService,
        private readonly CustomerService $customerService,
        private readonly LoyaltyPointTransactionService $loyaltyPointTransactionService,
    ) {}

    public function handle(OrderDeliveredEvent $event): void
    {
        $order = $event->order;

        if (! $this->orderDetailsRewardsService->isLoyaltyPointEarnable(
            order: $order,
            loyaltyPointStatus: getWebConfig(name: self::SETTING_LOYALTY_POINT_STATUS),
            loyaltyPointForEachOrder: getWebConfig(name: self::SETTING_LOYALTY_POINT_FOR_EACH_ORDER),
        )) {
            return;
        }

        $loyaltyPoint = $this->orderDetailsRewardsService->getUndeliveredLoyaltyPoint(orderId: $order['id']);

        if ($loyaltyPoint <= 0) {
            return;
        }

        $customer = $this->customerService->findForWalletUpdate(id: $order['customer_id']);
        $pointTransaction = $customer === null ? null : $this->loyaltyPointTransactionService->createPointEntry(
            customerId: $customer->id,
            currentPoint: (float) $customer->loyalty_point,
            amount: (float) $loyaltyPoint,
            transactionType: LoyaltyPointTransactionService::TRANSACTION_TYPE_ORDER_PLACE,
            reference: (string) $order['id'],
        );

        if ($pointTransaction !== null) {
            $this->customerService->applyLoyaltyPointTransaction(id: $customer->id, credit: (float) $pointTransaction->credit, debit: (float) $pointTransaction->debit);
        }

        $this->orderDetailsRewardsService->markLoyaltyPointDelivered(orderId: $order['id']);
    }
}
