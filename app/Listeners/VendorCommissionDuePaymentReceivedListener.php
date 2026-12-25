<?php

namespace App\Listeners;

use App\Contracts\AuctionCommissionDueSettler;
use App\Events\VendorCommissionDuePaymentReceivedEvent;
use App\Exceptions\CommissionDueSettlementException;
use App\Services\New\VendorCommissionDuePaymentService;
use App\Services\New\VendorWalletService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class VendorCommissionDuePaymentReceivedListener
{
    private const EPSILON = VendorCommissionDuePaymentService::AMOUNT_EPSILON;

    public function __construct(
        private readonly VendorWalletService $vendorWalletService,
        private readonly VendorCommissionDuePaymentService $vendorCommissionDuePaymentService,
        private readonly AuctionCommissionDueSettler $auctionCommissionDueSettler,
    ) {}

    public function handle(VendorCommissionDuePaymentReceivedEvent $event): void
    {
        try {
            $event->outcome = DB::transaction(fn (): string => $this->settle(event: $event));
        } catch (CommissionDueSettlementException $exception) {
            $event->outcome = $exception->reason;
        }
    }

    private function settle(VendorCommissionDuePaymentReceivedEvent $event): string
    {
        $pendingPayment = null;

        if ($event->isOfflineApproval()) {
            $pendingPayment = $this->vendorCommissionDuePaymentService->findPendingForUpdate(id: $event->offlinePaymentId);

            if ($pendingPayment === null || (int) $pendingPayment->seller_id !== $event->sellerId) {
                return VendorCommissionDuePaymentService::REASON_NOT_PENDING;
            }

            $this->ensureDueStillCovers(event: $event);
        } elseif ($event->reference === null || $this->vendorCommissionDuePaymentService->isReferenceRecorded(reference: $event->reference)) {
            return VendorCommissionDuePaymentService::OUTCOME_ALREADY_RECORDED;
        }

        $reference = $pendingPayment === null ? (string) $event->reference : $this->vendorCommissionDuePaymentService->makeOfflineReference(payment: $pendingPayment);
        $creditedAmount = $this->settleAuctionPart(event: $event, reference: $reference);
        $orderPaid = $this->settleOrderPart(event: $event);
        $creditedAmount += $event->orderAmount - $orderPaid;

        if ($creditedAmount >= self::EPSILON) {
            $this->vendorWalletService->incrementTotalEarning(sellerId: $event->sellerId, amount: $creditedAmount);
        }

        $this->recordPayment(event: $event, pendingPayment: $pendingPayment, orderPaid: $orderPaid, creditedAmount: $creditedAmount);

        return VendorCommissionDuePaymentService::OUTCOME_OK;
    }

    private function ensureDueStillCovers(VendorCommissionDuePaymentReceivedEvent $event): void
    {
        $orderDue = (float) ($this->vendorWalletService->findBy(params: ['seller_id' => $event->sellerId])?->commission_due ?? 0);
        $auctionDue = $this->auctionCommissionDueSettler->getDue(sellerId: $event->sellerId);

        if ($event->orderAmount > $orderDue + self::EPSILON || $event->auctionAmount > $auctionDue + self::EPSILON) {
            throw new CommissionDueSettlementException(reason: VendorCommissionDuePaymentService::REASON_DUE_CHANGED);
        }
    }

    private function settleAuctionPart(VendorCommissionDuePaymentReceivedEvent $event, string $reference): float
    {
        if ($event->auctionAmount < self::EPSILON) {
            return 0.0;
        }

        if (! $this->auctionCommissionDueSettler->isAvailable()) {
            if ($event->isOfflineApproval()) {
                throw new CommissionDueSettlementException(reason: VendorCommissionDuePaymentService::REASON_AUCTION_UNAVAILABLE);
            }

            return $event->auctionAmount;
        }

        $outcome = $this->auctionCommissionDueSettler->recordPayment(
            sellerId: $event->sellerId,
            amount: $event->auctionAmount,
            paymentMethod: $event->paymentMethod,
            reference: $reference,
            transactionRef: $event->transactionRef,
        );

        if (! in_array($outcome, [AuctionCommissionDueSettler::OUTCOME_OK, AuctionCommissionDueSettler::OUTCOME_ALREADY_RECORDED], true)) {
            throw new CommissionDueSettlementException(reason: VendorCommissionDuePaymentService::REASON_AUCTION_NOT_SETTLED);
        }

        return 0.0;
    }

    private function settleOrderPart(VendorCommissionDuePaymentReceivedEvent $event): float
    {
        if ($event->orderAmount < self::EPSILON) {
            return 0.0;
        }

        $wallet = $this->vendorWalletService->findLockedForSeller(sellerId: $event->sellerId);
        $orderPaid = min($event->orderAmount, max(0.0, (float) $wallet->commission_due));

        if ($event->isOfflineApproval() && $event->orderAmount - $orderPaid >= self::EPSILON) {
            throw new CommissionDueSettlementException(reason: VendorCommissionDuePaymentService::REASON_DUE_CHANGED);
        }

        if (! $this->vendorWalletService->payCommissionDue(sellerId: $event->sellerId, amount: $orderPaid, isPaidFromBalance: false)) {
            throw new CommissionDueSettlementException(reason: VendorCommissionDuePaymentService::REASON_DUE_CHANGED);
        }

        return $orderPaid;
    }

    private function recordPayment(VendorCommissionDuePaymentReceivedEvent $event, ?Model $pendingPayment, float $orderPaid, float $creditedAmount): void
    {
        if ($pendingPayment !== null) {
            $this->vendorCommissionDuePaymentService->approveOffline(payment: $pendingPayment, reviewedBy: (int) $event->reviewedBy, creditedAmount: $creditedAmount);

            return;
        }

        $this->vendorCommissionDuePaymentService->recordPaid(
            sellerId: $event->sellerId,
            orderAmount: $orderPaid,
            auctionAmount: $event->auctionAmount - min($event->auctionAmount, $this->auctionCreditedPart(event: $event)),
            creditedAmount: $creditedAmount,
            paymentMethod: $event->paymentMethod,
            reference: (string) $event->reference,
            transactionRef: $event->transactionRef,
        );
    }

    private function auctionCreditedPart(VendorCommissionDuePaymentReceivedEvent $event): float
    {
        return $this->auctionCommissionDueSettler->isAvailable() ? 0.0 : $event->auctionAmount;
    }
}
