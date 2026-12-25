<?php

namespace App\Builder;

use App\Services\New\CurrencyService;
use Modules\Builder\app\Contracts\CurrencyProvider as CurrencyProviderContract;

class CurrencyProvider implements CurrencyProviderContract
{
    public function __construct(private readonly CurrencyService $currencyService) {}

    public function getCurrencySettings(): array
    {
        return [
            'symbol' => \App\Utils\currency_symbol() ?? '$',
            'position' => getWebConfig(name: 'currency_symbol_position') ?? 'left',
            'decimals' => getMoneyDecimals(),
        ];
    }

    public function availableCurrencies(): array
    {
        if (getWebConfig(name: 'currency_model') !== 'multi_currency') {
            return [];
        }

        return $this->currencyService->getList(dataLimit: 'all', filters: ['status' => CurrencyService::STATUS_ACTIVE])
            ->map(fn ($currency) => [
                'code' => $currency->code,
                'symbol' => $currency->symbol,
                'name' => $currency->name,
            ])
            ->values()
            ->toArray();
    }

    public function currentCurrencyCode(): ?string
    {
        return session('currency_code') ?? getCurrencyCode();
    }

    public function setCurrentCurrency(string $code): void
    {
        $currency = $this->currencyService->findBy(params: ['status' => CurrencyService::STATUS_ACTIVE, 'code' => $code]);
        if (! $currency) {
            return;
        }

        session()->put('currency_code', $currency->code);
        session()->put('currency_symbol', $currency->symbol);
        session()->put('currency_exchange_rate', $currency->exchange_rate);
        session()->forget('default');
        session()->forget('usd');
        session()->forget(['builder.checkout.quote', 'builder.checkout.state']);
    }
}
