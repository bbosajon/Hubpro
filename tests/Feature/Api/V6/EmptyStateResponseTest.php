<?php

namespace Tests\Feature\Api\V6;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\User;
use App\Services\New\Clearance\StockClearanceSetupService;
use App\Utils\RequestMemo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\ApiTestData;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class EmptyStateResponseTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_no_running_clearance_sale_answers_200_with_null_data(): void
    {
        DB::table('stock_clearance_setups')
            ->where('setup_by', StockClearanceSetupService::SETUP_BY_ADMIN)
            ->update(['is_active' => 0]);

        $this->getJson('api/v6/clearance-sale')
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->assertJsonPath('content.data', null);
    }

    public function test_a_seller_without_a_clearance_setup_gets_200_with_null_data(): void
    {
        $seller = $this->requireFixture(ApiTestData::sellerWithApiToken(), 'seller with an API token');

        DB::table('stock_clearance_setups')
            ->where(['setup_by' => StockClearanceSetupService::SETUP_BY_VENDOR, 'user_id' => $seller->id])
            ->delete();

        $this->getJson('api/v6/seller/clearance-sale', $this->sellerHeaders($seller))
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->assertJsonPath('content.data', null);
    }

    public function test_an_unreviewed_order_product_answers_200_with_null_data(): void
    {
        $customer = $this->requireFixture(ApiTestData::customerWithDeliveredOrder(), 'customer with a delivered order');
        $orderDetail = $this->requireFixture(ApiTestData::deliveredOrderDetailOf($customer), 'delivered order item');

        DB::table('reviews')
            ->where(['customer_id' => $customer->id, 'product_id' => $orderDetail->product_id, 'order_id' => $orderDetail->order_id])
            ->delete();

        $this->getJson(
            'api/v6/customer/orders/'.$orderDetail->order_id.'/products/'.$orderDetail->product_id.'/review',
            $this->actingAsCustomer($customer),
        )
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->assertJsonPath('content.data', null);
    }

    public function test_a_wholesale_order_item_without_a_refund_answers_200_with_null_data(): void
    {
        $customer = $this->customer();
        $orderLine = $this->wholesaleOrderLine(customer: $customer);

        $this->getJson('api/v6/wholesale/customer/refunds/'.$orderLine->id, $this->actingAsCustomer($customer))
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->assertJsonPath('content.data', null);
    }

    public function test_an_unknown_wholesale_order_item_still_answers_404(): void
    {
        $customer = $this->customer();

        $this->getJson('api/v6/wholesale/customer/refunds/'.((int) OrderDetail::query()->max('id') + 1), $this->actingAsCustomer($customer))
            ->assertNotFound()
            ->assertJsonPath('identical_code', 'refund_order_item_not_found_404');
    }

    private function customer(): User
    {
        return $this->requireFixture(
            User::query()->where('id', '>', 0)->where('is_active', 1)->first(),
            'active customer',
        );
    }

    private function wholesaleOrderLine(User $customer): Model
    {
        $product = $this->requireFixture(
            Product::query()->where('business_module', BusinessModule::WHOLESALE)->orderBy('id')->first(),
            'wholesale product',
        );
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + 1,
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'business_module' => BusinessModule::WHOLESALE,
            'order_status' => 'delivered',
            'payment_status' => 'paid',
        ])->save();

        return OrderDetail::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => (int) $product->user_id,
            'product_details' => json_encode($product->toArray()),
            'qty' => 1,
            'price' => 10,
            'discount' => 0,
            'discount_type' => 'discount_on_product',
            'tax' => 0,
            'delivery_status' => 'delivered',
            'payment_status' => 'paid',
            'variant' => '',
            'variation' => [],
        ]);
    }
}
