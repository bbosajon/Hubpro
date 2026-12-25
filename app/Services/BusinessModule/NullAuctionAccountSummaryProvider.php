<?php

namespace App\Services\BusinessModule;

use App\Contracts\AuctionAccountSummaryProvider;

class NullAuctionAccountSummaryProvider implements AuctionAccountSummaryProvider
{
    public function customerSummary(int $customerId): array
    {
        return [
            'auction_products_count' => 0,
            'auction_bids_count' => 0,
            'auction_saved_products_count' => 0,
            'show_auction_menu_for_customer' => false,
        ];
    }

    public function vendorSummary(int $sellerId): array
    {
        return ['show_auction_menu_for_vendor' => false, 'auction_wallet_visible' => false]
            + array_fill_keys(self::VENDOR_WALLET_AMOUNT_KEYS, 0);
    }

    public function vendorShopTotals(int $sellerId): ?array
    {
        return null;
    }

    public function vendorWallet(int $sellerId): ?array
    {
        return null;
    }

    public function hasUnsettledVendorWallet(int $sellerId): bool
    {
        return false;
    }
}
