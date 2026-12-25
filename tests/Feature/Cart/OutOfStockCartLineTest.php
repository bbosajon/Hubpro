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

class OutOfStockCartLineTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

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

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function proceeding_after_a_line_ran_out_of_stock_unselects_it_and_says_why(): void
    {
        $this->bootTheme(theme: 'default');
        $customer = $this->customer();
        $row = $this->addRow(customer: $customer);
        $this->actingAs($customer, 'customer')->withSession(['local' => 'en'])->get(route('shop-cart'))->assertOk();
        $this->assertSame(1, (int) $row->fresh()->is_checked);

        Product::query()->whereKey($row->product_id)->update(['current_stock' => 0]);
        RequestMemo::flush();

        $response = $this->withSession(['local' => 'en'])->postJson(route('order-note'), ['order_note' => ''])->assertOk();

        $this->assertSame(0, $response->json('status'));
        $this->assertSame(['Some items ran out of stock and were unselected. Check your cart and proceed again.'], $response->json('message'));
        $this->assertSame(0, (int) $row->fresh()->is_checked);

        $htmlView = (string) $response->json('htmlView');
        $this->assertMatchesRegularExpression($this->disabledUncheckedInputPattern(cartId: $row->id), $htmlView);
        $this->assertStringContainsString('Not selected for checkout', $htmlView);
        $this->assertStringContainsString('sc-item--out-of-stock', $htmlView);
        $this->assertStringContainsString('sc-checkout-note', $htmlView);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function proceeding_with_every_line_in_stock_is_not_held_back(): void
    {
        $this->bootTheme(theme: 'default');
        $customer = $this->customer();
        $row = $this->addRow(customer: $customer);

        $response = $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->postJson(route('order-note'), ['order_note' => ''])
            ->assertOk();

        $this->assertNull($response->json('htmlView'));
        $this->assertNotContains('Some items ran out of stock and were unselected. Check your cart and proceed again.', (array) $response->json('message'));
        $this->assertSame(1, (int) $row->fresh()->is_checked);
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function an_out_of_stock_line_is_shown_unselected_and_cannot_be_ticked(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $customer = $this->customer();
        $row = $this->addRow(customer: $customer);
        Product::query()->whereKey($row->product_id)->update(['current_stock' => 0]);

        $html = $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('shop-cart'))
            ->assertOk()
            ->getContent();

        $this->assertSame(0, (int) $row->fresh()->is_checked);
        $this->assertMatchesRegularExpression($this->disabledUncheckedInputPattern(cartId: $row->id), $html);

        if ($theme === 'default') {
            $this->assertStringContainsString('Not selected for checkout', $html);
            $this->assertStringContainsString('sc-item--out-of-stock', $html);
        }
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function the_checkout_note_stays_on_the_cart_after_the_selection_is_changed(): void
    {
        $this->bootTheme(theme: 'default');
        $customer = $this->customer();
        $row = $this->addRow(customer: $customer);

        $htmlView = (string) $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->postJson(route('cart.select-cart-items'), ['ids' => [$row->id]])
            ->assertOk()
            ->json('htmlView');

        $this->assertStringContainsString('sc-checkout-note', $htmlView);
    }

    private function disabledUncheckedInputPattern(int $cartId): string
    {
        return '/<input(?=[^>]*value="'.$cartId.'")(?=[^>]*\sdisabled)(?![^>]*\schecked)[^>]*>/';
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
            'f_name' => 'Stock',
            'l_name' => 'Out',
            'phone' => '0181000'.random_int(1000, 9999),
            'email' => 'stock-out-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'is_active' => 1,
        ]);

        DB::table('carts')->where('customer_id', $customer->id)->delete();

        return $customer;
    }

    private function addRow(User $customer): Cart
    {
        $product = $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::RETAIL)
                ->where(['product_type' => CartService::PRODUCT_TYPE_PHYSICAL, 'added_by' => 'admin', 'status' => 1])
                ->where(fn ($query) => $query->whereNull('colors')->orWhere('colors', '[]'))
                ->where(fn ($query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
                ->where('unit_price', '>', 0)
                ->first(),
            'active in-house retail physical product without variations',
        );
        $product->update(['current_stock' => 10, 'minimum_order_qty' => 1]);

        return Cart::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customer->id,
            'is_guest' => CartService::CUSTOMER,
            'cart_group_id' => $customer->id.'-'.Str::random(5).'-inhouse',
            'product_id' => $product->id,
            'product_type' => CartService::PRODUCT_TYPE_PHYSICAL,
            'variant' => '',
            'variations' => json_encode([]),
            'choices' => json_encode([]),
            'quantity' => 3,
            'price' => (float) $product->unit_price,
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
