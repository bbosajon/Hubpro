<?php

namespace App\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

class CustomerWalletCreditRequestedEvent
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
    ) {}
}
