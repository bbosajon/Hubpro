<?php

namespace Tests\Feature\Security;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RefundEligibilityTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const REFUND_DAY_LIMIT = 7;

    private const LINE_PRICE = 40;

    private const LINE_QUANTITY = 2;

    private const REFUND_AMOUNT = 80;

    private const MAX_IMAGE_COUNT = 5;

    private const SUPER_ADMIN_ROLE_ID = 1;

    private User $customer;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
        Storage::fake('public');
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->rememberLanguageFiles();

        foreach (['refund_day_limit' => self::REFUND_DAY_LIMIT, 'wallet_status' => 1, 'wallet_add_refund' => 1] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => $value]);
        }

        Cache::flush();
        RequestMemo::flush();

        $this->customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function an_eligible_refund_is_filed_approved_and_paid_to_the_wallet_once(): void
    {
        $line = $this->createLine();
        $balanceBefore = (float) User::query()->whereKey($this->customer->id)->value('wallet_balance');

        $this->postJson('/api/v6/customer/refunds', $this->payload($line), $this->actingAsCustomer($this->customer))
            ->assertSuccessful();

        $refund = RefundRequest::query()->where('order_details_id', $line->id)->firstOrFail();
        $this->assertSame('pending', $refund->status);

        $admin = $this->admin();
        $first = $this->actingAs($admin, 'admin')->postJson(route('admin.retail.refund-section.refund.refund-status-update'), $this->approvalPayload($refund))->assertOk();
        $second = $this->actingAs($admin, 'admin')->postJson(route('admin.retail.refund-section.refund.refund-status-update'), $this->approvalPayload($refund))->assertOk();

        $this->assertArrayHasKey('message', $first->json());
        $this->assertArrayHasKey('error', $second->json());
        $this->assertSame('refunded', RefundRequest::query()->whereKey($refund->id)->value('status'));
        $this->assertSame(1, DB::table('wallet_transactions')->where('user_id', $this->customer->id)->where('transaction_type', 'order_refund')->where('created_at', '>=', now()->subMinute())->count());
        $this->assertEqualsWithDelta($balanceBefore + self::REFUND_AMOUNT, (float) User::query()->whereKey($this->customer->id)->value('wallet_balance'), 0.01);
    }

    #[Test]
    public function a_second_refund_on_the_same_line_is_refused_on_api_and_web(): void
    {
        $line = $this->createLine();
        $this->postJson('/api/v6/customer/refunds', $this->payload($line), $this->actingAsCustomer($this->customer))->assertSuccessful();

        $this->postJson('/api/v6/customer/refunds', $this->payload($line), $this->actingAsCustomer($this->customer))
            ->assertStatus(409)
            ->assertJsonPath('identical_code', 'refund_already_requested_409');
        $this->actingAs($this->customer, 'customer')->post(route('refund-store'), $this->payload($line));

        $this->assertSame(1, RefundRequest::query()->where('order_details_id', $line->id)->count());
    }

    #[Test]
    public function a_refund_on_an_undelivered_line_is_refused_on_api_and_web(): void
    {
        $line = $this->createLine(deliveryStatus: OrderService::STATUS_PENDING);

        $this->postJson('/api/v6/customer/refunds', $this->payload($line), $this->actingAsCustomer($this->customer))
            ->assertStatus(403)
            ->assertJsonPath('identical_code', 'refund_order_not_delivered_403');
        $this->actingAs($this->customer, 'customer')->post(route('refund-store'), $this->payload($line));

        $this->assertSame(0, RefundRequest::query()->where('order_details_id', $line->id)->count());
        $this->assertSame(0, (int) OrderDetail::query()->whereKey($line->id)->value('refund_request'));
    }

    #[Test]
    public function a_refund_outside_the_window_is_refused_on_api_and_web(): void
    {
        $line = $this->createLine(refundStartedAt: now()->subDays(self::REFUND_DAY_LIMIT + 3));

        $this->postJson('/api/v6/customer/refunds', $this->payload($line), $this->actingAsCustomer($this->customer))
            ->assertStatus(403)
            ->assertJsonPath('identical_code', 'refund_window_closed_403');
        $this->actingAs($this->customer, 'customer')->post(route('refund-store'), $this->payload($line));

        $this->assertSame(0, RefundRequest::query()->where('order_details_id', $line->id)->count());
    }

    #[Test]
    public function an_svg_refund_image_is_rejected_with_422_on_api_and_web(): void
    {
        $line = $this->createLine();
        $svg = UploadedFile::fake()->createWithContent('payload.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $this->postJson('/api/v6/customer/refunds', $this->payload($line) + ['images' => [$svg]], $this->actingAsCustomer($this->customer))
            ->assertStatus(422);
        $this->actingAs($this->customer, 'customer')
            ->postJson(route('refund-store'), $this->payload($line) + ['images' => [$svg]])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'images.0');

        $this->assertSame(0, RefundRequest::query()->where('order_details_id', $line->id)->count());
    }

    #[Test]
    public function too_many_refund_images_are_rejected_on_api(): void
    {
        $line = $this->createLine();
        $images = array_map(static fn (int $index): UploadedFile => UploadedFile::fake()->image("proof-{$index}.png"), range(1, self::MAX_IMAGE_COUNT + 1));

        $this->postJson('/api/v6/customer/refunds', $this->payload($line) + ['images' => $images], $this->actingAsCustomer($this->customer))
            ->assertStatus(422);

        $this->assertSame(0, RefundRequest::query()->where('order_details_id', $line->id)->count());
    }

    #[Test]
    public function too_many_refund_images_are_rejected_on_web(): void
    {
        $line = $this->createLine();
        $images = array_map(static fn (int $index): UploadedFile => UploadedFile::fake()->image("proof-{$index}.png"), range(1, self::MAX_IMAGE_COUNT + 1));

        $this->actingAs($this->customer, 'customer')
            ->postJson(route('refund-store'), $this->payload($line) + ['images' => $images])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'images');
    }

    #[Test]
    public function a_png_refund_image_is_accepted_on_web(): void
    {
        $line = $this->createLine();

        $this->actingAs($this->customer, 'customer')
            ->post(route('refund-store'), $this->payload($line) + ['images' => [UploadedFile::fake()->image('proof.png')]])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, RefundRequest::query()->where('order_details_id', $line->id)->count());
    }

    private function payload(OrderDetail $line): array
    {
        return [
            'order_details_id' => $line->id,
            'amount' => self::REFUND_AMOUNT,
            'refund_reason' => 'Item arrived damaged',
        ];
    }

    private function approvalPayload(RefundRequest $refund): array
    {
        return [
            'id' => $refund->id,
            'refund_status' => 'refunded',
            'approved_note' => 'Approved by test',
            'payment_method' => 'customer_wallet',
            'payment_info' => 'Wallet credit',
        ];
    }

    private function admin(): Admin
    {
        $admin = Admin::query()->where('admin_role_id', self::SUPER_ADMIN_ROLE_ID)->orderBy('id')->first();

        return $this->requireFixture($admin, 'super admin');
    }

    private function createLine(string $deliveryStatus = OrderService::STATUS_DELIVERED, mixed $refundStartedAt = null): OrderDetail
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
            'order_group_id' => 'refund-eligibility-'.Str::lower(Str::random(16)),
            'order_status' => $deliveryStatus,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => self::LINE_PRICE * self::LINE_QUANTITY,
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

        $product = $this->requireFixture(Product::query()->withoutGlobalScopes()->orderBy('id')->first(), 'product')->replicate();
        $product->forceFill([
            'business_module' => BusinessModule::RETAIL,
            'slug' => 'refund-eligibility-'.Str::lower(Str::random(12)),
            'code' => 'RFELG'.random_int(10000, 99999),
        ])->save();

        $isDelivered = $deliveryStatus === OrderService::STATUS_DELIVERED;
        $line = new OrderDetail;
        $line->forceFill([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => 1,
            'product_details' => json_encode(['id' => $product->id, 'name' => 'Refund eligibility fixture', 'product_type' => 'physical']),
            'qty' => self::LINE_QUANTITY,
            'price' => self::LINE_PRICE,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'variant' => null,
            'variation' => [],
            'delivery_status' => $deliveryStatus,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'discount_type' => 'discount_on_product',
            'is_stock_decreased' => 1,
            'refund_request' => 0,
            'refund_started_at' => $isDelivered ? ($refundStartedAt ?? now()) : null,
        ])->save();

        return $line;
    }
}
