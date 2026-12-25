<?php

use App\Utils\Helpers;

if (! function_exists('roundMoney')) {
    function roundMoney(float|int|null $value, int $decimals): float
    {
        $factor = 10 ** max(0, $decimals);
        $rounded = round(round(((float) $value) * $factor, 6)) / $factor;

        return $rounded == 0 ? 0.0 : $rounded;
    }
}

if (! function_exists('getMoneyDecimals')) {
    function getMoneyDecimals(): int
    {
        $decimals = getWebConfig(name: 'decimal_point_settings');

        return is_numeric($decimals) ? max(0, (int) $decimals) : 2;
    }
}

if (! function_exists('loadCurrency')) {
    function loadCurrency(): void
    {
        $defaultCurrency = getWebConfig(name: 'system_default_currency');
        $currentCurrencyInfo = session('system_default_currency_info');
        if (! session()->has('system_default_currency_info') || $defaultCurrency != $currentCurrencyInfo['id']) {
            $id = getWebConfig(name: 'system_default_currency');
            $currency = Helpers::getCurrencyById($id);
            session()->put('system_default_currency_info', $currency);
            session()->put('currency_code', $currency->code);
            session()->put('currency_symbol', $currency->symbol);
            session()->put('currency_exchange_rate', $currency->exchange_rate);
            session()->forget('usd');
            session()->forget('default');
            $usd = exchangeRate(USD);
            session()->put('usd', $usd);
        }
    }
}

if (! function_exists('currencyConverter')) {
    function currencyConverter(?float $amount = 0, string $to = USD): float|int
    {
        $amount = is_null($amount) ? 0 : $amount;
        $currencyModel = getWebConfig('currency_model');
        if ($currencyModel == MULTI_CURRENCY) {
            $default = Helpers::getCurrencyById(getWebConfig('system_default_currency'))->exchange_rate;
            $exchangeRate = exchangeRate($to);
            $rate = $default / $exchangeRate;
            if ($amount == 0 || floatval($rate) == 0.0) {
                $value = $amount;
            } else {
                $value = $amount / floatval($rate);
            }
        } else {
            $value = $amount;
        }

        return $value;
    }
}

if (! function_exists('currencyDecimalPlaces')) {
    function currencyDecimalPlaces(): int
    {
        return getMoneyDecimals();
    }
}

if (! function_exists('roundCurrencyHalfUp')) {
    function roundCurrencyHalfUp(float|int|string|null $amount): float
    {
        $factor = pow(10, currencyDecimalPlaces());

        return round(round((float) $amount * $factor, 6)) / $factor;
    }
}

if (! function_exists('roundCurrencyDown')) {
    function roundCurrencyDown(float|int|string|null $amount): float
    {
        $factor = pow(10, currencyDecimalPlaces());

        return floor(round((float) $amount * $factor, 6)) / $factor;
    }
}

if (! function_exists('usdToDefaultCurrencyRate')) {
    function usdToDefaultCurrencyRate(): float|int
    {
        if (getWebConfig('currency_model') != MULTI_CURRENCY) {
            return 1;
        }

        if (session()->has('default')) {
            $default = session('default');
        } else {
            $default = Helpers::getCurrencyById(getWebConfig('system_default_currency'))->exchange_rate;
            session()->put('default', $default);
        }

        if (session()->has('usd')) {
            $usd = session('usd');
        } else {
            $usd = exchangeRate(USD);
            session()->put('usd', $usd);
        }

        return $default / $usd;
    }
}

if (! function_exists('usdToDefaultCurrency')) {
    function usdToDefaultCurrency(float|int|string|null $amount = 0): float|int
    {
        return roundCurrencyHalfUp(amount: (float) $amount * usdToDefaultCurrencyRate());
    }
}

if (! function_exists('usdToDefaultCurrencyRoundedDown')) {
    function usdToDefaultCurrencyRoundedDown(float|int|string|null $amount = 0): float|int
    {
        return roundCurrencyDown(amount: (float) $amount * usdToDefaultCurrencyRate());
    }
}

if (! function_exists('webCurrencyConverter')) {
    function webCurrencyConverter(string|int|float|null $amount = 0): float|string
    {
        loadCurrency();
        $currencyModel = getWebConfig('currency_model');
        if ($currencyModel == MULTI_CURRENCY) {
            if (session()->has('usd')) {
                $usd = session('usd');
            } else {
                $usd = Helpers::getCurrencyByCode('USD')->exchange_rate;
                session()->put('usd', $usd);
            }
            $myCurrency = session('currency_exchange_rate');
            $rate = $myCurrency / $usd;
        } else {
            $rate = 1;
        }

        return setCurrencySymbol(amount: roundCurrencyHalfUp(amount: (float) $amount * $rate), currencyCode: getCurrencyCode(type: 'web'), type: 'web');
    }
}

if (! function_exists('loyaltyPointToLocalCurrency')) {
    function loyaltyPointToLocalCurrency(?float $amount = 0, string $type = 'default'): string
    {
        $pointsPerUsd = (float) getWebConfig(name: 'loyalty_point_exchange_rate');
        $value = $pointsPerUsd > 0 ? ($amount ?? 0) / $pointsPerUsd : 0;

        if (getWebConfig(name: 'currency_model') == MULTI_CURRENCY) {
            $value = $value * session('currency_exchange_rate') / exchangeRate(USD);
        }

        if ($type == 'web') {
            return setCurrencySymbol(amount: $value, currencyCode: session('currency_code') ?? getCurrencyCode(), type: 'web');
        }

        return (string) roundMoney(value: $value, decimals: getMoneyDecimals());
    }
}

if (! function_exists('webCurrencyConverterCompact')) {
    function webCurrencyConverterCompact(string|int|float|null $amount = 0): string
    {
        return setCurrencySymbolCompact(amount: webCurrencyConverterOnlyDigit(amount: $amount), currencyCode: getCurrencyCode(type: 'web'), type: 'web');
    }
}

if (! function_exists('setCurrencySymbolCompact')) {
    function setCurrencySymbolCompact(string|int|float|null $amount = 0, string $currencyCode = USD, string $type = 'default'): string
    {
        $absolute = abs((float) $amount);

        if ($absolute < 1_000_000) {
            return setCurrencySymbol(amount: $amount, currencyCode: $currencyCode, type: $type);
        }

        $digits = $absolute >= 1_000_000_000
            ? number_format($absolute / 1_000_000_000, 2).'B'
            : number_format($absolute / 1_000_000, 2).'M';
        $sign = (float) $amount < 0 ? '-' : '';
        $symbol = getCurrencySymbol(currencyCode: $currencyCode, type: $type);

        return getWebConfig('currency_symbol_position') === 'left' ? $sign.$symbol.$digits : $sign.$digits.$symbol;
    }
}

if (! function_exists('webCurrencyConverterOnlyDigit')) {
    function webCurrencyConverterOnlyDigit(string|int|float|null $amount = 0): float|string
    {
        loadCurrency();
        $currencyModel = getWebConfig('currency_model');
        if ($currencyModel == MULTI_CURRENCY) {
            if (session()->has('usd')) {
                $usd = session('usd');
            } else {
                $usd = Helpers::getCurrencyByCode('USD')->exchange_rate;
                session()->put('usd', $usd);
            }
            $myCurrency = session('currency_exchange_rate');
            $rate = $myCurrency / $usd;
        } else {
            $rate = 1;
        }

        return roundCurrencyHalfUp(amount: (float) $amount * $rate);
    }
}

if (! function_exists('usdToAnotherCurrencyConverter')) {
    function usdToAnotherCurrencyConverter(string $currencyCode, string|int|float|null $amount = 0): float|string
    {
        if ($currencyCode == 'USD') {
            return $amount;
        }
        $usd = Helpers::getCurrencyByCode('USD')->exchange_rate;
        $myCurrency = Helpers::getCurrencyByCode($currencyCode)->exchange_rate;
        $rate = $myCurrency / $usd;

        return roundCurrencyHalfUp(amount: (float) $amount * $rate);
    }
}

if (! function_exists('exchangeRate')) {
    function exchangeRate(string $currencyCode = USD): float|int
    {
        return Helpers::getCurrencyByCode($currencyCode)?->exchange_rate ?? 1;
    }
}

if (! function_exists('getCurrencySymbol')) {
    function getCurrencySymbol(string $currencyCode = USD, string $type = 'default'): float|int|string
    {
        loadCurrency();
        if ($type == 'web' && session()->has('currency_symbol')) {
            $currentSymbol = session('currency_symbol');
        } else {
            $systemDefaultCurrencyInfo = session('system_default_currency_info');
            $currentSymbol = $systemDefaultCurrencyInfo->symbol;
        }

        return $currentSymbol;
    }
}

if (! function_exists('setCurrencySymbol')) {
    function setCurrencySymbol(string|int|float|null $amount = 0, string $currencyCode = USD, string $type = 'default'): string
    {
        $decimals = getMoneyDecimals();
        $rounded = roundMoney(value: (float) $amount, decimals: $decimals);
        $sign = $rounded < 0 ? '-' : '';
        $digits = number_format(abs($rounded), $decimals);
        $symbol = getCurrencySymbol(currencyCode: $currencyCode, type: $type);

        return getWebConfig('currency_symbol_position') === 'left' ? $sign.$symbol.$digits : $sign.$digits.$symbol;
    }
}

if (! function_exists('getCurrencyCode')) {
    function getCurrencyCode(string $type = 'default'): string
    {
        if ($type == 'web') {
            $currencyCode = session('currency_code');
        } else {
            if (session()->has('system_default_currency_info')) {
                $currencyCode = session('system_default_currency_info')->code;
            } else {
                $currencyId = getWebConfig('system_default_currency');
                $currencyCode = Helpers::getCurrencyById($currencyId)->code;
            }
        }

        return $currencyCode;
    }
}

if (! function_exists('getFormatCurrency')) {
    function getFormatCurrency(string|int|float $amount): string
    {
        $suffixes = ['1t+' => 1000000000000, 'B+' => 1000000000, 'M+' => 1000000, 'K+' => 1000];
        foreach ($suffixes as $suffix => $factor) {
            if ($amount >= $factor) {
                $div = $amount / $factor;
                $formattedValue = number_format($div, 1).$suffix;
                break;
            }
        }

        if (! isset($formattedValue)) {
            $formattedValue = number_format($amount, currencyDecimalPlaces());
        }

        return $formattedValue;
    }
}

if (! function_exists('getProductPriceByType')) {
    function getProductPriceByType($product, $type, $result = 'value', $price = 0, $from = 'web'): float|int|string
    {
        if ($type == 'discount') {
            if ((isset($product['clearanceSale']) && $product['clearanceSale']) || isset($product['clearance_sale']) && $product['clearance_sale']) {
                $clearanceSale = $product['clearanceSale'] ?? $product['clearance_sale'];
                if ($clearanceSale['discount_type'] == 'percentage') {
                    $amount = round($clearanceSale['discount_amount'], (! empty($decimalPointSettings) ? $decimalPointSettings : 0));

                    return $result == 'value' ? $amount : $amount.'%';
                } elseif ($clearanceSale['discount_type'] == 'flat') {
                    return $result == 'value' ? $clearanceSale['discount_amount'] : webCurrencyConverter(amount: $clearanceSale['discount_amount']);
                }
            } elseif (isset($product['discount_type']) && $product['discount_type'] == 'percent') {
                $amount = round($product['discount'], (! empty($decimalPointSettings) ? $decimalPointSettings : 0));

                return $result == 'value' ? $amount : $amount.'%';
            } elseif (isset($product['discount_type']) && $product['discount_type'] == 'flat') {
                return $result == 'value' ? $product['discount'] : webCurrencyConverter(amount: $product['discount']);
            }
        }

        if ($type == 'discount_type') {
            $discountType = $product['discount_type'];
            if ((isset($product['clearanceSale']) && $product['clearanceSale']) || isset($product['clearance_sale']) && $product['clearance_sale']) {
                $clearanceSale = $product['clearanceSale'] ?? $product['clearance_sale'];
                $discountType = $clearanceSale['discount_type'];
            }

            return $discountType;
        }

        if ($type == 'discounted_unit_price') {
            $unitPrice = $price != 0 ? $price : $product['unit_price'];
            if ((isset($product['clearanceSale']) && $product['clearanceSale']) || isset($product['clearance_sale']) && $product['clearance_sale']) {
                $amount = $unitPrice - getProductPriceByType(product: $product, type: 'discounted_amount', result: 'value', price: $unitPrice);
            } else {
                $amount = $unitPrice - (getProductDiscount(product: $product, price: $unitPrice));
            }

            if ($from == 'panel') {
                return $result == 'value' ? $amount : setCurrencySymbol(amount: usdToDefaultCurrency(amount: $amount), currencyCode: getCurrencyCode());
            }

            return $result == 'value' ? $amount : webCurrencyConverter(amount: $amount);
        }

        if ($type == 'discounted_amount') {
            if ((isset($product['clearanceSale']) && $product['clearanceSale']) || isset($product['clearance_sale']) && $product['clearance_sale']) {
                $clearanceSale = $product['clearanceSale'] ?? $product['clearance_sale'];
                $discountAmount = 0;
                if ($clearanceSale['discount_type'] == 'percentage') {
                    $discountAmount = ($price * getProductPriceByType(product: $product, type: 'discount', result: 'value')) / 100;
                } elseif ($clearanceSale['discount_type'] == 'flat') {
                    $discountAmount = $clearanceSale['discount_amount'];
                }

                $amount = floatval($discountAmount);
            } else {
                $amount = getProductDiscount(product: $product, price: $price);
            }
            if ($from == 'panel') {
                return $result == 'value' ? $amount : setCurrencySymbol(amount: usdToDefaultCurrency(amount: $amount), currencyCode: getCurrencyCode());
            }

            return $result == 'value' ? $amount : webCurrencyConverter(amount: $amount);
        }

        return 0;
    }
}
