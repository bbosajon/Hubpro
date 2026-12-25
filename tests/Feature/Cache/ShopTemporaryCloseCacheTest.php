<?php

namespace Tests\Feature\Cache;

use App\Models\Product;
use App\Models\Shop;
use App\Services\Cache\AppCache;
use App\Services\New\ShopService;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ShopTemporaryCloseCacheTest extends TestCase
{
    use DatabaseTransactions;

    private const SELLER_ID = 987654321;

    protected function setUp(): void
    {
        parent::setUp();

        AppCache::forgetAll();
    }

    public function test_temporary_close_is_cached_per_seller_until_the_shop_changes(): void
    {
        $shop = Shop::create([
            'seller_id' => self::SELLER_ID,
            'author_type' => 'vendor',
            'name' => 'Temporary Close Cache Shop',
            'slug' => 'temporary-close-cache-shop-'.self::SELLER_ID,
            'address' => 'Temporary close street',
            'contact' => '01700000000',
            'temporary_close' => 0,
        ]);
        $shopService = $this->app->make(ShopService::class);

        [$cold, $coldQueries] = $this->countQueries(fn (): bool => $shopService->getCachedTemporaryClose(sellerId: self::SELLER_ID));
        [$warm, $warmQueries] = $this->countQueries(fn (): bool => $shopService->getCachedTemporaryClose(sellerId: self::SELLER_ID));

        $this->assertFalse($cold);
        $this->assertSame(1, $coldQueries);
        $this->assertFalse($warm);
        $this->assertSame(0, $warmQueries);

        $shop->update(['temporary_close' => 1]);

        $this->assertTrue($shopService->getCachedTemporaryClose(sellerId: self::SELLER_ID));
        $this->assertSame(1, (new Product)->forceFill(['added_by' => 'seller', 'user_id' => self::SELLER_ID])->is_shop_temporary_close);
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
