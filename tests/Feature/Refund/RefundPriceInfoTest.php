<?php

namespace Tests\Feature\Refund;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\User;
use App\Services\New\OrderService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RefundPriceInfoTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const LINE_PRICE = 40;

    private const LINE_QUANTITY = 2;

    private const LINE_DISCOUNT = 10;

    private const THEMES = ['default', 'theme_aster'];

    private const TOTAL_PRICE_PATTERN = '#Total price\s*:?\s*</span>\s*<span[^>]*>\s*([^<]+?)\s*</span>#';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_refund_price_info_total_matches_the_server_breakdown_on_every_theme(): void
    {
        $this->bootActiveTheme();
        DB::table('business_settings')->updateOrInsert(['type' => 'refund_day_limit'], ['value' => 15]);
        Cache::flush();
        RequestMemo::flush();

        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $order = $this->createDeliveredOrder(customer: $customer);
        $line = $order->details()->firstOrFail();

        $response = $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('account-order-details', ['id' => $order->id]))
            ->assertOk();

        $summary = $response->viewData('refundSummaries')[$line->id];
        $this->assertEquals(self::LINE_PRICE * self::LINE_QUANTITY, $summary['product_total_price']);
        $this->assertEquals((self::LINE_PRICE * self::LINE_QUANTITY) - self::LINE_DISCOUNT, $summary['total_refundable_amount']);

        foreach (self::THEMES as $theme) {
            $themeViewNames = $this->useTheme(theme: $theme);
            session(['local' => 'en']);
            RequestMemo::flush();

            $html = view($themeViewNames['account_order_details'], $response->original->getData())->render();

            $this->assertSame(1, preg_match(self::TOTAL_PRICE_PATTERN, $html, $match), $theme.' renders no refund price info');
            $this->assertSame(webCurrencyConverter(amount: $summary['product_total_price']), html_entity_decode($match[1]), $theme.' shows a total price that disagrees with the refund breakdown');
        }
    }

    private function createDeliveredOrder(User $customer): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'seller_id' => self::IN_HOUSE_SELLER_ID,
            'seller_is' => 'admin',
            'order_type' => 'default_type',
            'order_group_id' => 'refund-price-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => (self::LINE_PRICE * self::LINE_QUANTITY) - self::LINE_DISCOUNT,
            'admin_commission' => 0,
            'shipping_cost' => 0,
            'is_shipping_free' => 0,
            'shipping_responsibility' => 'inhouse_shipping',
            'discount_amount' => 0,
            'discount_type' => null,
            'coupon_code' => null,
            'extra_discount' => 0,
            'refer_and_earn_discount' => 0,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'edited_status' => 0,
            'delivery_man_id' => null,
            'deliveryman_charge' => 0,
            'delivery_type' => null,
            'is_pause' => 0,
            'created_at' => now(),
        ])->save();

        $product = $this->createProduct();

        $detail = new OrderDetail;
        $detail->forceFill([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => $order->seller_id,
            'product_details' => json_encode(['id' => $product->id, 'name' => 'Refund price fixture', 'product_type' => 'physical']),
            'qty' => self::LINE_QUANTITY,
            'price' => self::LINE_PRICE,
            'discount' => self::LINE_DISCOUNT,
            'tax' => 0,
            'tax_model' => 'exclude',
            'variant' => null,
            'variation' => [],
            'delivery_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'discount_type' => 'discount_on_product',
            'is_stock_decreased' => 1,
            'refund_request' => 0,
            'refund_started_at' => now(),
        ])->save();

        return $order;
    }

    private function createProduct(): Product
    {
        $template = $this->requireFixture(Product::query()->withoutGlobalScopes()->orderBy('id')->first(), 'product');
        $product = $template->replicate();
        $product->forceFill([
            'business_module' => BusinessModule::RETAIL,
            'slug' => 'refund-price-'.Str::lower(Str::random(12)),
            'code' => 'RFPRC'.random_int(10000, 99999),
        ])->save();

        return $product;
    }

    private function bootActiveTheme(): void
    {
        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include base_path('resources/themes/'.config('app.theme').'/file_names.php'));
        }

        $this->app['view']->addLocation(base_path('resources/themes/'.config('app.theme')));

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    /**
     * @return array<string, string>
     */
    private function useTheme(string $theme): array
    {
        $themePath = base_path('resources/themes/'.$theme);

        config(['app.theme' => $theme]);
        $this->app['view']->addLocation($themePath);

        return include $themePath.'/file_names.php';
    }
}
