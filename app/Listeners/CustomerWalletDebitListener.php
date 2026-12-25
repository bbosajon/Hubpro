<?php

namespace App\Listeners;

use App\Events\CustomerWalletDebitRequestedEvent;
use App\Exceptions\InsufficientWalletBalanceException;
use App\Services\New\BusinessSettingService;
use App\Services\New\CustomerService;
use App\Services\New\WalletTransactionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class CustomerWalletDebitListener
{
    public function __construct(
        private readonly CustomerService $customerService,
        private readonly WalletTransactionService $walletTransactionService,
        private readonly BusinessSettingService $businessSettingService,
    ) {}

    public function handle(CustomerWalletDebitRequestedEvent $event): void
    {
        if (! $this->isWalletEnabled()) {
            $event->failureReason = WalletTransactionService::REASON_WALLET_DISABLED;

            return;
        }

        if ($event->amount <= 0 || ! in_array($event->transactionType, WalletTransactionService::DEBIT_TRANSACTION_TYPES, true)) {
            $event->failureReason = WalletTransactionService::REASON_WALLET_ENTRY_NOT_RECORDED;

            return;
        }

        try {
            $event->walletTransaction = DB::transaction(fn (): Model => $this->debit(event: $event));
        } catch (InsufficientWalletBalanceException) {
            $event->failureReason = WalletTransactionService::REASON_INSUFFICIENT_WALLET_BALANCE;
        } catch (UnexpectedValueException $exception) {
            report($exception);
            $event->failureReason = WalletTransactionService::REASON_WALLET_ENTRY_NOT_RECORDED;
        }
    }

    private function debit(CustomerWalletDebitRequestedEvent $event): Model
    {
        $customer = $this->customerService->findForWalletUpdate(id: $event->customerId);

        if ($customer === null
            || ! $this->customerService->isWalletBalanceSufficient(walletBalance: (float) $customer->wallet_balance, payableAmount: $event->amount)
            || ! $this->customerService->decrementWalletBalance(id: $customer->id, amount: $event->amount)) {
            throw new InsufficientWalletBalanceException;
        }

        return $this->walletTransactionService->createWalletEntry(
            customerId: $customer->id,
            currentBalance: (float) $customer->wallet_balance,
            amount: $event->amount,
            transactionType: $event->transactionType,
            reference: $event->reference,
            paymentMethod: $event->paymentMethod,
            businessModule: $event->businessModule,
            isAmountInUsd: true,
            auctionOwnerType: $event->auctionOwnerType,
            auctionOwnerId: $event->auctionOwnerId,
        ) ?? throw new UnexpectedValueException('A positive wallet debit was not recorded.');
    }

    private function isWalletEnabled(): bool
    {
        return (int) ($this->businessSettingService->findBy(params: ['type' => BusinessSettingService::WALLET_STATUS])?->value ?? 0) === 1;
    }
}
