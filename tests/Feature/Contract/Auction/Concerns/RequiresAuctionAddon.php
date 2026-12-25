<?php

namespace Tests\Feature\Contract\Auction\Concerns;

use Illuminate\Support\Facades\DB;

trait RequiresAuctionAddon
{
    private const AUCTION_ENABLING_SETTINGS = [
        'auction_feature_status' => 1,
        'wallet_status' => 1,
    ];

    protected function setUpRequiresAuctionAddon(): void
    {
        if (! addon_published_status(moduleName: 'Auction')) {
            $this->markTestSkipped('Auction addon is not published.');
        }

        foreach (self::AUCTION_ENABLING_SETTINGS as $type => $value) {
            $this->putAuctionSetting(type: $type, value: $value);
        }
    }

    protected function putAuctionSetting(string $type, mixed $value): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => json_encode($value), 'updated_at' => now()]);

        forgetWebConfig();
    }
}
