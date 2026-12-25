<?php

namespace Tests\Feature\Cart;

use App\Enums\BusinessModule;
use App\Models\Cart;
use App\Models\Product;
use App\Models\User;
use App\Services\New\CartService;
use App\Services\New\ShippingTypeService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RemovedOptionCartLineTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const OPTION_REMOVED_MESSAGE = 'This option is no longer available';

    private const PROCEED_MESSAGE = 'Some options in your cart are no longer available and were unselected. Check your cart and proceed again.';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function themes(): array
    {
        return [
            'default theme' => ['default'],
            'aster theme' => ['theme_aster'],
        ];
    }

    public static function productTypes(): array
    {
        return [
            'digital variation' => [CartService::PRODUCT_TYPE_DIGITAL],
            'physical variation' => [CartService::PRODUCT_TYPE_PHYSICAL],
        ];
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function a_line_whose_digital_option_was_removed_is_shown_unselected_and_cannot_be_ticked(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $customer = $this->customer();
        $row = $this->addDigitalRow(customer: $customer);
        $this->removeOption(row: $row);

        $html = $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('shop-cart'))
            ->assertOk()
            ->getContent();

        $this->assertSame(0, (int) $row->fresh()->is_checked);
        $this->assertMatchesRegularExpression($this->disabledUncheckedInputPattern(cartId: $row->id), $html);
        $this->assertStringContainsString(self::OPTION_REMOVED_MESSAGE, $html);
    }

    #[Test]
    #[DataProvider('productTypes')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function proceeding_after_an_option_was_removed_unselects_the_line_and_says_why(string $productType): void
    {
        $this->bootTheme(theme: 'default');
        $customer = $this->customer();
        $row = $productType === CartService::PRODUCT_TYPE_DIGITAL
            ? $this->addDigitalRow(customer: $customer)
            : $this->addPhysicalRow(customer: $customer);
        $this->actingAs($customer, 'customer')->withSession(['local' => 'en'])->get(route('shop-cart'))->assertOk();
        $this->assertSame(1, (int) $row->fresh()->is_checked);

        $this->removeOption(row: $row);

        $response = $this->withSession(['local' => 'en'])->postJson(route('order-note'), ['order_note' => ''])->assertOk();

        $this->assertSame(0, $response->json('status'));
        $this->assertSame([self::PROCEED_MESSAGE], $response->json('message'));
        $this->assertSame(0, (int) $row->fresh()->is_checked);
        $this->assertStringContainsString(self::OPTION_REMOVED_MESSAGE, (string) $response->json('htmlView'));
    }

    #[Test]
    #[DataProvider('productTypes')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function a_line_whose_option_still_exists_stays_selected(string $productType): void
    {
        $this->bootTheme(theme: 'default');
        $customer = $this->customer();
        $row = $productType === CartService::PRODUCT_TYPE_DIGITAL
            ? $this->addDigitalRow(customer: $customer)
            : $this->addPhysicalRow(customer: $customer);

        $html = $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('shop-cart'))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, (int) $row->fresh()->is_checked);
        $this->assertStringNotContainsString(self::OPTION_REMOVED_MESSAGE, $html);
    }

    #[Test]
    #[DataProvider('productTypes')]
    public function a_line_whose_option_was_removed_cannot_be_ordered(string $productType): void
    {
        $customer = $this->customer();
        $row = $productType === CartService::PRODUCT_TYPE_DIGITAL
            ? $this->addDigitalRow(customer: $customer)
            : $this->addPhysicalRow(customer: $customer);
        $cartService = app(CartService::class);

        $this->assertTrue($cartService->hasEnoughStock(cartItems: Cart::query()->with('product')->whereKey($row->id)->get()));

        $this->removeOption(row: $row);

        $this->assertFalse($cartService->hasEnoughStock(cartItems: Cart::query()->with('product')->whereKey($row->id)->get()));
        $this->assertSame(1, $cartService->uncheckRemovedOptionItems(customerId: $customer->id, guestId: null));
        $this->assertSame(0, (int) $row->fresh()->is_checked);
    }

    private function disabledUncheckedInputPattern(int $cartId): string
    {
        return '/<input(?=[^>]*value="'.$cartId.'")(?=[^>]*\sdisabled)(?![^>]*\schecked)[^>]*>/';
    }

    private function removeOption(Cart $row): void
    {
        if ($row->product_type === CartService::PRODUCT_TYPE_DIGITAL) {
            DB::table('digital_product_variations')->where('product_id', $row->product_id)->delete();
        } else {
            DB::table('products_retail')->where('product_id', $row->product_id)->update(['variation' => json_encode([])]);
        }

        RequestMemo::flush();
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

    private function customer(): User
    {
        $customer = User::query()->create([
            'f_name' => 'Option',
            'l_name' => 'Removed',
            'phone' => '0182000'.random_int(1000, 9999),
            'email' => 'option-removed-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'is_active' => 1,
        ]);

        DB::table('carts')->where('customer_id', $customer->id)->delete();

        return $customer;
    }

    private function addDigitalRow(User $customer): Cart
    {
        $product = $this->inHouseProduct(productType: CartService::PRODUCT_TYPE_DIGITAL);
        $variantKey = 'document-pdf';

        DB::table('digital_product_variations')->where('product_id', $product->id)->delete();
        DB::table('digital_product_variations')->insert([
            'product_id' => $product->id,
            'variant_key' => $variantKey,
            'sku' => 'OPTION-REMOVED-PDF',
            'price' => 70,
            'file' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->addRow(customer: $customer, product: $product, variant: $variantKey, price: 70);
    }

    private function addPhysicalRow(User $customer): Cart
    {
        $product = $this->inHouseProduct(productType: CartService::PRODUCT_TYPE_PHYSICAL);
        $variant = 'Red';

        $product->update(['current_stock' => 10, 'minimum_order_qty' => 1]);
        DB::table('products_retail')->where('product_id', $product->id)->update([
            'variation' => json_encode([['type' => $variant, 'price' => 70, 'sku' => 'OPTION-REMOVED-RED', 'qty' => 10]]),
        ]);

        return $this->addRow(customer: $customer, product: $product, variant: $variant, price: 70);
    }

    private function inHouseProduct(string $productType): Product
    {
        return $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::RETAIL)
                ->where(['product_type' => $productType, 'added_by' => 'admin', 'status' => 1])
                ->whereHas('retailDetail')
                ->where('unit_price', '>', 0)
                ->first(),
            'active in-house retail '.$productType.' product',
        );
    }

    private function addRow(User $customer, Product $product, string $variant, float $price): Cart
    {
        $isDigital = $product->product_type === CartService::PRODUCT_TYPE_DIGITAL;

        return Cart::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customer->id,
            'is_guest' => CartService::CUSTOMER,
            'cart_group_id' => $customer->id.'-'.Str::random(5).'-inhouse',
            'product_id' => $product->id,
            'product_type' => $product->product_type,
            'digital_product_type' => $isDigital ? $product->digital_product_type : null,
            'variant' => $variant,
            'variations' => json_encode([]),
            'choices' => json_encode([]),
            'quantity' => 1,
            'price' => $price,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'is_checked' => 1,
            'slug' => $product->slug,
            'name' => $product->name,
            'thumbnail' => $product->thumbnail,
            'seller_id' => CartService::IN_HOUSE_CART_SELLER_ID,
            'seller_is' => 'admin',
            'shipping_cost' => 0,
            'shipping_type' => ShippingTypeService::TYPE_ORDER_WISE,
        ]);
    }
}
