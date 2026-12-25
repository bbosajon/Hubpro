<?php

namespace Tests\Feature\Api\V6;

use App\Enums\BusinessModule;
use App\Models\Seller;
use App\Models\Shop;
use App\Services\BusinessModule\BusinessModuleManager;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\ApiTestData;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorCatalogueLookupTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const CATEGORY_KEYS = ['id', 'name', 'icon', 'icon_full_url', 'product_count'];

    private const AUCTION_CATEGORY_KEYS = ['id', 'name', 'icon', 'icon_full_url', 'product_count', 'auctions'];

    private const BRAND_KEYS = ['id', 'name', 'image', 'image_full_url'];

    private const WHOLESALE_BRAND_KEYS = ['id', 'name', 'image', 'image_full_url', 'product_count'];

    private const ATTRIBUTE_KEYS = ['id', 'name'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        DB::table('business_settings')->updateOrInsert(['type' => 'auction_feature_status'], ['value' => json_encode(1)]);
        Cache::flush();
        RequestMemo::flush();
        forgetWebConfig();
    }

    public static function lookups(): array
    {
        return [
            'retail attributes' => ['seller/attributes', 'attributes', null, self::ATTRIBUTE_KEYS],
            'auction brands' => ['auction/seller/brands', 'auction/brands', 'Auction', self::BRAND_KEYS],
            'auction categories' => ['auction/seller/categories', 'auction/categories', 'Auction', self::AUCTION_CATEGORY_KEYS],
            'wholesale attributes' => ['wholesale/seller/attributes', 'wholesale/attributes', 'Wholesale', self::ATTRIBUTE_KEYS],
            'wholesale brands' => ['wholesale/seller/brands', 'wholesale/brands', 'Wholesale', self::WHOLESALE_BRAND_KEYS],
            'wholesale categories' => ['wholesale/seller/categories', 'wholesale/categories', 'Wholesale', self::CATEGORY_KEYS],
            'wholesale sub categories' => ['wholesale/seller/categories/sub-categories/{parent}', 'wholesale/categories/sub-categories/{parent}', 'Wholesale', self::CATEGORY_KEYS],
            'wholesale sub sub categories' => ['wholesale/seller/categories/sub-sub-categories/{parent}', 'wholesale/categories/sub-sub-categories/{parent}', 'Wholesale', self::CATEGORY_KEYS],
        ];
    }

    #[DataProvider('lookups')]
    public function test_a_vendor_lookup_needs_a_seller_token(string $vendorUri, string $customerUri, ?string $addon, array $keys): void
    {
        $this->skipUnlessAddonPublished(addon: $addon);

        $this->getJson($this->url(uri: $vendorUri, parentId: 1))->assertUnauthorized();
    }

    #[DataProvider('lookups')]
    public function test_a_vendor_lookup_answers_with_the_customer_resource_keys(string $vendorUri, string $customerUri, ?string $addon, array $keys): void
    {
        $this->skipUnlessAddonPublished(addon: $addon);
        $parentId = $this->parentIdFor(uri: $vendorUri);
        $seller = $this->requireFixture(ApiTestData::sellerWithApiToken(), 'approved seller with an API token');

        $vendorRows = $this->getJson($this->url(uri: $vendorUri, parentId: $parentId), $this->vendorHeaders(seller: $seller))
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->json('content.data');
        $customerRows = $this->getJson($this->url(uri: $customerUri, parentId: $parentId).'?limit=all', ['lang' => 'en'])
            ->assertOk()
            ->json('content.data');

        $this->assertIsArray($vendorRows);
        $this->requireFixture($vendorRows === [] ? null : $vendorRows, 'catalogue rows for '.$vendorUri);
        $this->assertSame($keys, array_keys($vendorRows[0]));

        if ($customerRows !== []) {
            $this->assertSame(array_keys($customerRows[0]), array_keys($vendorRows[0]));
        }
    }

    public static function moduleLookups(): array
    {
        return array_filter(self::lookups(), fn (array $lookup): bool => $lookup[2] !== null);
    }

    #[DataProvider('moduleLookups')]
    public function test_a_module_lookup_is_forbidden_while_the_module_is_off_for_vendors(string $vendorUri, string $customerUri, ?string $addon, array $keys): void
    {
        $this->skipUnlessAddonPublished(addon: $addon);
        $seller = $this->sellerWithoutAuctions();

        $addon === 'Wholesale' ? $this->switchOffWholesale() : $this->switchOffAuction();

        $this->getJson($this->url(uri: $vendorUri, parentId: 1), $this->vendorHeaders(seller: $seller))
            ->assertForbidden()
            ->assertJsonPath('identical_code', $addon === 'Wholesale' ? 'wholesale_feature_disabled_403' : 'auction_feature_disabled_403');
    }

    private function switchOffWholesale(): void
    {
        $this->app->instance(BusinessModuleManager::class, new class extends BusinessModuleManager
        {
            public function isInstalled(string $key): bool
            {
                return $key !== BusinessModule::WHOLESALE && parent::isInstalled($key);
            }
        });
    }

    private function switchOffAuction(): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => 'auction_feature_status'], ['value' => json_encode(0)]);
        Cache::flush();
        RequestMemo::flush();
        forgetWebConfig();
    }

    private function sellerWithoutAuctions(): Seller
    {
        $unique = Str::lower(Str::random(10));
        $seller = Seller::query()->create([
            'f_name' => 'Catalogue',
            'l_name' => 'Lookup',
            'phone' => '+1'.random_int(1000000000, 1999999999),
            'email' => 'catalogue-lookup-'.$unique.'@example.test',
            'password' => bcrypt('password'),
            'status' => 'approved',
        ]);
        Shop::query()->create([
            'seller_id' => $seller->id,
            'author_type' => 'vendor',
            'name' => 'Catalogue Lookup Shop '.$unique,
            'slug' => 'catalogue-lookup-shop-'.$unique,
            'address' => 'Test address',
            'contact' => '+1'.random_int(1000000000, 1999999999),
            'banner' => 'def.png',
        ]);

        return $seller;
    }

    private function parentIdFor(string $uri): ?int
    {
        $childPosition = match (true) {
            str_contains($uri, 'sub-sub-categories') => 2,
            str_contains($uri, 'sub-categories') => 1,
            default => null,
        };

        if ($childPosition === null) {
            return null;
        }

        return (int) $this->requireFixture(
            DB::table('categories')
                ->where('business_module', BusinessModule::WHOLESALE)
                ->where('position', $childPosition)
                ->orderBy('id')
                ->value('parent_id'),
            'wholesale category with children at position '.$childPosition,
        );
    }

    private function url(string $uri, ?int $parentId): string
    {
        return 'api/v6/'.str_replace('{parent}', (string) ($parentId ?? 1), $uri);
    }

    private function vendorHeaders(Seller $seller): array
    {
        return [...$this->sellerHeaders(seller: $seller), 'lang' => 'en'];
    }

    private function skipUnlessAddonPublished(?string $addon): void
    {
        if ($addon !== null && ! addon_published_status(moduleName: $addon)) {
            $this->markTestSkipped($addon.' addon is not published.');
        }
    }
}
