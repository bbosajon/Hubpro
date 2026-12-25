<?php

namespace Tests\Feature\Cache;

use App\Services\New\DeliveryCountryCodeService;
use App\Services\New\DeliveryRestriction\CountryCodeService;
use App\Services\New\DeliveryRestriction\ZipCodeService;
use App\Services\New\DeliveryZipCodeService;
use App\Traits\CommonTrait;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ShippingZoneCacheTest extends TestCase
{
    use DatabaseTransactions;

    private const COUNTRY_CODE = 'BD';

    private const COUNTRY_NAME = 'Bangladesh';

    private const ZIP_CODE = '99887';

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('delivery_country_codes')->delete();
        DB::table('delivery_zip_codes')->delete();
        Cache::flush();
    }

    public function test_country_codes_have_one_cached_owner_shared_by_the_helpers(): void
    {
        $countryCodeService = $this->app->make(CountryCodeService::class);
        $helpers = $this->commonTraitUser();
        $record = $this->app->make(DeliveryCountryCodeService::class)->create(data: ['country_code' => self::COUNTRY_CODE]);

        [$countries, $coldQueries] = $this->countQueries(fn () => $countryCodeService->getCachedAllowedCountries());

        $this->assertSame(1, $coldQueries);
        $this->assertSame([['code' => self::COUNTRY_CODE, 'name' => self::COUNTRY_NAME]], $countries->all());

        [$helperCountries, $warmQueries] = $this->countQueries(fn () => [
            $countryCodeService->isAllowed(countryName: self::COUNTRY_NAME),
            $helpers->get_delivery_country_array(),
            $helpers->delivery_country_exist_check(self::COUNTRY_NAME),
        ]);

        $this->assertSame(0, $warmQueries);
        $this->assertTrue($helperCountries[0]);
        $this->assertSame([self::COUNTRY_CODE], array_column($helperCountries[1], 'code'));
        $this->assertTrue($helperCountries[2]);

        $this->app->make(DeliveryCountryCodeService::class)->delete(id: $record->id);

        $this->assertFalse($countryCodeService->isAllowed(countryName: self::COUNTRY_NAME));
        $this->assertFalse($helpers->delivery_country_exist_check(self::COUNTRY_NAME));
    }

    public function test_zip_codes_have_one_cached_owner_shared_by_the_helpers(): void
    {
        $zipCodeService = $this->app->make(ZipCodeService::class);
        $deliveryZipCodeService = $this->app->make(DeliveryZipCodeService::class);
        $helpers = $this->commonTraitUser();
        $deliveryZipCodeService->create(data: ['zipcode' => self::ZIP_CODE]);

        [$zipCodes, $coldQueries] = $this->countQueries(fn () => $zipCodeService->getCachedAllowedZipCodes());

        $this->assertSame(1, $coldQueries);
        $this->assertSame([self::ZIP_CODE], $zipCodes);

        [$checks, $warmQueries] = $this->countQueries(fn () => [
            $zipCodeService->isAllowed(zipCode: self::ZIP_CODE),
            $helpers->delivery_zipcode_exist_check(self::ZIP_CODE),
        ]);

        $this->assertSame(0, $warmQueries);
        $this->assertSame([true, true], $checks);

        $deliveryZipCodeService->updateWhere(params: ['zipcode' => self::ZIP_CODE], data: ['zipcode' => '11223']);

        $this->assertFalse($zipCodeService->isAllowed(zipCode: self::ZIP_CODE));
        $this->assertFalse($helpers->delivery_zipcode_exist_check(self::ZIP_CODE));
        $this->assertTrue($zipCodeService->isAllowed(zipCode: '11223'));
    }

    private function commonTraitUser(): object
    {
        return new class
        {
            use CommonTrait;
        };
    }

    /**
     * @return array{0: mixed, 1: int}
     */
    private function countQueries(Closure $read): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $value = $read();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$value, $queries];
    }
}
