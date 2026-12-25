<?php

namespace App\Observers\Ledger;

use App\Contracts\BusinessModuleServiceResolver;
use App\Enums\LedgerAccount;
use App\Models\RefundRequest;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderDetailService;
use App\Services\New\RefundRequestService;
use Illuminate\Database\Eloquent\Model;

class RefundRequestLedgerObserver extends LedgerObserver
{
    private const TAX_MODEL_EXCLUDE = 'exclude';

    public const OUTBOX_EVENT_REFUND_STATUS = 'refund.status';

    public function __construct(
        private readonly LedgerPostingService $ledgerPostingService,
        private readonly RefundRequestService $refundRequestService,
        private readonly BusinessModuleServiceResolver $businessModuleServiceResolver,
        private readonly OrderDetailService $orderDetailService,
    ) {}

    public function updated(RefundRequest $refund): void
    {
        if (! $refund->wasChanged('status')) {
            return;
        }

        $this->postLive(event: self::OUTBOX_EVENT_REFUND_STATUS, sourceId: $refund->id);
    }

    public function recordOutboxEvent(string $event, string $sourceId, array $payload): array
    {
        $fresh = $this->refundRequestService->findForLedger(id: $sourceId);

        return $fresh === null ? [] : $this->recordRefundStatus(refund: $fresh, origin: LedgerPostingService::ORIGIN_LIVE);
    }

    public function recordRefundStatus(Model $refund, string $origin): array
    {
        return match ($refund->status) {
            RefundRequestService::STATUS_REFUNDED => $this->recordRefund(refund: $refund, origin: $origin),
            RefundRequestService::STATUS_APPROVED => $this->recordRefundApproval(refund: $refund, origin: $origin),
            default => $this->attempt(domain: 'refund.withdrawn', subject: 'refund #'.$refund->id, post: fn (): string => $this->ledgerPostingService->reverseRefundAccrual(refundId: (int) $refund->id)),
        };
    }

    public function recordRefundApproval(Model $refund, string $origin): array
    {
        $order = $refund->order;

        if ($order === null) {
            return [['domain' => 'refund', 'subject' => 'refund #'.$refund->id, 'result' => self::RESULT_FAILED, 'issue' => ['reason' => 'order_missing']]];
        }

        return $this->attempt(domain: 'refund.approved', subject: 'refund #'.$refund->id, post: fn (): string => $this->ledgerPostingService->postRefundAccrual(refund: $this->refundPayload(refund: $refund, order: $order), origin: $origin));
    }

    public function recordRefund(Model $refund, string $origin): array
    {
        $order = $refund->order;
        $subject = 'refund #'.$refund->id;

        if ($order === null) {
            return [['domain' => 'refund', 'subject' => $subject, 'result' => self::RESULT_FAILED, 'issue' => ['reason' => 'order_missing']]];
        }

        return $this->attempt(domain: 'refund', subject: $subject, post: fn (): array => $this->ledgerPostingService->postRefund(refund: $this->refundPayload(refund: $refund, order: $order), origin: $origin));
    }

    public function recordRefundTaxCorrection(Model $refund, string $origin): array
    {
        $order = $refund->order;

        if ($order === null) {
            return [];
        }

        return $this->attempt(domain: 'refund', subject: 'refund #'.$refund->id, post: fn (): string => $this->ledgerPostingService->postRefundTaxCorrection(refund: $this->refundPayload(refund: $refund, order: $order), origin: $origin));
    }

    public function recordRefundDiscountCorrection(Model $refund, string $origin): array
    {
        $order = $refund->order;

        if ($order === null) {
            return [['domain' => 'refund.discount', 'subject' => 'refund #'.$refund->id, 'result' => self::RESULT_FAILED, 'issue' => ['reason' => 'order_missing']]];
        }

        return $this->attempt(domain: 'refund.discount', subject: 'refund #'.$refund->id, post: fn (): string => $this->ledgerPostingService->postRefundDiscountCorrection(refund: $this->refundPayload(refund: $refund, order: $order), origin: $origin));
    }

    public function getRefundDiscountCorrectionLines(Model $refund): array
    {
        $order = $refund->order;

        return $order === null ? [] : $this->ledgerPostingService->buildRefundDiscountCorrectionLines(refund: $this->refundPayload(refund: $refund, order: $order));
    }

    private function refundPayload(Model $refund, Model $order): array
    {
        return [
            ...$this->refundedLineDiscountShares(refund: $refund, order: $order),
            'id' => $refund->id,
            'order_id' => $order->id,
            'seller_is' => $order->seller_is,
            'seller_id' => $order->seller_id,
            'amount' => (string) $refund->amount,
            'admin_commission_share' => (string) ($refund->admin_commission_share ?? 0),
            'platform_coupon_share' => (string) ($refund->platform_coupon_share ?? 0),
            'tax' => (string) ($refund->orderDetails?->tax_model === self::TAX_MODEL_EXCLUDE ? $refund->orderDetails->tax : 0),
            'customer_party' => [LedgerAccount::PARTY_CUSTOMER, $order->is_guest ? 'guest:'.$order->customer_id : (string) $order->customer_id],
            'business_module' => $order->business_module,
            'refunded_at' => (string) $refund->updated_at,
            'to_wallet' => $this->refundRequestServiceFor(businessModule: (string) $order->business_module)->shouldCreditCustomerWallet(paymentMethod: $refund->payment_method),
            'paid_out' => $refund->payment_status === RefundRequestService::PAYMENT_STATUS_PAID,
            'payment_method' => $refund->payment_method,
        ];
    }

    private function refundedLineDiscountShares(Model $refund, Model $order): array
    {
        if ($refund->orderDetails === null) {
            return ['coupon_share' => '0', 'referral_share' => '0', 'refundable_amount' => '0'];
        }

        $refundDetails = $this->orderDetailServiceFor(businessModule: (string) $order->business_module)->getRefundDetails(orderDetail: $refund->orderDetails, order: $order);

        return [
            'coupon_share' => (string) $refundDetails['coupon_discount'],
            'referral_share' => (string) $refundDetails['referral_discount'],
            'refundable_amount' => (string) $refundDetails['total_refundable_amount'],
        ];
    }

    private function orderDetailServiceFor(string $businessModule): OrderDetailService
    {
        return $this->businessModuleServiceResolver->resolve(businessModule: $businessModule, service: OrderDetailService::class)
            ?? $this->orderDetailService;
    }

    private function refundRequestServiceFor(string $businessModule): RefundRequestService
    {
        return $this->businessModuleServiceResolver->resolve(businessModule: $businessModule, service: RefundRequestService::class)
            ?? $this->refundRequestService;
    }
}
