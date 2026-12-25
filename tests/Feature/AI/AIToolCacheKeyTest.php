<?php

namespace Tests\Feature\AI;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Seller;
use App\Models\Shop;
use App\Models\Translation;
use App\Models\User;
use App\Services\Cache\AppCache;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Tools\Request as ToolRequest;
use Modules\AI\app\Models\AISetting;
use Modules\AI\app\Services\New\AISettingService;
use Modules\AI\app\Services\ShoppingAssistant\AssistantUsageGuardService;
use Modules\AI\app\Tools\GetSimilarProductsTool;
use Modules\AI\app\Tools\ListBrandsTool;
use Tests\TestCase;

class AIToolCacheKeyTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    protected function tearDown(): void
    {
        contentLanguageOverride(code: null, replace: true);
        App::setLocale('en');

        parent::tearDown();
    }

    public function test_list_brands_tool_cache_varies_by_locale_and_returns_the_translated_name(): void
    {
        $brand = $this->createRetailBrandWithOneActiveProduct(name: 'AlphaBrandEN', slug: 'alpha-brand-cache-key-test');

        Translation::create([
            'translationable_type' => Brand::class,
            'translationable_id' => $brand->id,
            'locale' => 'es',
            'key' => 'name',
            'value' => 'AlphaBrandES',
        ]);

        $tool = $this->app->make(ListBrandsTool::class);
        $request = new ToolRequest(['query' => 'AlphaBrand', 'limit' => 10]);

        $english = json_decode($tool->handle($request), associative: true);
        $this->assertSame('AlphaBrandEN', $english['brands'][0]['name']);

        contentLanguageOverride(code: 'es', replace: true);
        App::setLocale('es');

        $spanish = json_decode($tool->handle($request), associative: true);
        $this->assertSame('AlphaBrandES', $spanish['brands'][0]['name']);

        $cached = Cache::getStore()->all();
        $keys = array_keys($cached);

        $this->assertNotEmpty($this->aiKeysFor(keys: $keys, entry: 'brands.assistant-list', locale: 'en'));
        $this->assertNotEmpty($this->aiKeysFor(keys: $keys, entry: 'brands.assistant-list', locale: 'es'));
    }

    public function test_get_similar_products_tool_cache_key_includes_the_locale(): void
    {
        $tool = $this->app->make(GetSimilarProductsTool::class);
        $request = new ToolRequest(['product_id' => 999999999, 'limit' => 5]);

        App::setLocale('en');
        $tool->handle($request);

        App::setLocale('es');
        $tool->handle($request);

        $keys = array_keys(Cache::getStore()->all());

        $this->assertNotEmpty($this->aiKeysFor(keys: $keys, entry: 'products.assistant-similar', locale: 'en'));
        $this->assertNotEmpty($this->aiKeysFor(keys: $keys, entry: 'products.assistant-similar', locale: 'es'));
    }

    public function test_list_brands_tool_is_served_warm_until_the_ai_group_rotates(): void
    {
        $this->createRetailBrandWithOneActiveProduct(name: 'WarmBrandEN', slug: 'warm-brand-cache-key-test');

        $tool = $this->app->make(ListBrandsTool::class);
        $request = new ToolRequest(['query' => 'WarmBrand', 'limit' => 10]);

        $tool->handle($request);

        $this->assertSame(0, $this->brandQueryCount(run: fn () => $tool->handle($request)));

        AppCache::forgetGroup(CacheGroup::AI);

        $this->assertGreaterThan(0, $this->brandQueryCount(run: fn () => $tool->handle($request)));
    }

    public function test_list_brands_tool_shows_a_renamed_brand_without_waiting_for_the_ai_group(): void
    {
        $brand = $this->createRetailBrandWithOneActiveProduct(name: 'RenameBrandEN', slug: 'rename-brand-cache-key-test');

        $tool = $this->app->make(ListBrandsTool::class);
        $request = new ToolRequest(['query' => 'RenameBrand', 'limit' => 10]);

        $this->assertSame('RenameBrandEN', json_decode($tool->handle($request), associative: true)['brands'][0]['name']);

        $brand->update(['name' => 'RenameBrandRenamed']);

        $this->assertSame('RenameBrandRenamed', json_decode($tool->handle($request), associative: true)['brands'][0]['name']);
    }

    public function test_active_provider_cache_never_contains_the_api_key(): void
    {
        AISetting::query()->update(['status' => 0]);

        $secretApiKey = 'sk-secret-'.uniqid();

        $provider = AISetting::create([
            'ai_name' => 'OpenAI',
            'api_key' => $secretApiKey,
            'organization_id' => 'org-secret-'.uniqid(),
            'status' => 1,
        ]);

        $summary = app(AISettingService::class)->getCachedActiveProviderSummary();

        $this->assertSame($provider->id, $summary['id']);
        $this->assertArrayNotHasKey('api_key', $summary);
        $this->assertArrayNotHasKey('organization_id', $summary);

        $helperSummary = getActiveAIProviderConfig();
        $this->assertSame($provider->id, $helperSummary['id']);
        $this->assertArrayNotHasKey('api_key', $helperSummary);

        $cachedDump = json_encode(Cache::getStore()->all());

        $this->assertStringNotContainsString($secretApiKey, $cachedDump);

        $fullProvider = app(AISettingService::class)->getActiveProvider();
        $this->assertSame($secretApiKey, $fullProvider->api_key);
    }

    public function test_demo_usage_counter_expires_after_its_decay(): void
    {
        putenv('APP_MODE=demo');
        $_ENV['APP_MODE'] = $_SERVER['APP_MODE'] = 'demo';
        config(['app.mode' => 'demo']);

        $guard = app(AssistantUsageGuardService::class);

        for ($turn = 1; $turn <= 10; $turn++) {
            $this->assertNull($guard->check(), "Turn {$turn} should be allowed");
        }

        $blocked = $guard->check();
        $this->assertIsArray($blocked);
        $this->assertSame('blocked', $blocked['intent']);

        $this->travel(2)->days();

        $this->assertNull($guard->check(), 'Counter should reset once its decay window has passed');

        $this->travelBack();
        putenv('APP_MODE');
        unset($_ENV['APP_MODE'], $_SERVER['APP_MODE']);
    }

    private function aiKeysFor(array $keys, string $entry, string $locale): array
    {
        return array_filter($keys, fn (string $key): bool => str_contains($key, AppCache::PREFIX.CacheGroup::AI.'.')
            && str_contains($key, ':'.$entry.':')
            && str_contains($key, 'locale='.$locale)
            && str_contains($key, 'module='.BusinessModule::RETAIL));
    }

    private function brandQueryCount(callable $run): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $run();

        $count = count(array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'from `brands`')));
        DB::disableQueryLog();

        return $count;
    }

    private function createRetailBrandWithOneActiveProduct(string $name, string $slug): Brand
    {
        $brand = Brand::create([
            'name' => $name,
            'slug' => $slug,
            'status' => 1,
            'business_module' => BusinessModule::RETAIL,
        ]);

        $user = User::create([
            'name' => 'Cache Key Seller',
            'email' => 'cache-key-seller-'.uniqid().'@example.test',
            'phone' => '1000000'.random_int(1000, 9999),
            'password' => bcrypt('password'),
            'user_type' => 'seller',
        ]);

        $seller = Seller::create([
            'id' => $user->id,
            'email' => $user->email,
            'f_name' => 'Cache',
            'l_name' => 'Seller',
            'phone' => $user->phone,
            'password' => bcrypt('password'),
            'status' => 'approved',
        ]);

        Shop::create([
            'seller_id' => $seller->id,
            'name' => 'Cache Key Shop',
            'address' => 'Cache Key Address',
            'contact' => $user->phone,
            'banner' => 'banner.png',
            'image' => 'shop.png',
        ]);

        $category = Category::create([
            'name' => 'Cache Key Category',
            'slug' => 'cache-key-category-'.uniqid(),
            'parent_id' => 0,
            'position' => 0,
            'status' => 1,
            'business_module' => BusinessModule::RETAIL,
        ]);

        Product::create([
            'name' => 'Cache Key Product',
            'slug' => 'cache-key-product-'.uniqid(),
            'added_by' => 'seller',
            'user_id' => $seller->id,
            'category_id' => $category->id,
            'category_ids' => json_encode([['id' => (string) $category->id, 'position' => 1]]),
            'brand_id' => $brand->id,
            'unit_price' => 20.0,
            'discount' => 0,
            'discount_type' => 'flat',
            'current_stock' => 10,
            'minimum_order_qty' => 1,
            'status' => 1,
            'request_status' => 1,
            'business_module' => BusinessModule::RETAIL,
            'product_type' => 'physical',
            'colors' => json_encode([]),
            'choice_options' => json_encode([]),
            'variation' => json_encode([]),
        ]);

        return $brand;
    }
}
