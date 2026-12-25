<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Enums\DealType;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Services\New\CategoryService;
use App\Services\New\Deal\FlashDealService;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Cache\Concerns\PhaseSevenBaselines;
use Tests\Feature\Cache\Concerns\PinsBaselineScheduleWindows;
use Tests\Feature\Concerns\PinsActiveLanguages;
use Tests\TestCase;

class CatalogueApiCacheTest extends TestCase
{
    use DatabaseTransactions;
    use PhaseSevenBaselines;
    use PinsActiveLanguages;
    use PinsBaselineScheduleWindows;

    private const HOME_CATEGORIES_URI = 'api/v6/categories/home';

    private const HOME_SECTION_PRODUCT_LIMIT = 8;

    private const VOLATILE_KEYS = ['created_at', 'updated_at', '_volatile_fields_stripped'];

    private const ADDITIVE_PRODUCT_KEYS = ['order_details_count', 'order_details_sum_qty'];

    private const BASELINE_LOCALES = ['en', 'ar'];

    protected function setUp(): void
    {
        parent::setUp();

        AppCache::forgetAll();
        $this->activateLanguages(codes: self::BASELINE_LOCALES);
    }

    public static function baselineEndpoints(): array
    {
        $endpoints = [
            'brands' => 'api/v6/brands',
            'banners' => 'api/v6/banners',
            'flash-deals' => 'api/v6/flash-deals',
            'products-latest' => 'api/v6/products/latest',
        ];

        $cases = [];

        foreach ($endpoints as $baseline => $uri) {
            foreach (self::BASELINE_LOCALES as $locale) {
                $cases[$baseline.' '.$locale] = [$baseline, $uri, $locale];
            }
        }

        return $cases;
    }

    #[DataProvider('baselineEndpoints')]
    public function test_cold_and_warm_responses_equal_the_phase_seven_baseline(string $baseline, string $uri, string $locale): void
    {
        $this->pinScheduleWindowsAsRecorded();

        $expected = $this->baseline(name: $baseline.'-'.$locale, capture: fn (): array => $this->getJson($uri, ['lang' => $locale])->assertOk()->json());

        $cold = $this->getJson($uri, ['lang' => $locale])->assertOk()->json();
        $warm = $this->getJson($uri, ['lang' => $locale])->assertOk()->json();

        $this->assertSame($expected, $this->normalize($cold));
        $this->assertSame($expected, $this->normalize($warm));
    }

    public function test_home_categories_equal_the_phase_seven_baseline_in_english_and_arabic(): void
    {
        $this->pinScheduleWindowsAsRecorded();

        foreach (self::BASELINE_LOCALES as $locale) {
            $expected = $this->baseline(
                name: 'categories-home-'.$locale,
                capture: fn (): array => $this->getJson(self::HOME_CATEGORIES_URI, ['lang' => $locale])->assertOk()->json(),
            )['content']['data'];

            foreach (['cold', 'warm'] as $pass) {
                $actual = $this->normalize($this->getJson(self::HOME_CATEGORIES_URI, ['lang' => $locale])->assertOk()->json())['content']['data'];

                $this->assertSame(array_column($expected, 'id'), array_column($actual, 'id'), "{$locale} {$pass}: home category ids");

                foreach ($expected as $index => $expectedCategory) {
                    $actualCategory = $actual[$index];

                    $this->assertSame(
                        array_diff_key($expectedCategory, ['products' => true]),
                        array_diff_key($actualCategory, ['products' => true]),
                        "{$locale} {$pass}: category {$expectedCategory['id']} fields",
                    );
                    $this->assertCount(count($expectedCategory['products']), $actualCategory['products']);

                    $actualProducts = array_column($actualCategory['products'], null, 'id');

                    foreach ($expectedCategory['products'] as $expectedProduct) {
                        if (isset($actualProducts[$expectedProduct['id']])) {
                            $this->assertSame($expectedProduct, $actualProducts[$expectedProduct['id']], "{$locale} {$pass}: product {$expectedProduct['id']}");
                        }
                    }
                }
            }
        }
    }

    public function test_home_categories_flip_flash_deal_state_on_the_next_call_without_any_save(): void
    {
        $productId = $this->homeProductWithoutFlashDeal();
        $dealId = $this->insertRunningFlashDeal(productId: $productId);

        $this->assertSame(1, $this->homeProduct(productId: $productId)['flash_deal_status']);
        $this->assertHomeSectionIdsAreWarm();

        $catalogVersion = $this->groupVersion(CacheGroup::CATEGORIES);
        $promotionsVersion = $this->groupVersion(CacheGroup::PROMOTIONS);

        DB::table('flash_deals')->where('id', $dealId)->update(['end_date' => now()->subDay()->toDateString()]);

        $this->assertSame(0, $this->homeProduct(productId: $productId)['flash_deal_status']);
        $this->assertSame($catalogVersion, $this->groupVersion(CacheGroup::CATEGORIES));
        $this->assertSame($promotionsVersion, $this->groupVersion(CacheGroup::PROMOTIONS));
        $this->assertHomeSectionIdsAreWarm();
    }

    public function test_admin_ending_a_flash_deal_early_shows_in_home_categories_on_the_next_call(): void
    {
        $productId = $this->homeProductWithoutFlashDeal();
        $dealId = $this->insertRunningFlashDeal(productId: $productId);

        $this->assertSame(1, $this->homeProduct(productId: $productId)['flash_deal_status']);

        $this->assertTrue(app(FlashDealService::class)->updateStatus(id: $dealId, status: false));

        $this->assertSame(0, $this->homeProduct(productId: $productId)['flash_deal_status']);
    }

    public function test_guest_and_customer_get_their_own_owner_flags_from_the_same_cached_home_entry(): void
    {
        $productId = $this->homeProductWithoutFlashDeal();
        $customer = $this->customer();

        DB::table('wishlists')->insert(['customer_id' => $customer->id, 'product_id' => $productId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_compares')->insert(['user_id' => $customer->id, 'product_id' => $productId, 'created_at' => now(), 'updated_at' => now()]);

        $guestProduct = $this->homeProduct(productId: $productId);
        $guestFlags = $this->ownerFlags();

        Passport::actingAs($customer, [], 'api');

        $customerProduct = $this->homeProduct(productId: $productId);
        $customerFlags = $this->ownerFlags();

        $this->assertSame([0, 0], [$guestProduct['wish_list_count'], $guestProduct['is_in_compare_list']]);
        $this->assertSame([1, 1], [$customerProduct['wish_list_count'], $customerProduct['is_in_compare_list']]);
        $this->assertSame([], array_filter($guestFlags));
        $this->assertSame([$productId => 2], array_filter($customerFlags));
        $this->assertHomeSectionIdsAreWarm();
    }

    public function test_language_wise_cache_key_container_is_gone_from_the_http_layer(): void
    {
        $matches = collect(File::allFiles(app_path('Http')))
            ->filter(fn ($file): bool => str_contains($file->getContents(), 'CACHE_CONTAINER_FOR_LANGUAGE_WISE_CACHE_KEYS'))
            ->map(fn ($file): string => $file->getRelativePathname())
            ->values()
            ->all();

        $this->assertSame([], $matches);
    }

    private function homeProductWithoutFlashDeal(): int
    {
        $flashDealProductIds = DB::table('flash_deal_products')->pluck('product_id')->map(fn ($id): int => (int) $id)->all();

        foreach ($this->homeProducts() as $product) {
            if (! in_array((int) $product['id'], $flashDealProductIds, true)) {
                return (int) $product['id'];
            }
        }

        $this->markTestSkipped('No home category product is free of flash deals in the test database.');
    }

    private function insertRunningFlashDeal(int $productId): int
    {
        $dealId = DB::table('flash_deals')->insertGetId([
            'title' => 'Catalogue cache test deal',
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
            'status' => 1,
            'featured' => 0,
            'deal_type' => DealType::FLASH,
            'slug' => 'catalogue-cache-test-deal-'.uniqid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('flash_deal_products')->insert([
            'flash_deal_id' => $dealId,
            'product_id' => $productId,
            'discount' => 10,
            'discount_type' => 'percent',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $dealId;
    }

    private function homeProducts(): array
    {
        return collect($this->getJson(self::HOME_CATEGORIES_URI)->assertOk()->json('content.data'))
            ->flatMap(fn (array $category): array => $category['products'])
            ->all();
    }

    private function homeProduct(int $productId): array
    {
        $product = collect($this->homeProducts())->firstWhere('id', $productId);

        $this->assertNotNull($product, "Product {$productId} is missing from home categories.");

        return $product;
    }

    private function ownerFlags(): array
    {
        return collect($this->homeProducts())
            ->mapWithKeys(fn (array $product): array => [(int) $product['id'] => (int) $product['wish_list_count'] + (int) $product['is_in_compare_list']])
            ->all();
    }

    private function customer(): User
    {
        return User::create([
            'name' => 'Catalogue Cache Customer',
            'email' => 'catalogue-cache-'.uniqid().'@example.test',
            'phone' => '1'.random_int(100000000, 999999999),
            'password' => bcrypt('password'),
        ]);
    }

    private function assertHomeSectionIdsAreWarm(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        app(CategoryService::class)->getCachedHomeCategorySectionIds(productLimit: self::HOME_SECTION_PRODUCT_LIMIT);

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $queryCount, 'Home category section ids should still be served from the cache.');
    }

    private function groupVersion(string $group): string
    {
        return (string) Cache::get(AppCache::PREFIX.'ver:'.$group, '');
    }

    private function baseline(string $name, Closure $capture): array
    {
        return $this->normalize($this->phaseSevenBaseline(name: $name, capture: $capture));
    }

    private function normalize(mixed $value): mixed
    {
        if (is_string($value)) {
            return preg_replace('#^https?://[^/]+#', '', $value);
        }

        if (! is_array($value)) {
            return $value;
        }

        $value = array_diff_key($value, array_flip(self::VOLATILE_KEYS));

        if (array_key_exists('unit_price', $value) && array_key_exists('slug', $value)) {
            $value = array_diff_key($value, array_flip(self::ADDITIVE_PRODUCT_KEYS));
        }

        return array_map(fn (mixed $item): mixed => $this->normalize($item), $value);
    }
}
