<?php

namespace App\Events;

use App\Exceptions\InsufficientWalletBalanceException;
use App\Exceptions\WalletDisabledException;
use App\Services\New\WalletTransactionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use RuntimeException;
use UnexpectedValueException;

class CustomerWalletDebitRequestedEvent
{
    use Dispatchable;

    public ?Model $walletTransaction = null;

    public ?string $failureReason = null;

    public function __construct(
        public readonly int|string $customerId,
        public readonly float $amount,
        public readonly string $transactionType,
        public readonly string $reference,
        public readonly ?string $paymentMethod = null,
        public readonly ?string $businessModule = null,
        public readonly ?string $auctionOwnerType = null,
        public readonly int|string|null $auctionOwnerId = null,
    ) {}

    public function failureException(): RuntimeException
    {
        return match ($this->failureReason) {
            WalletTransactionService::REASON_WALLET_DISABLED => new WalletDisabledException,
            WalletTransactionService::REASON_INSUFFICIENT_WALLET_BALANCE => new InsufficientWalletBalanceException,
            default => new UnexpectedValueException('The wallet debit was not recorded.'),
        };
    }
}
