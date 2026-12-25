<?php

namespace App\Listeners;

use App\Contracts\AuctionCommissionDueSettler;
use App\Events\VendorCommissionDueBalancePaymentRequestedEvent;
use App\Events\VendorCommissionDuePayableRequestedEvent;
use App\Exceptions\CommissionDueSettlementException;
use App\Services\New\VendorCommissionDuePaymentService;
use App\Services\New\VendorWalletService;
use Illuminate\Support\Facades\DB;

class VendorCommissionDueBalancePaymentListener
{
    public function __construct(
        private readonly VendorWalletService $vendorWalletService,
        private readonly VendorCommissionDuePaymentService $vendorCommissionDuePaymentService,
        private readonly AuctionCommissionDueSettler $auctionCommissionDueSettler,
    ) {}

    public function handle(VendorCommissionDueBalancePaymentRequestedEvent $event): void
    {
        $payable = new VendorCommissionDuePayableRequestedEvent(sellerId: $event->sellerId);
        event($payable);

        $auctionBalance = $this->auctionCommissionDueSettler->getAuctionBalance(sellerId: $event->sellerId);
        $event->outcome = $this->getBlockingReason(payable: $payable, auctionBalance: $auctionBalance);

        if ($event->outcome !== null) {
            return;
        }

        try {
            $event->amountPaid = DB::transaction(fn (): float => $this->adjustAuctionBalance(sellerId: $event->sellerId, auctionBalance: $auctionBalance)
                + $this->payRemainingDueFromBalance(sellerId: $event->sellerId));
            $event->outcome = VendorCommissionDuePaymentService::OUTCOME_OK;
        } catch (CommissionDueSettlementException $exception) {
            $event->outcome = $exception->reason;
        }
    }

    private function getBlockingReason(VendorCommissionDuePayableRequestedEvent $payable, float $auctionBalance): ?string
    {
        if ($payable->isPaymentInReview) {
            return VendorCommissionDuePaymentService::REASON_PAYMENT_IN_REVIEW;
        }

        if ($payable->totalDue() < VendorCommissionDuePaymentService::AMOUNT_EPSILON) {
            return VendorCommissionDuePaymentService::REASON_NOTHING_DUE;
        }

        $balance = (float) ($this->vendorWalletService->findBy(params: ['seller_id' => $payable->sellerId])?->total_earning ?? 0);

        return $balance + $auctionBalance + VendorCommissionDuePaymentService::AMOUNT_EPSILON < $payable->totalDue()
            ? VendorCommissionDuePaymentService::REASON_INSUFFICIENT_BALANCE
            : null;
    }

    private function adjustAuctionBalance(int $sellerId, float $auctionBalance): float
    {
        if ($auctionBalance < VendorCommissionDuePaymentService::AMOUNT_EPSILON) {
            return 0.0;
        }

        $adjustment = $this->auctionCommissionDueSettler->adjustAuctionBalance(sellerId: $sellerId);

        if ($adjustment['outcome'] !== AuctionCommissionDueSettler::OUTCOME_OK) {
            throw new CommissionDueSettlementException(reason: VendorCommissionDuePaymentService::REASON_AUCTION_NOT_SETTLED);
        }

        return (float) $adjustment['commission_deducted'];
    }

    private function payRemainingDueFromBalance(int $sellerId): float
    {
        $payable = new VendorCommissionDuePayableRequestedEvent(sellerId: $sellerId);
        event($payable);

        if ($payable->totalDue() < VendorCommissionDuePaymentService::AMOUNT_EPSILON) {
            return 0.0;
        }

        return $this->payFromBalance(sellerId: $sellerId, orderDue: $payable->orderDue, auctionDue: $payable->auctionDue);
    }

    private function payFromBalance(int $sellerId, float $orderDue, float $auctionDue): float
    {
        $auctionPaid = $this->payAuctionPart(sellerId: $sellerId, auctionDue: $auctionDue);
        $wallet = $this->vendorWalletService->findLockedForSeller(sellerId: $sellerId);
        $orderPaid = min($orderDue, max(0.0, (float) $wallet->commission_due));

        if ((float) $wallet->total_earning + VendorCommissionDuePaymentService::AMOUNT_EPSILON < $orderPaid) {
            throw new CommissionDueSettlementException(reason: VendorCommissionDuePaymentService::REASON_INSUFFICIENT_BALANCE);
        }

        if (! $this->vendorWalletService->payCommissionDue(sellerId: $sellerId, amount: $orderPaid, isPaidFromBalance: true)) {
            throw new CommissionDueSettlementException(reason: VendorCommissionDuePaymentService::REASON_DUE_CHANGED);
        }

        $this->vendorCommissionDuePaymentService->recordPaid(
            sellerId: $sellerId,
            orderAmount: $orderPaid,
            auctionAmount: $auctionPaid,
            creditedAmount: 0.0,
            paymentMethod: VendorCommissionDuePaymentService::METHOD_WALLET,
            reference: $this->vendorCommissionDuePaymentService->makeBalanceReference(),
        );

        return $orderPaid + $auctionPaid;
    }

    private function payAuctionPart(int $sellerId, float $auctionDue): float
    {
        if ($auctionDue < VendorCommissionDuePaymentService::AMOUNT_EPSILON) {
            return 0.0;
        }

        $result = $this->auctionCommissionDueSettler->payFromWithdrawableBalance(sellerId: $sellerId);

        if ($result['outcome'] !== AuctionCommissionDueSettler::OUTCOME_OK || $auctionDue > $result['amount'] + VendorCommissionDuePaymentService::AMOUNT_EPSILON) {
            throw new CommissionDueSettlementException(reason: VendorCommissionDuePaymentService::REASON_AUCTION_NOT_SETTLED);
        }

        return (float) $result['amount'];
    }
}
