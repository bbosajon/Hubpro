<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Modules\TaxModule\app\Models\SystemTaxSetup;
use Modules\TaxModule\app\Models\Tax;
use Modules\TaxModule\app\Services\New\SystemTaxSetupService;
use Modules\TaxModule\app\Services\New\TaxService;
use Modules\TaxModule\app\Traits\VatTaxManagement;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class TaxConfigCacheTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use VatTaxManagement;

    private string $scratchModulesRoot;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();

        $this->scratchModulesRoot = storage_path('framework/testing/tax-config-cache-'.getmypid());

        SystemTaxSetup::query()->where('business_module', BusinessModule::WHOLESALE)->delete();
        Tax::query()->where('business_module', BusinessModule::WHOLESALE)->delete();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratchModulesRoot);
        config(['modules.paths.modules' => base_path('Modules')]);
        RequestMemo::flush();

        parent::tearDown();
    }

    private function seedSystemTaxSetup(): SystemTaxSetup
    {
        return SystemTaxSetup::query()->create([
            'tax_type' => 'product_wise',
            'country_code' => null,
            'tax_payer' => SystemTaxSetupService::TAX_PAYER_VENDOR,
            'business_module' => BusinessModule::WHOLESALE,
            'is_default' => true,
            'is_active' => 1,
            'is_included' => 0,
        ]);
    }

    private function seedTax(float $rate): Tax
    {
        return Tax::query()->create([
            'name' => 'VAT',
            'tax_rate' => $rate,
            'is_default' => true,
            'is_active' => 1,
            'business_module' => BusinessModule::WHOLESALE,
        ]);
    }

    public function test_the_module_helper_and_the_trait_share_one_cached_result(): void
    {
        $this->seedSystemTaxSetup();
        $this->seedTax(5.0);

        $fromHelper = getTaxModuleSystemTypesConfig(businessModule: BusinessModule::WHOLESALE);

        DB::enableQueryLog();

        $fromTrait = self::getTaxSystemType(businessModule: BusinessModule::WHOLESALE);

        $this->assertSame([], DB::getQueryLog(), 'A second call with the same parameters must be served from cache.');
        $this->assertSame($fromHelper['SystemTaxVat']->id, $fromTrait['SystemTaxVat']->id);
        $this->assertSame($fromHelper['taxVats']->pluck('id')->all(), $fromTrait['taxVats']->pluck('id')->all());

        DB::disableQueryLog();
    }

    public function test_the_old_cache_registry_key_is_no_longer_used(): void
    {
        $this->seedSystemTaxSetup();
        $this->seedTax(5.0);

        getTaxModuleSystemTypesConfig(businessModule: BusinessModule::WHOLESALE);

        $this->assertSame([], Cache::get('cache_tax_system_types_and_config', []));
    }

    public function test_updating_a_tax_row_invalidates_the_cached_system_tax_config(): void
    {
        $this->seedSystemTaxSetup();
        $tax = $this->seedTax(5.0);

        $before = self::getTaxSystemType(businessModule: BusinessModule::WHOLESALE);
        $this->assertSame(5.0, (float) $before['taxVats']->first()->tax_rate);

        app(TaxService::class)->update(id: $tax->id, data: ['name' => 'VAT', 'tax_rate' => 12.5, 'status' => 1]);

        $after = self::getTaxSystemType(businessModule: BusinessModule::WHOLESALE);
        $this->assertSame(12.5, (float) $after['taxVats']->first()->tax_rate);
    }

    public function test_bulk_update_where_invalidates_the_cached_system_tax_config(): void
    {
        $setup = $this->seedSystemTaxSetup();
        $this->seedTax(5.0);

        self::getTaxSystemType(businessModule: BusinessModule::WHOLESALE);

        app(SystemTaxSetupService::class)->updateWhere(
            params: ['id' => $setup->id],
            data: ['tax_type' => 'category_wise'],
        );

        $after = self::getTaxSystemType(businessModule: BusinessModule::WHOLESALE);
        $this->assertSame('category_wise', $after['SystemTaxVatType']);
        $this->assertTrue($after['categoryWiseTax']);
    }

    public function test_bulk_update_or_insert_on_tax_service_invalidates_the_cached_system_tax_config(): void
    {
        $this->seedSystemTaxSetup();
        $tax = $this->seedTax(5.0);

        self::getTaxSystemType(businessModule: BusinessModule::WHOLESALE);

        app(TaxService::class)->updateOrInsert(
            params: ['id' => $tax->id],
            data: ['tax_rate' => 20.0],
        );

        $after = self::getTaxSystemType(businessModule: BusinessModule::WHOLESALE);
        $this->assertSame(20.0, (float) $after['taxVats']->first()->tax_rate);
    }

    public function test_toggling_the_addon_changes_the_cached_result_immediately(): void
    {
        $this->seedSystemTaxSetup();
        $this->seedTax(5.0);

        $published = self::getTaxSystemType(businessModule: BusinessModule::WHOLESALE);
        $this->assertNotNull($published['SystemTaxVat']);
        $this->assertTrue($published['SystemTaxVat']->exists);

        File::ensureDirectoryExists($this->scratchModulesRoot);
        config(['modules.paths.modules' => $this->scratchModulesRoot]);
        forgetAddonPublishedStatuses();

        $unpublished = self::getTaxSystemType(businessModule: BusinessModule::WHOLESALE);

        $this->assertNull($unpublished['SystemTaxVat']);
        $this->assertSame('order_wise', $unpublished['SystemTaxVatType']);
        $this->assertCount(0, $unpublished['taxVats']);

        config(['modules.paths.modules' => base_path('Modules')]);
        forgetAddonPublishedStatuses();

        $republished = self::getTaxSystemType(businessModule: BusinessModule::WHOLESALE);
        $this->assertNotNull($republished['SystemTaxVat']);
    }
}
