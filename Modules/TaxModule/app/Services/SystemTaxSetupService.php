<?php

namespace Modules\TaxModule\app\Services;

use Modules\TaxModule\app\Traits\VatTaxConfiguration;

class SystemTaxSetupService
{
    use VatTaxConfiguration;

    public static function getSystemTaxSetupData(object|array $request): array
    {
        return [
            'tax_type' => $request['tax_type'] ?? 'order_wise',
            'tax_ids' => $request['tax_ids'],
            'is_included' => $request['tax_status'] == 'include' ? 1 : 0,
            'country_code' => self::getCountryType() !== 'single' ? $request['country_code'] ?? null : null,
        ];
    }
}
