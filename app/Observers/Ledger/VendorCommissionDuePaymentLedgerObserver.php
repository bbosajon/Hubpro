<?php

namespace App\Observers\Ledger;

use App\Models\VendorCommissionDuePayment;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\VendorCommissionDuePaymentService;
use Illuminate\Database\Eloquent\Model;

class VendorCommissionDuePaymentLedgerObserver extends LedgerObserver
{
    public const OUTBOX_EVENT_VENDOR_COMMISSION_DUE = 'cash.vendor_commission_due';

    public function __construct(
        private readonly LedgerPostingService $ledgerPostingService,
        private readonly VendorCommissionDuePaymentService $vendorCommissionDuePaymentService,
    ) {}

    public function created(VendorCommissionDuePayment $payment): void
    {
        if ($this->vendorCommissionDuePaymentService->isPaidStatus(payment: $payment)) {
            $this->postLive(event: self::OUTBOX_EVENT_VENDOR_COMMISSION_DUE, sourceId: $payment->id);
        }
    }

    public function updated(VendorCommissionDuePayment $payment): void
    {
        if ($payment->wasChanged('payment_status') && $this->vendorCommissionDuePaymentService->isPaidStatus(payment: $payment)) {
            $this->postLive(event: self::OUTBOX_EVENT_VENDOR_COMMISSION_DUE, sourceId: $payment->id);
        }
    }

    public function recordOutboxEvent(string $event, string $sourceId, array $payload): array
    {
        $payment = $this->vendorCommissionDuePaymentService->find(id: $sourceId);

        return $payment === null ? [] : $this->recordVendorCommissionDuePayment(payment: $payment, origin: LedgerPostingService::ORIGIN_LIVE);
    }

    public function recordVendorCommissionDuePayment(Model $payment, string $origin): array
    {
        if (! $this->vendorCommissionDuePaymentService->isPaidStatus(payment: $payment)) {
            return [];
        }

        return $this->attempt(domain: 'cash.vendor_commission_due', subject: 'vendor_commission_due_payment #'.$payment->id, post: fn (): string => $this->ledgerPostingService->postVendorCommissionDuePaid(payment: [
            'id' => $payment->id,
            'seller_id' => $payment->seller_id,
            'payment_method' => $payment->payment_method,
            'order_amount' => (string) $payment->getRawOriginal('order_commission_amount'),
            'credited_amount' => (string) $payment->getRawOriginal('credited_amount'),
            'transaction_ref' => $payment->transaction_ref,
            'paid_at' => (string) $payment->getRawOriginal('paid_at'),
        ], origin: $origin));
    }
}
