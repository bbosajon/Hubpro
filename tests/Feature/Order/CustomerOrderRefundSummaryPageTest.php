<?php

namespace Tests\Feature\Order;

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

class CustomerOrderRefundSummaryPageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const REFUND_DAY_LIMIT = 15;

    private const DELIVERED_LINE_PRICE = 40;

    private const DELIVERED_LINE_QUANTITY = 2;

    private const PENDING_LINE_PRICE = 10;

    private const THEMES = ['default', 'theme_aster'];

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

    public function test_order_details_and_track_order_pages_render_refund_summaries_on_every_theme(): void
    {
        $this->bootActiveTheme();
        $this->setRefundDayLimit();

        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $order = $this->createDeliveredOrder(customer: $customer);
        $deliveredLine = $order->details()->where('delivery_status', OrderService::STATUS_DELIVERED)->firstOrFail();
        $expectedRefundableAmount = self::DELIVERED_LINE_PRICE * self::DELIVERED_LINE_QUANTITY;
        $refundAmountInput = 'name="amount" value="'.$expectedRefundableAmount.'"';

        $detailsResponse = $this->actingAs($customer, 'customer')
            ->get(route('account-order-details', ['id' => $order->id]))
            ->assertOk()
            ->assertSee($refundAmountInput, false);

        $refundSummaries = $detailsResponse->viewData('refundSummaries');
        $this->assertEqualsCanonicalizing($order->details()->pluck('id')->all(), array_keys($refundSummaries));
        $this->assertEquals($expectedRefundableAmount, $refundSummaries[$deliveredLine->id]['total_refundable_amount']);

        $trackResponse = $this->actingAs($customer, 'customer')
            ->get(route('track-order.order-wise-result-view', ['order_id' => $order->id]))
            ->assertOk();

        $this->assertEquals($expectedRefundableAmount, $trackResponse->viewData('refundSummaries')[$deliveredLine->id]['total_refundable_amount']);

        foreach (self::THEMES as $theme) {
            $themeViewNames = $this->useTheme(theme: $theme);

            $this->assertStringContainsString(
                $refundAmountInput,
                view($themeViewNames['account_order_details'], $detailsResponse->original->getData())->render(),
            );
            $this->assertNotSame('', view($themeViewNames['track_order_wise_result'], $trackResponse->original->getData())->render());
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
            'order_group_id' => 'refund-summary-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => (self::DELIVERED_LINE_PRICE * self::DELIVERED_LINE_QUANTITY) + self::PENDING_LINE_PRICE,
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

        $this->createLine(order: $order, price: self::DELIVERED_LINE_PRICE, quantity: self::DELIVERED_LINE_QUANTITY, deliveryStatus: OrderService::STATUS_DELIVERED);
        $this->createLine(order: $order, price: self::PENDING_LINE_PRICE, quantity: 1, deliveryStatus: OrderService::STATUS_PENDING);

        return $order;
    }

    private function createLine(Order $order, int $price, int $quantity, string $deliveryStatus): void
    {
        $product = $this->createProduct();
        $isDelivered = $deliveryStatus === OrderService::STATUS_DELIVERED;

        $detail = new OrderDetail;
        $detail->forceFill([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => $order->seller_id,
            'product_details' => json_encode(['id' => $product->id, 'name' => 'Refund summary fixture', 'product_type' => 'physical']),
            'qty' => $quantity,
            'price' => $price,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'variant' => null,
            'variation' => [],
            'delivery_status' => $deliveryStatus,
            'payment_status' => $isDelivered ? OrderService::PAYMENT_STATUS_PAID : OrderService::PAYMENT_STATUS_UNPAID,
            'discount_type' => 'discount_on_product',
            'is_stock_decreased' => 1,
            'refund_request' => 0,
            'refund_started_at' => $isDelivered ? now() : null,
        ])->save();
    }

    private function createProduct(): Product
    {
        $template = $this->requireFixture(Product::query()->withoutGlobalScopes()->orderBy('id')->first(), 'product');
        $product = $template->replicate();
        $product->forceFill([
            'business_module' => BusinessModule::RETAIL,
            'slug' => 'refund-summary-'.Str::lower(Str::random(12)),
            'code' => 'RFSUM'.random_int(10000, 99999),
        ])->save();

        return $product;
    }

    private function setRefundDayLimit(): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => 'refund_day_limit'], ['value' => self::REFUND_DAY_LIMIT]);
        Cache::flush();
        RequestMemo::flush();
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
