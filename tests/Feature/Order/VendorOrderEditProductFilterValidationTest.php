<?php

namespace Tests\Feature\Order;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class VendorOrderEditProductFilterValidationTest extends ContractTestCase
{
    use InteractsWithApiTestEnvironment;
    use PinsCurrencies;
    use SeedsMobileAuth;

    private const V6_SELLER_TOKEN = 'ordereditfiltervendortoken0000000001';

    protected string $apiPrefix = 'api/v6';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_DEFAULT, defaultCode: 'LRC');
    }

    public static function invalidFilters(): array
    {
        return [
            'an array minimum price' => ['min_price[]=1', 'min_price'],
            'an array maximum price' => ['max_price[]=1', 'max_price'],
            'an array currency code' => ['currency_code[]=ALT', 'currency_code'],
            'a negative minimum price' => ['min_price=-1', 'min_price'],
        ];
    }

    #[Test]
    #[DataProvider('invalidFilters')]
    public function an_invalid_price_filter_is_refused_with_a_validation_error(string $query, string $field): void
    {
        $seller = $this->seedApiSeller(['auth_token' => self::V6_SELLER_TOKEN]);

        $response = $this->apiGet('seller/products/all?'.$query, $this->bearer($seller['token']))->assertStatus(422);

        $this->assertContains($field, collect($response->json('errors'))->pluck('error_code')->all());
    }

    #[Test]
    public function price_bounds_in_a_currency_are_accepted(): void
    {
        $seller = $this->seedApiSeller(['auth_token' => self::V6_SELLER_TOKEN]);

        $this->apiGet('seller/products/all?min_price=30&max_price=62&currency_code=LRC', $this->bearer($seller['token']))
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200');
    }
}
