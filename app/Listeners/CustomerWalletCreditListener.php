<?php

namespace App\Listeners;

use App\Events\CustomerWalletCreditRequestedEvent;
use App\Services\New\BusinessSettingService;
use App\Services\New\CustomerService;
use App\Services\New\WalletTransactionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class CustomerWalletCreditListener
{
    public function __construct(
        private readonly CustomerService $customerService,
        private readonly WalletTransactionService $walletTransactionService,
        private readonly BusinessSettingService $businessSettingService,
    ) {}

    public function handle(CustomerWalletCreditRequestedEvent $event): void
    {
        if (! $this->isWalletEnabled()) {
            $event->failureReason = WalletTransactionService::REASON_WALLET_DISABLED;

            return;
        }

        if ($event->amount <= 0 || ! in_array($event->transactionType, WalletTransactionService::MODULE_CREDIT_TRANSACTION_TYPES, true)) {
            $event->failureReason = WalletTransactionService::REASON_WALLET_ENTRY_NOT_RECORDED;

            return;
        }

        try {
            $event->walletTransaction = DB::transaction(fn (): ?Model => $this->credit(event: $event));
        } catch (UnexpectedValueException $exception) {
            report($exception);
            $event->failureReason = WalletTransactionService::REASON_WALLET_ENTRY_NOT_RECORDED;
        }

        if ($event->walletTransaction === null && $event->failureReason === null) {
            $event->failureReason = WalletTransactionService::REASON_WALLET_OWNER_MISSING;
        }
    }

    private function credit(CustomerWalletCreditRequestedEvent $event): ?Model
    {
        $customer = $this->customerService->findForWalletUpdate(id: $event->customerId);

        if ($customer === null) {
            return null;
        }

        $walletTransaction = $this->walletTransactionService->createWalletEntry(
            customerId: $customer->id,
            currentBalance: (float) $customer->wallet_balance,
            amount: $event->amount,
            transactionType: $event->transactionType,
            reference: $event->reference,
            paymentMethod: $event->paymentMethod,
            businessModule: $event->businessModule,
            isAmountInUsd: true,
        ) ?? throw new UnexpectedValueException('A positive wallet credit was not recorded.');

        if (! $this->customerService->applyWalletTransaction(id: $customer->id, credit: (float) $walletTransaction->credit, debit: (float) $walletTransaction->debit, bonus: (float) $walletTransaction->admin_bonus)) {
            throw new UnexpectedValueException('The wallet balance was not credited.');
        }

        return $walletTransaction;
    }

    private function isWalletEnabled(): bool
    {
        return (int) ($this->businessSettingService->findBy(params: ['type' => BusinessSettingService::WALLET_STATUS])?->value ?? 0) === 1;
    }
}
