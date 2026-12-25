<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\Seller;
use App\Services\New\OrderService;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class BoundedPickerSearchTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const FIXTURE_PRODUCTS = 25;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_flash_deal_search_returns_at_most_the_limit_with_an_empty_keyword(): void
    {
        $this->createProducts(addedBy: ProductService::ADDED_BY_ADMIN, ownerId: $this->admin()->id);

        $response = $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.retail.deal.search-product'), ['searchValue' => '', 'deal_id' => 0]);

        $response->assertOk();
        $this->assertLessThanOrEqual(ProductService::SEARCH_RESULT_LIMIT, $this->renderedItemCount($response->json('result')));
        $this->assertGreaterThan(0, $this->renderedItemCount($response->json('result')));
    }

    public function test_featured_deal_search_returns_at_most_the_limit_with_an_empty_keyword(): void
    {
        $this->createProducts(addedBy: ProductService::ADDED_BY_ADMIN, ownerId: $this->admin()->id);

        $response = $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.retail.deal.feature-search-product'), ['searchValue' => '', 'deal_id' => 0]);

        $response->assertOk();
        $this->assertLessThanOrEqual(ProductService::SEARCH_RESULT_LIMIT, $this->renderedItemCount($response->json('result')));
        $this->assertGreaterThan(0, $this->renderedItemCount($response->json('result')));
    }

    public function test_vendor_pos_search_returns_at_most_the_limit_with_an_empty_keyword(): void
    {
        $seller = $this->approvedSeller();
        $this->createProducts(addedBy: ProductService::ADDED_BY_SELLER, ownerId: $seller->id);

        $response = $this->actingAs($seller, 'seller')
            ->getJson(route('vendor.retail.pos.search-product', ['name' => '']));

        $response->assertOk();
        $this->assertGreaterThan(0, $response->json('count'));
        $this->assertLessThanOrEqual(ProductService::SEARCH_RESULT_LIMIT, $response->json('count'));
    }

    public function test_order_edit_search_returns_at_most_the_limit_with_an_empty_keyword(): void
    {
        $admin = $this->admin();
        $this->createProducts(addedBy: ProductService::ADDED_BY_ADMIN, ownerId: $admin->id);
        $order = $this->createEditableInHouseOrder();

        $response = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.retail.orders.search-for-edit-order-product', ['order_id' => $order->id, 'searchValue' => '']));

        $response->assertOk();
        $this->assertGreaterThan(0, $response->json('count'));
        $this->assertLessThanOrEqual(ProductService::SEARCH_RESULT_LIMIT, $response->json('count'));
    }

    private function renderedItemCount(string $html): int
    {
        return substr_count($html, 'data-id=') ?: substr_count($html, '<li');
    }

    private function createProducts(string $addedBy, int $ownerId): void
    {
        $template = $this->requireFixture(Product::query()->withoutGlobalScopes()->orderBy('id')->first(), 'product');

        for ($index = 0; $index < self::FIXTURE_PRODUCTS; $index++) {
            $template->replicate()->forceFill([
                'added_by' => $addedBy,
                'user_id' => $ownerId,
                'request_status' => ProductService::REQUEST_STATUS_APPROVED,
                'status' => 1,
                'slug' => 'bounded-picker-'.Str::lower(Str::random(12)),
                'code' => 'BNDPCK'.random_int(10000, 99999),
            ])->save();
        }
    }

    private function createEditableInHouseOrder(): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'seller_id' => 1,
            'seller_is' => 'admin',
            'order_type' => 'default_type',
            'order_group_id' => 'bounded-picker-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_PENDING,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
        ])->save();

        (new OrderDetail)->forceFill([
            'order_id' => $order->id,
            'product_id' => Product::query()->withoutGlobalScopes()->max('id'),
            'seller_id' => 1,
            'product_details' => json_encode(['name' => 'Bounded picker fixture', 'product_type' => 'physical']),
            'qty' => 1,
            'price' => 10,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'variant' => null,
            'variation' => [],
            'delivery_status' => 'pending',
            'payment_status' => 'unpaid',
            'discount_type' => 'discount_on_product',
            'is_stock_decreased' => 0,
        ])->save();

        return $order;
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()->where('status', 'approved')->orderBy('id')->first(),
            'approved seller',
        );
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}
