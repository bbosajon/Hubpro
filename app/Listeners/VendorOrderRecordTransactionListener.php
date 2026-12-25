<?php

namespace App\Listeners;

use App\Events\VendorOrderTransactionEvent;
use App\Services\New\OrderTransactionService;
use App\Services\New\ShopService;

class VendorOrderRecordTransactionListener
{
    public function __construct(
        private readonly OrderTransactionService $orderTransactionService,
        private readonly ShopService $shopService,
    ) {}

    public function handle(VendorOrderTransactionEvent $event): void
    {
        if (! $this->orderTransactionService->isRecordedAtPlacement(paymentMethod: $event->paymentMethod)) {
            return;
        }

        $this->orderTransactionService->createForPlacedOrder(
            order: $event->order,
            adminCommission: $event->adminCommission,
            paymentMethod: $event->paymentMethod,
            shop: $this->shopService->findForOrderSeller(sellerIs: (string) $event->order['seller_is'], sellerId: $event->order['seller_id']),
            transactionId: $event->transactionId,
        );
    }
}
