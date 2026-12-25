<?php

namespace App\Contracts;

use App\Services\BusinessModule\NullAuctionCommissionDueSettler;
use Illuminate\Container\Attributes\Bind;

#[Bind(NullAuctionCommissionDueSettler::class)]
interface AuctionCommissionDueSettler
{
    public const OUTCOME_OK = 'ok';

    public const OUTCOME_ALREADY_RECORDED = 'already-recorded';

    public const OUTCOME_UNAVAILABLE = 'unavailable';

    public const REASON_NOT_PENDING = 'not-pending';

    public const REASON_ALREADY_PAID = 'already-paid';

    public const REASON_WITHHELD_BY_WITHDRAW = 'commission-withheld-by-withdraw';

    public const REASON_DUE_CHANGED = 'due-changed';

    public function isAvailable(): bool;

    public function getDue(int $sellerId): float;

    /** @return array{paid: float, due: float} */
    public function getVendorCommissionTotals(): array;

    public function hasPendingDueRequest(int $sellerId): bool;

    /** @return array{outcome: string, amount: float} */
    public function payFromWithdrawableBalance(int $sellerId): array;

    public function getAuctionBalance(int $sellerId): float;

    /** @return array{outcome: string, commission_deducted: float, moved_to_withdrawable: float} */
    public function adjustAuctionBalance(int $sellerId): array;

    public function recordPayment(int $sellerId, float $amount, string $paymentMethod, string $reference, ?string $transactionRef = null): string;

    /** @return array<int, array{id: int, seller_id: int, seller_name: ?string, amount: float, auction_product_id: ?int, auction_name: ?string, payment_info: array, created_at: mixed}> */
    public function getPendingOfflinePayments(): array;

    public function approveOfflinePayment(int $paymentId): string;

    public function rejectOfflinePayment(int $paymentId, ?string $note): string;
}
