<?php

namespace Tests\Feature\Refund;

use App\Enums\BusinessModule;
use App\Events\RefundEvent;
use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderDetailsRewardsService;
use App\Services\New\OrderService;
use App\Services\New\RefundRequestService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Wholesale\app\Services\RefundRequestService as WholesaleRefundRequestService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Order\Concerns\SimulatesConcurrentCommit;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class VendorRefundStatusLockTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;
    use SimulatesConcurrentCommit;

    private const IN_HOUSE_SELLER_ID = 1;

    private ?Seller $seller = null;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        Event::fake([RefundEvent::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_vendor_panel_approves_a_pending_refund(): void
    {
        $refundId = $this->createRefund();

        $this->approveFromVendorPanel(refundId: $refundId)->assertJsonMissingPath('error');

        $refund = DB::table('refund_requests')->find($refundId);
        $this->assertSame(RefundRequestService::STATUS_APPROVED, $refund->status);
        $this->assertSame(1, (int) $refund->approved_count);
        $this->assertSame(1, $this->sellerStatusLogCount(refundId: $refundId));
    }

    public function test_the_vendor_panel_cannot_overwrite_a_refund_the_admin_refunded_meanwhile(): void
    {
        $refundId = $this->createRefund();
        $this->commitConcurrentlyAfterFirstRead(tables: ['refund_requests'], rowId: $refundId, concurrentCommit: fn () => $this->refundByAdmin(refundId: $refundId));

        $this->approveFromVendorPanel(refundId: $refundId)->assertJsonPath('error', fn (?string $error): bool => $error !== null);

        $this->assertTrue($this->isConcurrentCommitApplied);
        $this->assertRefundStaysRefunded(refundId: $refundId);
    }

    public function test_the_vendor_panel_cannot_pass_the_approve_limit_with_two_clicks(): void
    {
        $refundId = $this->createRefund(status: RefundRequestService::STATUS_APPROVED, approvedCount: RefundRequestService::STATUS_CHANGE_LIMIT - 1, changeBy: RefundRequestService::CHANGED_BY_SELLER);
        $this->commitConcurrentlyAfterFirstRead(
            tables: ['refund_requests'],
            rowId: $refundId,
            concurrentCommit: fn () => DB::table('refund_requests')->where('id', $refundId)->update(['approved_count' => RefundRequestService::STATUS_CHANGE_LIMIT]),
        );

        $this->approveFromVendorPanel(refundId: $refundId)->assertJsonPath('error', fn (?string $error): bool => $error !== null);

        $this->assertTrue($this->isConcurrentCommitApplied);
        $this->assertSame(RefundRequestService::STATUS_CHANGE_LIMIT, (int) DB::table('refund_requests')->where('id', $refundId)->value('approved_count'));
        $this->assertSame(0, $this->sellerStatusLogCount(refundId: $refundId));
    }

    public function test_the_vendor_api_cannot_overwrite_a_refund_the_admin_refunded_meanwhile(): void
    {
        $refundId = $this->createRefund();
        $headers = $this->sellerHeaders($this->approvedSeller());
        $this->commitConcurrentlyAfterFirstRead(tables: ['refund_requests'], rowId: $refundId, concurrentCommit: fn () => $this->refundByAdmin(refundId: $refundId));

        $this->putJson('api/v6/seller/refunds/'.$refundId.'/status', ['refund_status' => RefundRequestService::STATUS_APPROVED, 'note' => 'Approved'], $headers)
            ->assertJsonPath('identical_code', config('response.seller_refund_status_changed_by_admin.identical_code'));

        $this->assertTrue($this->isConcurrentCommitApplied);
        $this->assertRefundStaysRefunded(refundId: $refundId);
    }

    private function approveFromVendorPanel(int $refundId): TestResponse
    {
        return $this->actingAs($this->approvedSeller(), 'seller')
            ->withSession(['local' => 'en'])
            ->postJson(route('vendor.retail.refund.update-status'), [
                'id' => $refundId,
                'refund_status' => RefundRequestService::STATUS_APPROVED,
                'approved_note' => 'Approved',
            ]);
    }

    private function refundByAdmin(int $refundId): void
    {
        DB::table('refund_requests')->where('id', $refundId)->update([
            'status' => RefundRequestService::STATUS_REFUNDED,
            'change_by' => RefundRequestService::CHANGED_BY_ADMIN,
        ]);
    }

    private function assertRefundStaysRefunded(int $refundId): void
    {
        $refund = DB::table('refund_requests')->find($refundId);

        $this->assertSame(RefundRequestService::STATUS_REFUNDED, $refund->status);
        $this->assertSame(RefundRequestService::CHANGED_BY_ADMIN, $refund->change_by);
        $this->assertSame(0, $this->sellerStatusLogCount(refundId: $refundId));
    }

    private function sellerStatusLogCount(int $refundId): int
    {
        return DB::table('refund_statuses')->where(['refund_request_id' => $refundId, 'change_by' => RefundRequestService::CHANGED_BY_SELLER])->count();
    }

    public function test_the_admin_cannot_refund_an_order_that_was_already_returned(): void
    {
        $refundId = $this->createRefund(status: RefundRequestService::STATUS_APPROVED, approvedCount: 1);
        $refund = DB::table('refund_requests')->find($refundId);
        DB::table('orders')->where('id', $refund->order_id)->update(['order_status' => OrderService::STATUS_RETURNED]);
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.retail.refund-section.refund.refund-status-update'), ['id' => $refundId, 'refund_status' => RefundRequestService::STATUS_REFUNDED, 'payment_method' => 'wallet', 'payment_info' => 'Wallet refund', 'approved_note' => 'Checked'])
            ->assertJsonPath('error', translate('This order was returned or closed, so it cannot be refunded'));

        $this->assertSame(RefundRequestService::STATUS_APPROVED, DB::table('refund_requests')->where('id', $refundId)->value('status'));
    }

    public function test_a_line_of_a_returned_order_cannot_be_requested_for_refund(): void
    {
        $refund = DB::table('refund_requests')->find($this->createRefund());
        DB::table('order_details')->where('id', $refund->order_details_id)->update(['refund_request' => 0]);
        DB::table('orders')->where('id', $refund->order_id)->update(['order_status' => OrderService::STATUS_RETURNED]);
        $orderDetail = OrderDetail::query()->findOrFail($refund->order_details_id);

        $this->assertSame(OrderDetailService::REASON_REFUND_NOT_DELIVERED, app(OrderDetailService::class)->getRefundRequestBlocker(orderDetail: $orderDetail, refundDayLimit: 30, orderStatus: OrderService::STATUS_RETURNED));
    }

    public function test_the_vendor_panel_cannot_approve_a_refund_of_a_returned_order(): void
    {
        $refundId = $this->createRefund();
        $this->returnOrderOfRefund(refundId: $refundId);

        $this->approveFromVendorPanel(refundId: $refundId)
            ->assertJsonPath('error', translate('This order was returned or closed, so it cannot be refunded'));

        $this->assertRefundStaysPending(refundId: $refundId);
    }

    public function test_the_vendor_api_cannot_approve_a_refund_of_a_returned_order(): void
    {
        $refundId = $this->createRefund();
        $this->returnOrderOfRefund(refundId: $refundId);

        $this->putJson('api/v6/seller/refunds/'.$refundId.'/status', ['refund_status' => RefundRequestService::STATUS_APPROVED, 'note' => 'Approved'], $this->sellerHeaders($this->approvedSeller()))
            ->assertJsonPath('identical_code', config('response.seller_refund_status_order_closed.identical_code'));

        $this->assertRefundStaysPending(refundId: $refundId);
    }

    public function test_the_vendor_can_still_reject_a_refund_of_a_returned_order(): void
    {
        $refundId = $this->createRefund();
        $this->returnOrderOfRefund(refundId: $refundId);

        $this->putJson('api/v6/seller/refunds/'.$refundId.'/status', ['refund_status' => RefundRequestService::STATUS_REJECTED, 'note' => 'Returned'], $this->sellerHeaders($this->approvedSeller()))
            ->assertJsonPath('identical_code', config('response.seller_refund_status_updated.identical_code'));

        $this->assertSame(RefundRequestService::STATUS_REJECTED, DB::table('refund_requests')->where('id', $refundId)->value('status'));
    }

    public function test_wholesale_refunds_of_a_returned_order_cannot_be_approved_anywhere(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $refundId = $this->createRefund(businessModule: BusinessModule::WHOLESALE);
        $this->returnOrderOfRefund(refundId: $refundId);
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');

        $this->actingAs($this->approvedSeller(), 'seller')->withSession(['local' => 'en'])
            ->post(route('vendor.wholesale.refund.status-update'), ['id' => $refundId, 'refund_status' => RefundRequestService::STATUS_APPROVED, 'approved_note' => 'Approved'])
            ->assertRedirect();
        $this->assertClosedOrderToast();
        $this->assertRefundStaysPending(refundId: $refundId);

        $this->putJson('api/v6/wholesale/seller/refunds/'.$refundId.'/status', ['refund_status' => RefundRequestService::STATUS_APPROVED, 'approved_note' => 'Approved'], $this->sellerHeaders($this->approvedSeller()))
            ->assertJsonPath('identical_code', config('response.seller_refund_status_order_closed.identical_code'));
        $this->assertRefundStaysPending(refundId: $refundId);

        $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])
            ->post(route('admin.wholesale.refund-section.refund.status-update'), ['id' => $refundId, 'refund_status' => RefundRequestService::STATUS_APPROVED, 'approved_note' => 'Approved'])
            ->assertRedirect();
        $this->assertClosedOrderToast();
        $this->assertRefundStaysPending(refundId: $refundId);
    }

    public function test_a_line_of_a_returned_wholesale_order_is_not_refundable(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $wholesaleRefundRequestService = app(WholesaleRefundRequestService::class);
        $refundStartedAt = now()->subHour();

        $this->assertFalse($wholesaleRefundRequestService->isRefundableNow(refundStartedAt: $refundStartedAt, refundRequestFlag: 0, orderStatus: OrderService::STATUS_RETURNED));
        $this->assertFalse($wholesaleRefundRequestService->isRefundableNow(refundStartedAt: $refundStartedAt, refundRequestFlag: 0, orderStatus: OrderService::STATUS_CANCELED));
    }

    public function test_a_returned_order_is_refused_as_closed_before_the_loyalty_point_check_everywhere(): void
    {
        $refundId = $this->createRefund(status: RefundRequestService::STATUS_APPROVED, approvedCount: 1);
        $this->returnOrderOfRefund(refundId: $refundId);
        $this->requireLoyaltyPointsTakenBackByRefund(refundId: $refundId);
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.retail.refund-section.refund.refund-status-update'), ['id' => $refundId, 'refund_status' => RefundRequestService::STATUS_REFUNDED, 'payment_method' => 'wallet', 'payment_info' => 'Wallet refund', 'approved_note' => 'Checked'])
            ->assertJsonPath('error', translate('This order was returned or closed, so it cannot be refunded'));

        $pendingRefundId = $this->createRefund();
        $this->returnOrderOfRefund(refundId: $pendingRefundId);
        $this->requireLoyaltyPointsTakenBackByRefund(refundId: $pendingRefundId);

        $this->approveFromVendorPanel(refundId: $pendingRefundId)
            ->assertJsonPath('error', translate('This order was returned or closed, so it cannot be refunded'));

        $this->putJson('api/v6/seller/refunds/'.$pendingRefundId.'/status', ['refund_status' => RefundRequestService::STATUS_APPROVED, 'note' => 'Approved'], $this->sellerHeaders($this->approvedSeller()))
            ->assertJsonPath('identical_code', config('response.seller_refund_status_order_closed.identical_code'));

        $this->assertRefundStaysPending(refundId: $pendingRefundId);
    }

    public function test_a_returned_wholesale_order_is_refused_as_closed_before_the_loyalty_point_check_everywhere(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        $refundId = $this->createRefund(businessModule: BusinessModule::WHOLESALE);
        $this->returnOrderOfRefund(refundId: $refundId);
        $this->requireLoyaltyPointsTakenBackByRefund(refundId: $refundId);
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');

        $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])
            ->post(route('admin.wholesale.refund-section.refund.status-update'), ['id' => $refundId, 'refund_status' => RefundRequestService::STATUS_APPROVED, 'approved_note' => 'Approved'])
            ->assertRedirect();
        $this->assertStringNotContainsString(translate('The customer does not have enough loyalty points to take this refund'), (string) json_encode(session()->all()));
        $this->assertClosedOrderToast();

        $this->actingAs($this->approvedSeller(), 'seller')->withSession(['local' => 'en'])
            ->post(route('vendor.wholesale.refund.status-update'), ['id' => $refundId, 'refund_status' => RefundRequestService::STATUS_APPROVED, 'approved_note' => 'Approved'])
            ->assertRedirect();
        $this->assertStringNotContainsString(translate('The customer does not have enough loyalty points to take this refund'), (string) json_encode(session()->all()));
        $this->assertClosedOrderToast();

        $this->putJson('api/v6/wholesale/seller/refunds/'.$refundId.'/status', ['refund_status' => RefundRequestService::STATUS_APPROVED, 'approved_note' => 'Approved'], $this->sellerHeaders($this->approvedSeller()))
            ->assertJsonPath('identical_code', config('response.seller_refund_status_order_closed.identical_code'));
        $this->assertRefundStaysPending(refundId: $refundId);
    }

    private function requireLoyaltyPointsTakenBackByRefund(int $refundId): void
    {
        $refund = DB::table('refund_requests')->find($refundId);
        DB::table('order_details_rewards')->insert([
            'order_id' => $refund->order_id,
            'order_details_id' => $refund->order_details_id,
            'reward_type' => OrderDetailsRewardsService::REWARD_TYPE_LOYALTY_POINT,
            'reward_amount' => 50,
            'reward_delivered' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        RequestMemo::forget(key: 'web-config:value:loyalty_point_status');
        RequestMemo::remember(key: 'web-config:value:loyalty_point_status', resolver: fn () => 1);
    }

    private function assertClosedOrderToast(): void
    {
        $this->assertStringContainsString(translate('This order was returned or closed, so it cannot be refunded'), (string) json_encode(session()->all()));
        session()->flush();
    }

    private function returnOrderOfRefund(int $refundId): void
    {
        DB::table('orders')->where('id', DB::table('refund_requests')->where('id', $refundId)->value('order_id'))->update(['order_status' => OrderService::STATUS_RETURNED]);
    }

    private function assertRefundStaysPending(int $refundId): void
    {
        $this->assertSame(RefundRequestService::STATUS_PENDING, DB::table('refund_requests')->where('id', $refundId)->value('status'));
        $this->assertSame(0, $this->sellerStatusLogCount(refundId: $refundId));
    }

    private function createRefund(string $status = RefundRequestService::STATUS_PENDING, int $approvedCount = 0, string $changeBy = RefundRequestService::CHANGED_BY_CUSTOMER, string $businessModule = BusinessModule::RETAIL): int
    {
        $seller = $this->approvedSeller();
        $customer = $this->createCustomer();
        $product = $this->requireFixture(Product::query()->where('business_module', $businessModule)->where('product_type', 'physical')->orderBy('id')->first(), $businessModule.' physical product');
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');

        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => $businessModule,
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
            'order_type' => 'default_type',
            'order_group_id' => 'refund-lock-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => 100,
            'admin_commission' => 5,
            'created_at' => now(),
        ])->save();

        $orderDetailId = DB::table('order_details')->insertGetId([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => $seller->id,
            'product_details' => json_encode(['id' => $product->id]),
            'qty' => 1,
            'price' => 100,
            'tax' => 0,
            'discount' => 0,
            'tax_model' => 'exclude',
            'delivery_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => 'paid',
            'variant' => '',
            'is_stock_decreased' => 1,
            'refund_request' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('refund_requests')->insertGetId([
            'order_details_id' => $orderDetailId,
            'customer_id' => $customer->id,
            'status' => $status,
            'approved_count' => $approvedCount,
            'denied_count' => 0,
            'amount' => 100,
            'product_id' => $product->id,
            'order_id' => $order->id,
            'refund_reason' => 'Damaged',
            'change_by' => $changeBy,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createCustomer(): User
    {
        return User::query()->forceCreate([
            'name' => 'Refund Lock',
            'f_name' => 'Refund',
            'l_name' => 'Lock',
            'email' => Str::random(12).'@example.test',
            'phone' => '+1'.random_int(2000000000, 9999999999),
            'password' => bcrypt(Str::random(16)),
            'loyalty_point' => 0,
            'is_active' => 1,
        ]);
    }

    private function approvedSeller(): Seller
    {
        $this->seller ??= $this->requireFixture(
            Seller::query()
                ->where('status', 'approved')
                ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
                ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
                ->orderBy('id')
                ->first(),
            'approved seller with a vendor shop',
        );

        return $this->seller;
    }
}
