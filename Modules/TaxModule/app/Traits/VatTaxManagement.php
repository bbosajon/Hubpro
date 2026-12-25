<?php

namespace Modules\TaxModule\app\Traits;

use App\Enums\BusinessModule;
use Illuminate\Database\Eloquent\Model;
use Modules\TaxModule\app\Services\New\SystemTaxSetupService;
use Modules\TaxModule\app\Services\New\TaxableService;

trait VatTaxManagement
{
    use VatTaxConfiguration;

    public static function getTaxSystemType($getTaxVatList = true, $tax_payer = 'vendor', $businessModule = BusinessModule::RETAIL): array
    {
        return app(SystemTaxSetupService::class)->getCachedSystemTaxConfig(
            includeTaxVatList: $getTaxVatList,
            taxPayer: $tax_payer,
            businessModule: $businessModule,
        );
    }

    public static function getAddTaxData($taxableType, $taxableId, $taxIds = [], $taxFor = 'tax_for_orders', $businessModule = BusinessModule::RETAIL): void
    {
        if (getCheckAddonPublishedStatus(moduleName: 'TaxModule')) {
            $SystemTaxVat = self::findActiveDefaultSystemTaxSetup(businessModule: $businessModule);

            if ($SystemTaxVat === null) {
                return;
            }

            self::createTaxables(taxableType: $taxableType, taxableId: $taxableId, taxIds: $taxIds, systemTaxSetupId: $SystemTaxVat->id, taxFor: $taxFor);
        }
    }

    public static function getUpdateTaxData($taxableType, $taxableId, $taxIds = [], $oldTaxIds = [], $taxFor = 'tax_for_orders', $businessModule = BusinessModule::RETAIL): void
    {
        if (getCheckAddonPublishedStatus(moduleName: 'TaxModule')) {
            $newTaxVatIds = array_map('intval', $taxIds ?? []);
            sort($newTaxVatIds);
            sort($oldTaxIds);

            if ($newTaxVatIds != $oldTaxIds) {
                app(TaxableService::class)->deleteBy(params: [
                    'tax_id' => $oldTaxIds,
                    'taxable_type' => $taxableType,
                    'taxable_id' => $taxableId,
                    'tax_for' => $taxFor,
                ]);
                $SystemTaxVat = self::findActiveDefaultSystemTaxSetup(businessModule: $businessModule);

                if ($SystemTaxVat === null) {
                    return;
                }

                self::createTaxables(taxableType: $taxableType, taxableId: $taxableId, taxIds: $taxIds, systemTaxSetupId: $SystemTaxVat->id, taxFor: $taxFor);
            }
        }
    }

    private static function findActiveDefaultSystemTaxSetup(string $businessModule): ?Model
    {
        return app(SystemTaxSetupService::class)->findBy(
            params: ['is_active' => 1, 'business_module' => $businessModule, 'is_default' => 1],
            relations: [],
        );
    }

    private static function createTaxables($taxableType, $taxableId, $taxIds, $systemTaxSetupId, $taxFor): void
    {
        $taxableService = app(TaxableService::class);

        foreach ($taxIds as $tax_id) {
            $taxableService->create(data: [
                'taxable_type' => $taxableType,
                'taxable_id' => $taxableId,
                'system_tax_setup_id' => $systemTaxSetupId,
                'tax_id' => $tax_id,
                'tax_for' => $taxFor,
            ]);
        }
    }
}
