<?php

namespace Tests\Feature\Order\Concerns;

use App\Enums\BusinessModule;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Services\AttributeService;
use Modules\Wholesale\app\Services\OrderService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;

trait WholesaleEditOrderFixtures
{
    private const FIXTURE_IN_HOUSE_SELLER_ID = 1;

    private const FIXTURE_ORDERED_QUANTITY = 10;

    private const FIXTURE_ORDERED_UNIT_PRICE = 50;

    private const FIXTURE_ORDER_AMOUNT = 500;

    private const FIXTURE_STARTING_STOCK = 1000;

    private const FIXTURE_SECOND_TIER_UNIT_PRICE = 40;

    private int $nextOrderId = 0;

    private ?Seller $seller = null;

    private ?Model $product = null;

    protected function product(): Model
    {
        return $this->product ??= $this->createProduct();
    }

    protected function createVariationTierProduct(): Model
    {
        $attributeIds = app(AttributeService::class)->getIds();

        if ($attributeIds === []) {
            $this->markTestSkipped('Test database has no wholesale attributes.');
        }

        $attributeId = (int) $attributeIds[0];

        return $this->createProduct(overrides: [
            'minimum_order_qty' => 1,
            'current_stock' => 200,
            'choice_attributes' => [$attributeId],
            'choice_no' => [$attributeId],
            'choice' => ['Size'],
            'choice_options_'.$attributeId => ['S,M'],
            'qty_S' => 100,
            'qty_M' => 100,
            'variation_based_price' => 1,
            'variation_type' => (string) $attributeId,
            'quantity_based_price' => 1,
            'tier_min_qty' => [1, 10],
            'tier_max_qty' => ['9', ''],
            'tier_unit_price' => [null, null],
            'variation_tier_price' => ['S' => [100, 90], 'M' => [110, 95]],
        ], currentStock: 200);
    }

    protected function createProduct(?Seller $seller = null, array $tierMaxQuantities = ['49', ''], array $overrides = [], int $currentStock = self::FIXTURE_STARTING_STOCK): Model
    {
        $seller ??= $this->seller();
        $shopId = (int) DB::table('shops')->where('seller_id', $seller->id)->value('id');
        $service = app(ProductWholesaleService::class);
        $product = $service->create(addedBy: ProductWholesaleService::ADDED_BY_SELLER, userId: (int) $seller->id, shopId: $shopId, data: [
            'lang' => ['en'],
            'name' => ['Wholesale order edit fixture'],
            'description' => ['Wholesale order edit fixture'],
            'code' => 'WSEDIT'.random_int(100000, 999999),
            'category_id' => $this->categoryId(),
            'unit' => 'pc',
            'shipping_cost' => 0,
            'discount' => 0,
            'discount_type' => ProductWholesaleService::DISCOUNT_TYPE_FLAT,
            'tax_model' => ProductWholesaleService::TAX_MODEL_EXCLUDE,
            'minimum_order_qty' => 10,
            'current_stock' => self::FIXTURE_STARTING_STOCK,
            'quantity_based_price' => 1,
            'tier_min_qty' => [10, 50],
            'tier_max_qty' => $tierMaxQuantities,
            'tier_unit_price' => [self::FIXTURE_ORDERED_UNIT_PRICE, self::FIXTURE_SECOND_TIER_UNIT_PRICE],
            ...$overrides,
        ]);

        $service->updateStatus($product->id, true);
        Product::query()->whereKey($product->id)->update(['request_status' => ProductWholesaleService::REQUEST_STATUS_APPROVED, 'current_stock' => $currentStock]);

        return Product::query()->withoutGlobalScopes()->findOrFail($product->id);
    }

    protected function createOrder(?Seller $seller = null, array $attributes = [], ?Model $product = null, int $quantity = self::FIXTURE_ORDERED_QUANTITY, float $unitPrice = self::FIXTURE_ORDERED_UNIT_PRICE, string $variant = ''): Order
    {
        $seller ??= $this->seller();
        $product ??= $this->product();

        if ($product !== $this->product) {
            $this->product = $product;
        }

        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => $this->nextOrderId(),
            'business_module' => BusinessModule::WHOLESALE,
            'customer_id' => $this->customer()->id,
            'is_guest' => 0,
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
            'order_type' => 'default_type',
            'order_group_id' => 'wholesale-edit-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_PENDING,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => self::FIXTURE_ORDER_AMOUNT,
            'init_order_amount' => self::FIXTURE_ORDER_AMOUNT,
            'admin_commission' => 0,
            'shipping_cost' => 0,
            'shipping_method_id' => 0,
            'is_shipping_free' => 0,
            'shipping_responsibility' => 'inhouse_shipping',
            'discount_amount' => 0,
            'discount_type' => null,
            'coupon_code' => null,
            'extra_discount' => 0,
            'refer_and_earn_discount' => 0,
            'edited_status' => 0,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'delivery_man_id' => null,
            'deliveryman_charge' => 0,
            'is_pause' => 0,
            'created_at' => now(),
            ...$attributes,
        ])->save();

        $detail = new OrderDetail;
        $detail->forceFill([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => $seller->id,
            'product_details' => json_encode(['id' => $product->id, 'name' => 'Wholesale order edit fixture', 'product_type' => 'physical']),
            'qty' => $quantity,
            'price' => $unitPrice,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'variant' => $variant,
            'variation' => [],
            'delivery_status' => 'pending',
            'payment_status' => 'unpaid',
            'discount_type' => 'discount_on_product',
            'is_stock_decreased' => 1,
        ])->save();

        return $order;
    }

    protected function orderedQuantity(Order $order): int
    {
        return (int) OrderDetail::query()->where('order_id', $order->id)->sum('qty');
    }

    protected function currentStock(): int
    {
        return (int) DB::table('products')->where('id', $this->product()->id)->value('current_stock');
    }

    protected function editHistoryCount(Order $order): int
    {
        return DB::table('order_edit_histories')->where('order_id', $order->id)->count();
    }

    protected function nextOrderId(): int
    {
        if ($this->nextOrderId === 0) {
            $this->nextOrderId = (int) Order::query()->withoutGlobalScopes()->max('id') + random_int(100000, 900000);
        }

        return ++$this->nextOrderId;
    }

    protected function seller(): Seller
    {
        return $this->seller ??= $this->approvedSellers()[0];
    }

    protected function otherSeller(): Seller
    {
        return $this->approvedSellers()[1];
    }

    /** @return array<int, Seller> */
    protected function approvedSellers(): array
    {
        $sellers = Seller::query()
            ->where('status', 'approved')
            ->where('id', '!=', self::FIXTURE_IN_HOUSE_SELLER_ID)
            ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
            ->orderBy('id')
            ->limit(2)
            ->get()
            ->all();

        if (count($sellers) < 2) {
            $this->markTestSkipped('Test database has fewer than 2 approved sellers with a vendor shop.');
        }

        return $sellers;
    }

    protected function customer(): User
    {
        return $this->requireFixture(User::query()->where('id', '>', 0)->where('is_active', 1)->orderBy('id')->first(), 'active customer');
    }

    protected function categoryId(): int
    {
        return (int) $this->requireFixture(
            Category::query()->where('business_module', BusinessModule::WHOLESALE)->where('position', 0)->value('id'),
            'wholesale category',
        );
    }
}
