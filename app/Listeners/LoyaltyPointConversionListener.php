<?php

namespace App\Listeners;

use App\Enums\BusinessModule;
use App\Events\LoyaltyPointConversionRequestedEvent;
use App\Exceptions\InsufficientLoyaltyPointException;
use App\Services\New\CustomerService;
use App\Services\New\LoyaltyPointTransactionService;
use App\Services\New\WalletTransactionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class LoyaltyPointConversionListener
{
    public function __construct(
        private readonly CustomerService $customerService,
        private readonly WalletTransactionService $walletTransactionService,
        private readonly LoyaltyPointTransactionService $loyaltyPointTransactionService,
    ) {}

    public function handle(LoyaltyPointConversionRequestedEvent $event): void
    {
        if ($event->point <= 0 || $event->exchangeRate <= 0) {
            return;
        }

        try {
            $event->walletTransaction = DB::transaction(fn (): ?Model => $this->convertPointsToWallet(customerId: $event->customerId, point: $event->point, exchangeRate: $event->exchangeRate));
        } catch (InsufficientLoyaltyPointException) {
            $event->walletTransaction = null;
        } catch (UnexpectedValueException $exception) {
            report($exception);
            $event->walletTransaction = null;
        }
    }

    private function convertPointsToWallet(int|string $customerId, int $point, float $exchangeRate): ?Model
    {
        $customer = $this->customerService->findForWalletUpdate(id: $customerId);

        if ($customer === null || (int) $customer->loyalty_point < $point) {
            return null;
        }

        $walletTransaction = $this->walletTransactionService->createWalletEntry(
            customerId: $customer->id,
            currentBalance: (float) $customer->wallet_balance,
            amount: $point,
            transactionType: WalletTransactionService::TRANSACTION_TYPE_LOYALTY_POINT,
            reference: LoyaltyPointTransactionService::TRANSACTION_TYPE_POINT_TO_WALLET,
            loyaltyPointExchangeRate: $exchangeRate,
        );

        if ($walletTransaction === null) {
            return null;
        }

        $this->customerService->applyWalletTransaction(id: $customer->id, credit: (float) $walletTransaction->credit, debit: (float) $walletTransaction->debit, bonus: (float) $walletTransaction->admin_bonus);

        $pointTransaction = $this->loyaltyPointTransactionService->createPointEntry(
            customerId: $customer->id,
            currentPoint: (float) $customer->loyalty_point,
            amount: $point,
            transactionType: LoyaltyPointTransactionService::TRANSACTION_TYPE_POINT_TO_WALLET,
            reference: (string) $walletTransaction->transaction_id,
            businessModule: BusinessModule::COMMON,
        );

        if ($pointTransaction === null) {
            throw new UnexpectedValueException('The loyalty point debit for wallet conversion was not recorded.');
        }

        if (! $this->customerService->applyLoyaltyPointTransaction(id: $customer->id, credit: (float) $pointTransaction->credit, debit: (float) $pointTransaction->debit)) {
            throw new InsufficientLoyaltyPointException;
        }

        return $walletTransaction;
    }
}
