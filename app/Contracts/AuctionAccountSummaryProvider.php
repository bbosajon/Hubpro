<?php

namespace App\Contracts;

use App\Services\BusinessModule\NullAuctionAccountSummaryProvider;
use Illuminate\Container\Attributes\Bind;

#[Bind(NullAuctionAccountSummaryProvider::class)]
interface AuctionAccountSummaryProvider
{
    public const VENDOR_WALLET_AMOUNT_KEYS = [
        'auction_balance',
        'auction_commission_total',
        'auction_commission_paid',
        'auction_commission_due',
        'auction_total_earning',
        'auction_total_vat',
        'auction_total_shipping',
        'auction_withdrawable_balance',
        'auction_pending_withdraw',
        'auction_total_commission_given',
        'auction_pending_commission',
        'auction_total_pending_amount',
    ];

    /** @return array{auction_products_count: int, auction_bids_count: int, auction_saved_products_count: int, show_auction_menu_for_customer: bool} */
    public function customerSummary(int $customerId): array;

    /** @return array<string, bool|int|float> */
    public function vendorSummary(int $sellerId): array;

    /** @return array{total_auction_created: int, total_delivered: int}|null */
    public function vendorShopTotals(int $sellerId): ?array;

    /** @return array<string, mixed>|null */
    public function vendorWallet(int $sellerId): ?array;

    public function hasUnsettledVendorWallet(int $sellerId): bool;
}
