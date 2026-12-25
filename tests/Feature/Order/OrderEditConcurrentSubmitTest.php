<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Events\OrderEditEvent;
use App\Models\Admin;
use App\Models\BusinessSetting;
use App\Models\Order;
use App\Models\Product;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\OrderEditService;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Order\Concerns\SimulatesConcurrentCommit;
use Tests\TestCase;

class OrderEditConcurrentSubmitTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use SimulatesConcurrentCommit;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ORDER_QUANTITY = 2;

    private const EDITED_QUANTITY = 3;

    private const STARTING_STOCK = 10;

    private ?Seller $seller = null;

    private int $productId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        Event::fake([OrderEditEvent::class]);
        BusinessSetting::query()->updateOrInsert(['type' => 'vendor_can_edit_order'], ['value' => 1]);
        Cache::flush();
        RequestMemo::flush();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_admin_panel_edit_writes_one_history_row(): void
    {
        $order = $this->createEditableOrder();

        $this->generateFromAdminPanel(order: $order)->assertJsonPath('status', OrderEditService::STATUS_SUCCESS);

        $this->assertSame(1, $this->editHistoryCount(order: $order));
        $this->assertSame(self::STARTING_STOCK, $this->currentStock());
    }

    public function test_the_admin_panel_refuses_an_edit_read_before_another_edit_committed(): void
    {
        $order = $this->createEditableOrder();
        $this->commitConcurrentlyAfterFirstRead(tables: ['orders'], rowId: $order->id, concurrentCommit: fn () => $this->recordEditElsewhere(order: $order));

        $this->generateFromAdminPanel(order: $order)->assertJsonPath('status', OrderEditService::STATUS_ERROR);

        $this->assertTrue($this->isConcurrentCommitApplied);
        $this->assertSame(1, $this->editHistoryCount(order: $order));
        $this->assertSame(self::STARTING_STOCK, $this->currentStock());
        $this->assertSame(self::ORDER_QUANTITY, (int) DB::table('order_details')->where('order_id', $order->id)->value('qty'));
    }

    public function test_the_vendor_api_edit_moves_stock_once(): void
    {
        $order = $this->createEditableOrder();

        $this->submitFromVendorApi(order: $order)->assertJsonPath('identical_code', config('response.order_edit_updated.identical_code'));

        $this->assertSame(1, $this->editHistoryCount(order: $order));
        $this->assertSame(self::STARTING_STOCK + self::ORDER_QUANTITY - self::EDITED_QUANTITY, $this->currentStock());
    }

    public function test_an_edit_stores_each_line_tax_so_the_lines_add_up_to_the_order_tax(): void
    {
        $vendorOrder = $this->createEditableOrder();
        $this->submitFromVendorApi(order: $vendorOrder)->assertJsonPath('identical_code', config('response.order_edit_updated.identical_code'));
        $adminOrder = $this->createEditableOrder();
        $this->generateFromAdminPanel(order: $adminOrder)->assertJsonPath('status', OrderEditService::STATUS_SUCCESS);

        foreach ([$vendorOrder, $adminOrder] as $order) {
            $orderTax = (float) DB::table('orders')->where('id', $order->id)->value('total_tax_amount');
            $this->assertGreaterThan(0, $orderTax);
            $this->assertEqualsWithDelta($orderTax, (float) DB::table('order_details')->where('order_id', $order->id)->sum('tax'), 0.01);
        }
    }

    public function test_the_vendor_api_refuses_an_edit_read_before_another_edit_committed(): void
    {
        $order = $this->createEditableOrder();
        $headers = $this->sellerHeaders($this->approvedSeller());
        $this->commitConcurrentlyAfterFirstRead(tables: ['orders'], rowId: $order->id, concurrentCommit: fn () => $this->recordEditElsewhere(order: $order));

        $this->putJson('api/v6/seller/orders/'.$order->id.'/edit', $this->editPayload(), $headers)
            ->assertJsonPath('identical_code', config('response.order_edit_not_allowed.identical_code'));

        $this->assertTrue($this->isConcurrentCommitApplied);
        $this->assertSame(1, $this->editHistoryCount(order: $order));
        $this->assertSame(self::STARTING_STOCK, $this->currentStock());
        $this->assertSame(self::ORDER_QUANTITY, (int) DB::table('order_details')->where('order_id', $order->id)->value('qty'));
    }

    public function test_the_vendor_api_refuses_an_edit_read_before_a_return_was_paid_out(): void
    {
        $order = $this->createEditableOrder();
        $headers = $this->sellerHeaders($this->approvedSeller());
        $this->commitConcurrentlyAfterFirstRead(tables: ['orders'], rowId: $order->id, concurrentCommit: fn () => $this->payOutReturnElsewhere(order: $order));

        $this->putJson('api/v6/seller/orders/'.$order->id.'/edit', $this->editPayload(), $headers)
            ->assertJsonPath('identical_code', config('response.order_edit_not_allowed.identical_code'));

        $this->assertTrue($this->isConcurrentCommitApplied);
        $this->assertSame(0, $this->editHistoryCount(order: $order));
        $this->assertSame(self::STARTING_STOCK, $this->currentStock());
    }

    public function test_the_admin_panel_refuses_an_edit_read_before_a_return_was_paid_out(): void
    {
        $order = $this->createEditableOrder();
        $this->commitConcurrentlyAfterFirstRead(tables: ['orders'], rowId: $order->id, concurrentCommit: fn () => $this->payOutReturnElsewhere(order: $order));

        $this->generateFromAdminPanel(order: $order)->assertJsonPath('status', OrderEditService::STATUS_ERROR);

        $this->assertTrue($this->isConcurrentCommitApplied);
        $this->assertSame(0, $this->editHistoryCount(order: $order));
        $this->assertSame(self::STARTING_STOCK, $this->currentStock());
    }

    private function payOutReturnElsewhere(Order $order): void
    {
        DB::table('orders')->where('id', $order->id)->update(['order_amount' => 90, 'edit_return_amount' => 0]);
    }

    private function generateFromAdminPanel(Order $order): TestResponse
    {
        return $this->actingAs($this->admin(), 'admin')
            ->withSession(['local' => 'en'])
            ->postJson(route('admin.retail.orders.edit-order-generate'), ['order_id' => $order->id]);
    }

    private function submitFromVendorApi(Order $order): TestResponse
    {
        return $this->putJson('api/v6/seller/orders/'.$order->id.'/edit', $this->editPayload(), $this->sellerHeaders($this->approvedSeller()));
    }

    private function editPayload(): array
    {
        return ['products' => [['id' => $this->productId, 'quantity' => self::EDITED_QUANTITY]]];
    }

    private function recordEditElsewhere(Order $order): void
    {
        DB::table('order_edit_histories')->insert([
            'u_id' => (string) Str::uuid(),
            'order_id' => $order->id,
            'edit_by' => 'admin',
            'edited_user_id' => $this->admin()->id,
            'edited_user_name' => 'Concurrent editor',
            'order_amount' => 100,
            'order_due_amount' => 0,
            'order_return_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function editHistoryCount(Order $order): int
    {
        return DB::table('order_edit_histories')->where('order_id', $order->id)->count();
    }

    private function currentStock(): int
    {
        return (int) DB::table('products')->where('id', $this->productId)->value('current_stock');
    }

    private function createEditableOrder(): Order
    {
        $seller = $this->approvedSeller();
        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $product = $this->requireFixture(
            Product::query()->where('business_module', BusinessModule::RETAIL)->where('product_type', 'physical')->where('user_id', $seller->id)->where('added_by', 'seller')->orderBy('id')->first(),
            'retail physical product of the seller',
        );
        $this->productId = $product->id;
        DB::table('products')->where('id', $product->id)->update(['current_stock' => self::STARTING_STOCK, 'minimum_order_qty' => 1, 'status' => 1]);

        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
            'order_type' => 'default_type',
            'order_group_id' => 'edit-race-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_PENDING,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => 100,
            'shipping_cost' => 0,
            'discount_amount' => 0,
            'coupon_code' => null,
            'extra_discount' => 0,
            'edited_status' => 0,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'created_at' => now(),
        ])->save();

        DB::table('order_details')->insert([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => $seller->id,
            'product_details' => json_encode($product->fresh()->toArray()),
            'qty' => self::ORDER_QUANTITY,
            'price' => 50,
            'tax' => 0,
            'discount' => 0,
            'tax_model' => 'exclude',
            'delivery_status' => 'pending',
            'payment_status' => 'unpaid',
            'variant' => '',
            'is_stock_decreased' => 1,
            'refund_request' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $order;
    }

    private function approvedSeller(): Seller
    {
        $this->seller ??= $this->requireFixture(
            Seller::query()
                ->where('status', 'approved')
                ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
                ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
                ->whereHas('product', fn ($products) => $products->where('business_module', BusinessModule::RETAIL)->where('product_type', 'physical'))
                ->orderBy('id')
                ->first(),
            'approved seller with a retail physical product',
        );

        return $this->seller;
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}
