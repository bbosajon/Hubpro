<?php

namespace Tests\Feature\Concerns;

use Illuminate\Support\Facades\DB;

trait PinsBusinessSettings
{
    protected function pinBusinessSetting(string $type, mixed $value): void
    {
        DB::table('business_settings')->updateOrInsert(
            ['type' => $type],
            ['value' => is_array($value) ? json_encode($value) : $value, 'updated_at' => now()],
        );

        forgetWebConfig();
    }

    protected function pinBusinessSettings(array $settings): void
    {
        foreach ($settings as $type => $value) {
            $this->pinBusinessSetting(type: $type, value: $value);
        }
    }

    protected function pinSellerwiseShipping(): void
    {
        $this->pinBusinessSettings(settings: [
            'shipping_method' => 'sellerwise_shipping',
            'wholesale_shipping_method' => 'sellerwise_shipping',
        ]);
    }
}
