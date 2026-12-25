<?php

namespace App\Listeners;

use App\Contracts\AuctionCommissionDueSettler;
use App\Events\VendorCommissionDuePayableRequestedEvent;
use App\Services\New\VendorCommissionDuePaymentService;
use App\Services\New\VendorWalletService;

class VendorCommissionDuePayableListener
{
    public function __construct(
        private readonly VendorWalletService $vendorWalletService,
        private readonly VendorCommissionDuePaymentService $vendorCommissionDuePaymentService,
        private readonly AuctionCommissionDueSettler $auctionCommissionDueSettler,
    ) {}

    public function handle(VendorCommissionDuePayableRequestedEvent $event): void
    {
        $event->orderDue = max(0.0, (float) ($this->vendorWalletService->findBy(params: ['seller_id' => $event->sellerId])?->commission_due ?? 0));
        $event->auctionDue = max(0.0, $this->auctionCommissionDueSettler->getDue(sellerId: $event->sellerId));
        $event->isPaymentInReview = $this->vendorCommissionDuePaymentService->hasPendingForSeller(sellerId: $event->sellerId)
            || $this->auctionCommissionDueSettler->hasPendingDueRequest(sellerId: $event->sellerId);
    }
}
