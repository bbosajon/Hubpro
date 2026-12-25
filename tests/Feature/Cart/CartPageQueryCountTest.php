<?php

namespace Tests\Feature\Cart;

use App\Enums\BusinessModule;
use App\Models\Cart;
use App\Models\Product;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\CartService;
use App\Services\New\ShippingTypeService;
use App\Utils\Helpers;
use App\View\Composers\WebConfigComposer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class CartPageQueryCountTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const MAXIMUM_QUERIES = 500;

    private const MAXIMUM_PRODUCT_LOADS = 50;

    private const VENDOR_COUNT = 2;

    private const IN_HOUSE_ITEM_COUNT = 2;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public static function themes(): array
    {
        return [
            'default theme' => ['default'],
            'aster theme' => ['theme_aster'],
        ];
    }

    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_cart_page_loads_a_three_vendor_cart_without_reloading_it_per_group(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $this->pinSellerwiseShipping();
        $customer = $this->customerWithThreeVendorCart();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('shop-cart'));
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $response->assertOk();
        $productLoads = array_filter($queries, fn (string $query): bool => str_starts_with($query, 'select * from `products`'));

        $this->assertLessThan(self::MAXIMUM_QUERIES, count($queries));
        $this->assertLessThan(self::MAXIMUM_PRODUCT_LOADS, count($productLoads));
    }

    private function bootTheme(string $theme): void
    {
        $themePath = base_path('resources/themes/'.$theme);

        config(['app.theme' => $theme]);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function customerWithThreeVendorCart(): User
    {
        $customer = User::query()->create([
            'f_name' => 'Cart',
            'l_name' => 'Queries',
            'email' => 'cart-queries-'.Str::lower(Str::random(10)).'@example.test',
            'phone' => '+1'.random_int(2000000000, 9999999999),
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ]);

        foreach ($this->simpleProducts(addedBy: 'admin', sellerId: null, count: self::IN_HOUSE_ITEM_COUNT) as $product) {
            $this->addCartRow(customer: $customer, product: $product, sellerId: CartService::IN_HOUSE_CART_SELLER_ID, sellerIs: 'admin', group: 'inhouse');
        }

        foreach ($this->sellersWithSimpleProducts() as $seller) {
            foreach ($this->simpleProducts(addedBy: 'seller', sellerId: (int) $seller->id, count: 1) as $product) {
                $this->addCartRow(customer: $customer, product: $product, sellerId: (int) $seller->id, sellerIs: 'seller', group: 'seller'.$seller->id);
            }
        }

        return $customer;
    }

    private function sellersWithSimpleProducts(): array
    {
        $sellers = Seller::query()
            ->where('status', 'approved')
            ->whereHas('shop')
            ->whereHas('product', fn (Builder $query) => $this->simpleProductScope(query: $query, addedBy: 'seller'))
            ->orderBy('id')
            ->limit(self::VENDOR_COUNT)
            ->get();

        $this->requireFixture($sellers->count() === self::VENDOR_COUNT ? $sellers : null, 'two approved sellers with a retail physical product without variations');

        return $sellers->all();
    }

    private function simpleProducts(string $addedBy, ?int $sellerId, int $count): array
    {
        $products = $this->simpleProductScope(query: Product::query(), addedBy: $addedBy)
            ->when($sellerId !== null, fn (Builder $query) => $query->where('user_id', $sellerId))
            ->orderBy('id')
            ->limit($count)
            ->get();

        $this->requireFixture($products->count() === $count ? $products : null, 'retail physical products without variations');
        Product::query()->whereIn('id', $products->pluck('id'))->update(['status' => 1, 'request_status' => 1, 'current_stock' => 100]);

        return $products->map(fn (Model $product): Model => $product->fresh())->all();
    }

    private function simpleProductScope(Builder $query, string $addedBy): Builder
    {
        return $query
            ->where('business_module', BusinessModule::RETAIL)
            ->where(['product_type' => CartService::PRODUCT_TYPE_PHYSICAL, 'added_by' => $addedBy])
            ->where(fn (Builder $builder) => $builder->whereNull('colors')->orWhere('colors', '[]'))
            ->where(fn (Builder $builder) => $builder->whereNull('choice_options')->orWhere('choice_options', '[]'))
            ->where('unit_price', '>', 0);
    }

    private function addCartRow(User $customer, Model $product, int $sellerId, string $sellerIs, string $group): Cart
    {
        return Cart::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customer->id,
            'is_guest' => CartService::CUSTOMER,
            'cart_group_id' => $customer->id.'-'.$group,
            'product_id' => $product->id,
            'product_type' => CartService::PRODUCT_TYPE_PHYSICAL,
            'variant' => '',
            'variations' => json_encode([]),
            'choices' => json_encode([]),
            'quantity' => max(1, (int) $product->minimum_order_qty),
            'price' => (float) $product->unit_price,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'is_checked' => 1,
            'slug' => $product->slug,
            'name' => $product->name,
            'thumbnail' => $product->thumbnail,
            'seller_id' => $sellerId,
            'seller_is' => $sellerIs,
            'shipping_cost' => 0,
            'shipping_type' => ShippingTypeService::TYPE_ORDER_WISE,
        ]);
    }
}
