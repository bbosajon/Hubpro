<?php

namespace App\Services\BusinessModule;

use App\Contracts\AuctionCommissionDueSettler;

class NullAuctionCommissionDueSettler implements AuctionCommissionDueSettler
{
    public function isAvailable(): bool
    {
        return false;
    }

    public function getDue(int $sellerId): float
    {
        return 0.0;
    }

    public function getVendorCommissionTotals(): array
    {
        return ['paid' => 0.0, 'due' => 0.0];
    }

    public function hasPendingDueRequest(int $sellerId): bool
    {
        return false;
    }

    public function payFromWithdrawableBalance(int $sellerId): array
    {
        return ['outcome' => self::OUTCOME_UNAVAILABLE, 'amount' => 0.0];
    }

    public function getAuctionBalance(int $sellerId): float
    {
        return 0.0;
    }

    public function adjustAuctionBalance(int $sellerId): array
    {
        return ['outcome' => self::OUTCOME_UNAVAILABLE, 'commission_deducted' => 0.0, 'moved_to_withdrawable' => 0.0];
    }

    public function recordPayment(int $sellerId, float $amount, string $paymentMethod, string $reference, ?string $transactionRef = null): string
    {
        return self::OUTCOME_UNAVAILABLE;
    }

    public function getPendingOfflinePayments(): array
    {
        return [];
    }

    public function approveOfflinePayment(int $paymentId): string
    {
        return self::OUTCOME_UNAVAILABLE;
    }

    public function rejectOfflinePayment(int $paymentId, ?string $note): string
    {
        return self::OUTCOME_UNAVAILABLE;
    }
}
