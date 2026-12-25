<?php

namespace App\Listeners;

use App\Events\VendorCommissionDueOfflinePaymentRequestedEvent;
use App\Events\VendorCommissionDuePayableRequestedEvent;
use App\Services\New\OfflinePaymentMethodService;
use App\Services\New\VendorCommissionDuePaymentService;
use App\Services\New\VendorWalletService;
use Illuminate\Support\Facades\DB;

class VendorCommissionDueOfflinePaymentListener
{
    public function __construct(
        private readonly VendorWalletService $vendorWalletService,
        private readonly VendorCommissionDuePaymentService $vendorCommissionDuePaymentService,
        private readonly OfflinePaymentMethodService $offlinePaymentMethodService,
    ) {}

    public function handle(VendorCommissionDueOfflinePaymentRequestedEvent $event): void
    {
        $offlineMethod = $this->offlinePaymentMethodService->findBy(params: [
            'id' => $event->offlineMethodId,
            'status' => OfflinePaymentMethodService::STATUS_ACTIVE,
        ]);

        if ($offlineMethod === null || ! $this->isOfflinePaymentEnabled()) {
            $event->outcome = VendorCommissionDuePaymentService::REASON_OFFLINE_METHOD_INVALID;

            return;
        }

        if (! $this->offlinePaymentMethodService->isPaymentInfoComplete(method: $offlineMethod, input: $event->input)) {
            $event->outcome = VendorCommissionDuePaymentService::REASON_OFFLINE_FIELDS_MISSING;

            return;
        }

        $paymentInfo = $this->offlinePaymentMethodService->buildPaymentInfo(method: $offlineMethod, input: $event->input);

        $event->outcome = DB::transaction(function () use ($event, $paymentInfo): string {
            $this->vendorWalletService->findLockedForSeller(sellerId: $event->sellerId);

            $payable = new VendorCommissionDuePayableRequestedEvent(sellerId: $event->sellerId);
            event($payable);

            if ($payable->isPaymentInReview) {
                return VendorCommissionDuePaymentService::REASON_PAYMENT_IN_REVIEW;
            }

            if ($payable->totalDue() < VendorCommissionDuePaymentService::AMOUNT_EPSILON) {
                return VendorCommissionDuePaymentService::REASON_NOTHING_DUE;
            }

            $this->vendorCommissionDuePaymentService->submitOffline(
                sellerId: $event->sellerId,
                orderAmount: $payable->orderDue,
                auctionAmount: $payable->auctionDue,
                paymentInfo: $paymentInfo,
            );
            $event->amount = $payable->totalDue();

            return VendorCommissionDuePaymentService::OUTCOME_OK;
        });
    }

    private function isOfflinePaymentEnabled(): bool
    {
        return (int) (getWebConfig(name: 'offline_payment')['status'] ?? 0) === 1;
    }
}
