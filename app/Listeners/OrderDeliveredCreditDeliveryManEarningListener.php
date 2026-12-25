<?php

namespace App\Listeners;

use App\Events\OrderDeliveredEvent;
use App\Services\New\DeliverymanWalletService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderService;

class OrderDeliveredCreditDeliveryManEarningListener
{
    public function __construct(
        private readonly OrderService $orderService,
        private readonly DeliverymanWalletService $deliverymanWalletService,
        private readonly LedgerPostingService $ledgerPostingService,
    ) {}

    public function handle(OrderDeliveredEvent $event): void
    {
        $order = $event->order;

        if (! $order['delivery_man_id']) {
            return;
        }

        $isEarningBooked = $this->ledgerPostingService->isPosted(key: $this->ledgerPostingService->deliverymanEarningKey(orderId: $order['id']));
        $isCashBooked = $this->ledgerPostingService->isPosted(key: $this->ledgerPostingService->orderDeliveredKey(orderId: $order['id']));

        if ($isEarningBooked && $isCashBooked) {
            return;
        }

        $this->deliverymanWalletService->creditDeliveryEarning(
            deliverymanId: (int) $order['delivery_man_id'],
            deliverymanCharge: $isEarningBooked ? 0.0 : (float) ($order['deliveryman_charge'] ?? 0),
            cashInHand: $isCashBooked ? 0.0 : (float) $this->orderService->getDeliverymanCashCollection(order: $order),
        );
    }
}
