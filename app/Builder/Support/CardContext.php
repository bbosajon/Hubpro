<?php

namespace App\Builder\Support;

use Modules\Builder\app\Services\StorefrontContext;

class CardContext
{
    public static function default(): array
    {
        return [
            'currency' => self::currencySymbol(),
        ];
    }

    private static function currencySymbol(): string
    {
        $symbol = app(StorefrontContext::class)->getCurrencySymbol();

        if ($symbol !== '') {
            return $symbol;
        }

        return \App\Utils\currency_symbol() ?: '$';
    }
}
