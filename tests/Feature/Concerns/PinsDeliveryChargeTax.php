<?php

namespace Tests\Feature\Concerns;

use App\Services\Cache\AppCache;
use App\Utils\CartManager;
use App\Utils\RequestMemo;
use Modules\TaxModule\app\Models\SystemTaxSetup;
use Modules\TaxModule\app\Models\Tax;
use Modules\TaxModule\app\Models\TaxAdditionalSetup;
use Modules\TaxModule\app\Services\New\SystemTaxSetupService;

trait PinsDeliveryChargeTax
{
    private function pinOrderWiseTaxWithDeliveryCharge(string $businessModule, float $orderTaxRate, float $deliveryChargeTaxRate): void
    {
        if (! addon_published_status('TaxModule')) {
            $this->markTestSkipped('TaxModule is not published.');
        }

        $systemTaxSetupIds = SystemTaxSetup::query()->where('business_module', $businessModule)->pluck('id');
        TaxAdditionalSetup::query()->whereIn('system_tax_setup_id', $systemTaxSetupIds)->delete();
        SystemTaxSetup::query()->whereIn('id', $systemTaxSetupIds)->delete();
        Tax::query()->where('business_module', $businessModule)->update(['is_default' => 0]);

        $orderTax = Tax::query()->create([
            'name' => 'Order VAT',
            'tax_rate' => $orderTaxRate,
            'is_default' => 1,
            'is_active' => 1,
            'business_module' => $businessModule,
        ]);
        $deliveryChargeTax = Tax::query()->create([
            'name' => 'Delivery VAT',
            'tax_rate' => $deliveryChargeTaxRate,
            'is_default' => 1,
            'is_active' => 1,
            'business_module' => $businessModule,
        ]);

        $systemTaxSetup = SystemTaxSetup::query()->create([
            'tax_type' => 'order_wise',
            'country_code' => null,
            'tax_payer' => SystemTaxSetupService::TAX_PAYER_VENDOR,
            'business_module' => $businessModule,
            'is_default' => 1,
            'is_active' => 1,
            'is_included' => 0,
            'tax_ids' => [(string) $orderTax->id],
        ]);

        TaxAdditionalSetup::query()->create([
            'name' => 'tax_on_delivery_charge',
            'system_tax_setup_id' => $systemTaxSetup->id,
            'tax_ids' => [(string) $deliveryChargeTax->id],
            'is_active' => 1,
        ]);

        AppCache::forgetAll();
        RequestMemo::flush();
        CartManager::resetCartRequestCache();
    }
}
