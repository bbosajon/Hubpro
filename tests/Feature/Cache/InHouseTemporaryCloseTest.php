<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Models\BusinessSetting;
use App\Models\Product;
use App\Services\New\ProductService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class InHouseTemporaryCloseTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const CODE_PREFIX = 'INHOUSETEMPCLOSE';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
    }

    public function test_in_house_shop_temporary_close_reads_live_from_settings_without_a_stale_cache(): void
    {
        $this->setTemporaryCloseStatus(1);
        Cache::flush();
        RequestMemo::forgetPrefixed(prefix: 'web-config:');

        $this->assertTrue(isInHouseShopTemporarilyClosed());

        $this->setTemporaryCloseStatus(0);
        RequestMemo::forgetPrefixed(prefix: 'web-config:');

        $this->assertFalse(isInHouseShopTemporarilyClosed());
    }

    public function test_in_house_products_are_treated_as_closed_from_a_console_context(): void
    {
        $this->setTemporaryCloseStatus(1);
        Cache::flush();
        RequestMemo::forgetPrefixed(prefix: 'web-config:');

        $product = $this->adminProduct();

        $this->assertSame(1, $product->refresh()->is_shop_temporary_close);

        $this->setTemporaryCloseStatus(0);
        RequestMemo::forgetPrefixed(prefix: 'web-config:');

        $this->assertSame(0, $product->refresh()->is_shop_temporary_close);
    }

    public function test_one_web_request_performs_no_cache_writes_for_the_removed_key(): void
    {
        Cache::flush();

        $this->get('/');

        $this->assertTrue(Cache::missing(IN_HOUSE_SHOP_TEMPORARY_CLOSE_STATUS));
    }

    private function setTemporaryCloseStatus(int $status): void
    {
        BusinessSetting::query()->updateOrCreate(
            ['type' => 'temporary_close'],
            ['value' => json_encode(['status' => $status])],
        );
    }

    private function adminProduct(): Product
    {
        return Product::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => ProductService::ADDED_BY_ADMIN,
            'user_id' => 0,
            'shop_id' => 0,
            'name' => 'In house temp close product',
            'slug' => 'in-house-temp-close-product-'.uniqid(),
            'code' => self::CODE_PREFIX.uniqid(),
            'category_id' => $this->categoryId(),
            'category_ids' => json_encode([]),
            'unit' => 'pc',
            'product_type' => 'physical',
            'details' => 'In house temp close product',
            'colors' => json_encode([]),
            'choice_options' => json_encode([]),
            'attributes' => json_encode([]),
            'images' => json_encode([]),
            'unit_price' => 100,
            'discount' => 0,
            'discount_type' => 'flat',
            'current_stock' => 5,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => 'approved',
        ]);
    }

    private function categoryId(): int
    {
        return (int) DB::table('categories')->where('position', 0)->value('id');
    }
}
