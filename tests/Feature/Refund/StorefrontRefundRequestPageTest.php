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
use App\Utils\RequestMemo;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class StorefrontRefundRequestPageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ASTER_THEME = 'theme_aster';

    private User $customer;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->rememberLanguageFiles();

        DB::table('business_settings')->updateOrInsert(['type' => 'refund_day_limit'], ['value' => 7]);
        Cache::flush();
        RequestMemo::flush();

        $this->customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_aster_refund_request_link_opens_the_order_details_instead_of_a_missing_view(): void
    {
        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include base_path('resources/themes/'.self::ASTER_THEME.'/file_names.php'));
        }

        if (hasThemeView(key: 'refund_request')) {
            $this->markTestSkipped('The active theme names its own refund request page.');
        }

        $line = $this->createDeliveredLine();

        $this->actingAs($this->customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('refund-request', ['id' => $line->id]))
            ->assertRedirect(route('account-order-details', ['id' => $line->order_id]));

        $toasts = collect(session(ToastMagic::SESSION_KEY, []));
        $this->assertContains('info', $toasts->pluck('type')->all());
        $this->assertContains(translate('You can request a refund from the order details page'), $toasts->pluck('message')->all());
    }

    public function test_every_theme_either_names_an_existing_refund_request_page_or_has_none(): void
    {
        foreach (['default', self::ASTER_THEME] as $theme) {
            $viewNames = include base_path('resources/themes/'.$theme.'/file_names.php');
            $viewName = $viewNames['refund_request'] ?? null;

            if ($viewName === null) {
                continue;
            }

            $this->assertFileExists(base_path('resources/themes/'.$theme.'/'.str_replace('.', '/', $viewName).'.blade.php'));
        }

        $defaultViewNames = include base_path('resources/themes/default/file_names.php');
        $this->assertArrayHasKey('refund_request', $defaultViewNames);
    }

    private function createDeliveredLine(): OrderDetail
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $this->customer->id,
            'is_guest' => 0,
            'seller_id' => 1,
            'seller_is' => 'admin',
            'order_type' => 'default_type',
            'order_group_id' => 'refund-page-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => 80,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'edited_status' => 0,
            'is_pause' => 0,
            'created_at' => now(),
        ])->save();

        $product = $this->requireFixture(Product::query()->withoutGlobalScopes()->orderBy('id')->first(), 'product')->replicate();
        $product->forceFill([
            'business_module' => BusinessModule::RETAIL,
            'slug' => 'refund-page-'.Str::lower(Str::random(12)),
            'code' => 'RFPG'.random_int(10000, 99999),
        ])->save();

        $line = new OrderDetail;
        $line->forceFill([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => 1,
            'product_details' => json_encode(['id' => $product->id, 'name' => 'Refund page fixture', 'product_type' => 'physical']),
            'qty' => 2,
            'price' => 40,
            'discount' => 0,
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

        return $line;
    }
}
