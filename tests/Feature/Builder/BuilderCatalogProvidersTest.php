<?php

namespace Tests\Feature\Builder;

use App\Builder\CategoryProvider;
use App\Builder\CurrencyProvider;
use App\Builder\ItemProvider;
use App\Builder\LocationProvider;
use App\Builder\PaymentMethodProvider;
use App\Enums\BusinessModule;
use App\Models\User;
use App\Services\New\CategoryService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Builder\app\Services\StorefrontContext;
use Modules\Builder\app\ValueObjects\StorefrontScope;
use Tests\TestCase;

class BuilderCatalogProvidersTest extends TestCase
{
    use DatabaseTransactions;

    public function test_saved_address_lifecycle_stays_scoped_to_the_shopper(): void
    {
        $customer = $this->customer();
        app(StorefrontContext::class)->setShopper(userId: $customer->id, guestId: null);
        $provider = app(LocationProvider::class);

        $created = $provider->addAddress(payload: [
            'contact_person_name' => 'Builder Shopper',
            'contact_person_number' => '01700000001',
            'address' => 'Road 1',
            'latitude' => 23.7,
            'longitude' => 90.4,
        ]);

        $row = DB::table('shipping_addresses')->where('id', $created['id'])->first();
        $this->assertSame((string) $customer->id, (string) $row->customer_id);
        $this->assertSame(0, (int) $row->is_guest);
        $this->assertSame(1, (int) $row->is_saved);
        $this->assertSame('Other', $row->address_type);
        $this->assertNull($row->is_billing);
        $this->assertSame([$created['id']], array_column($provider->savedAddresses(), 'id'));

        $provider->updateAddress(addressId: $created['id'], payload: ['address' => 'Road 2']);
        $updated = DB::table('shipping_addresses')->where('id', $created['id'])->first();
        $this->assertSame('Road 2', $updated->address);
        $this->assertSame('Builder Shopper', $updated->contact_person_name);
        $this->assertSame('01700000001', $updated->phone);

        Session::forget('builder.selected_location');
        $this->assertSame($created['id'], $provider->current()['id']);

        $provider->deleteAddress(addressId: $created['id']);
        $this->assertFalse(DB::table('shipping_addresses')->where('id', $created['id'])->exists());
        $this->assertNull(Session::get('builder.selected_location'));

        $this->expectException(ValidationException::class);
        $provider->updateAddress(addressId: $created['id'], payload: ['address' => 'Road 3']);
    }

    public function test_category_lookups_read_retail_categories_only(): void
    {
        $retailId = $this->category(name: 'Builder retail category', slug: 'builder-retail-'.random_int(1000, 999999), businessModule: BusinessModule::RETAIL);
        $wholesaleSlug = 'builder-wholesale-'.random_int(1000, 999999);
        $wholesaleId = $this->category(name: 'Builder wholesale category', slug: $wholesaleSlug, businessModule: BusinessModule::WHOLESALE);
        $provider = app(CategoryProvider::class);
        $retailSlug = DB::table('categories')->where('id', $retailId)->value('slug');

        $this->assertSame($retailId, $provider->findIdBySlug(scope: null, slug: $retailSlug));
        $this->assertNull($provider->findIdBySlug(scope: null, slug: $wholesaleSlug));
        $this->assertSame([$retailId], array_keys($provider->translatedNamesByIds(ids: [$retailId, $wholesaleId])));
        $this->assertSame([$retailId], array_column($provider->search(scope: null, query: 'Builder retail category'), 'id'));
        $this->assertSame([], $provider->search(scope: null, query: 'Builder wholesale category'));
        $this->assertNotContains($retailId, array_column($provider->forScope(scope: null), 'id'));

        $listing = app(ItemProvider::class)->listing(scope: null, filters: ['search' => 'Builder retail category'], limit: 5);
        $this->assertIsArray($listing['categories']);
    }

    public function test_category_images_follow_the_icon_storage_disk(): void
    {
        config(['filesystems.storage_default' => 's3']);
        Storage::fake('s3');
        $icon = 'builder-s3-icon-'.random_int(1000, 999999).'.webp';
        Storage::disk('s3')->put('category/'.$icon, 'icon');
        $name = 'Builder s3 category '.random_int(1000, 999999);
        $categoryId = $this->category(name: $name, slug: 'builder-s3-'.random_int(1000, 999999), businessModule: BusinessModule::RETAIL, icon: $icon, iconStorageType: 's3');
        $categoryService = app(CategoryService::class);

        $searched = collect(app(CategoryProvider::class)->search(scope: null, query: $name))->firstWhere('id', $categoryId);

        $this->assertSame(Storage::disk('s3')->url('category/'.$icon), $searched['image']);
        $this->assertSame('s3', $categoryService->getPriorityOrderedListByIds(ids: [$categoryId])->first()->icon_storage_type);
        $this->assertSame('s3', $categoryService->getTopLevelListWithChildren()->firstWhere('id', $categoryId)->icon_storage_type);
    }

    public function test_item_lists_stay_inside_the_in_house_storefront(): void
    {
        $scope = new StorefrontScope;
        $categoryId = $this->category(name: 'Builder item category', slug: 'builder-item-'.random_int(1000, 999999), businessModule: BusinessModule::RETAIL);
        $cheapId = $this->storefrontProduct(sellerId: null, categoryId: $categoryId, unitPrice: 10, discount: 0);
        $dearId = $this->storefrontProduct(sellerId: null, categoryId: $categoryId, unitPrice: 90, discount: 5);
        $foreignId = $this->storefrontProduct(sellerId: random_int(900000, 999999), categoryId: $categoryId, unitPrice: 50, discount: 5);
        $customer = $this->customer();
        app(StorefrontContext::class)->setShopper(userId: $customer->id, guestId: null);
        DB::table('wishlists')->insert([
            ['customer_id' => $customer->id, 'product_id' => $cheapId, 'created_at' => now()->subDay(), 'updated_at' => now()],
            ['customer_id' => $customer->id, 'product_id' => $dearId, 'created_at' => now(), 'updated_at' => now()],
            ['customer_id' => $customer->id, 'product_id' => $foreignId, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('reviews')->insert([
            ['customer_id' => $customer->id, 'product_id' => $cheapId, 'rating' => 4, 'comment' => 'Good', 'status' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['customer_id' => $customer->id, 'product_id' => $cheapId, 'rating' => 2, 'comment' => 'Hidden', 'status' => 0, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $provider = app(ItemProvider::class);

        $listing = $provider->listing(scope: $scope, filters: ['categoryIds' => [$categoryId], 'sort' => 'low_to_high'], limit: 10);
        $this->assertSame(2, $listing['total_size']);
        $this->assertSame([$cheapId, $dearId], array_column($listing['products'], 'id'));
        $this->assertSame([$categoryId], array_column($listing['categories'], 'id'));
        $this->assertSame([$dearId], array_column($provider->listing(scope: $scope, filters: ['discounted' => true, 'categoryIds' => [$categoryId]])['products'], 'id'));
        $this->assertSame([$dearId], array_column($provider->listing(scope: $scope, filters: ['categoryIds' => [$categoryId], 'excludeItemId' => $cheapId])['products'], 'id'));

        $wishlist = $provider->wishlist(scope: $scope);
        $this->assertSame([$dearId, $cheapId], array_column($wishlist['products'], 'id'));
        $this->assertSame(2, $provider->wishlistCount(scope: $scope, customerId: $customer->id));

        $this->assertSame($dearId, $provider->findIdBySlug(scope: $scope, slug: DB::table('products')->where('id', $dearId)->value('slug')));
        $this->assertNull($provider->findIdBySlug(scope: $scope, slug: DB::table('products')->where('id', $foreignId)->value('slug')));
        $this->assertSame([$dearId], array_column($provider->similar(scope: $scope, itemId: $cheapId), 'id'));
        $this->assertSame(1, $provider->listReviews(scope: $scope, itemId: $cheapId)['total']);
        $this->assertSame(0, $provider->listReviews(scope: $scope, itemId: $foreignId)['total']);

        $this->assertNotNull($provider->view(scope: $scope, itemId: $cheapId));
        $this->assertSame(1, (int) DB::table('product_views')->where('customer_id', $customer->id)->where('product_id', $cheapId)->value('view_count'));
        $this->assertNotContains($cheapId, array_column($provider->recent(scope: $scope), 'id'));

        $counts = array_column(app(CategoryProvider::class)->forScope(scope: $scope), 'itemCount', 'id');
        $this->assertSame(2, $counts[$categoryId] ?? null);
    }

    public function test_currency_and_payment_method_lists_read_active_rows(): void
    {
        $currencyProvider = app(CurrencyProvider::class);
        $activeCode = DB::table('currencies')->where('status', 1)->value('code');

        $currencyProvider->setCurrentCurrency(code: 'NOPE');
        $this->assertNull(session('currency_code'));

        $currencyProvider->setCurrentCurrency(code: $activeCode);
        $this->assertSame($activeCode, session('currency_code'));

        $labels = array_column(app(PaymentMethodProvider::class)->digitalPaymentMethods(), 'label');
        $sortedLabels = $labels;
        usort($sortedLabels, 'strcasecmp');
        $this->assertSame($sortedLabels, $labels);
    }

    private function customer(): User
    {
        return User::query()->create([
            'f_name' => 'Builder',
            'l_name' => 'Customer',
            'phone' => '0170000'.random_int(1000, 9999),
            'email' => 'builder-catalog-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'is_active' => 1,
        ]);
    }

    private function storefrontProduct(?int $sellerId, int $categoryId, float $unitPrice, float $discount): int
    {
        return DB::table('products')->insertGetId([
            'name' => 'Builder storefront product',
            'slug' => 'builder-storefront-'.random_int(1000, 99999999),
            'added_by' => $sellerId === null ? 'admin' : 'seller',
            'user_id' => $sellerId ?? 1,
            'product_type' => 'physical',
            'category_id' => $categoryId,
            'unit_price' => $unitPrice,
            'discount' => $discount,
            'discount_type' => 'flat',
            'business_module' => BusinessModule::RETAIL,
            'status' => 1,
            'request_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function category(string $name, string $slug, string $businessModule, string $icon = 'def.png', ?string $iconStorageType = null): int
    {
        return (int) DB::table('categories')->insertGetId([
            'name' => $name,
            'slug' => $slug,
            'icon' => $icon,
            'icon_storage_type' => $iconStorageType,
            'parent_id' => 0,
            'position' => 0,
            'business_module' => $businessModule,
            'priority' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
