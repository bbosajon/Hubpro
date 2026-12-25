<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Events\OrderStatusChangedEvent;
use App\Listeners\OrderStatusMarkDetailsDeliveredListener;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Services\New\OrderService;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RetailBestSellingSoldQuantityTest extends TestCase
{
    use DatabaseTransactions;

    private const UNUSED_ORDER_ID = 987654321;

    private array $productIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['search.driver' => 'like', 'product.sort_source' => 'denormalized']);

        foreach (['digital_product' => 1, 'product_brand' => 1, 'business_mode' => 'multi', 'best_selling_product_list_priority' => ['custom_sorting_status' => 0]] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => json_encode($value), 'updated_at' => now()]);
        }
        forgetWebConfig();

        $this->productIds = [
            'bulk' => $this->insertProduct(label: 'bulk'),
            'frequent' => $this->insertProduct(label: 'frequent'),
            'undelivered' => $this->insertProduct(label: 'undelivered'),
        ];

        $this->insertOrderLine(productId: $this->productIds['bulk'], qty: 131, deliveryStatus: 'delivered');
        foreach (range(1, 3) as $line) {
            $this->insertOrderLine(productId: $this->productIds['frequent'], qty: 1, deliveryStatus: 'delivered');
        }
        $this->insertOrderLine(productId: $this->productIds['undelivered'], qty: 50, deliveryStatus: 'pending');

        app(ProductRetailService::class)->refreshAggregates(productIds: array_values($this->productIds));
    }

    public function test_best_selling_list_ranks_by_units_sold_on_delivered_lines(): void
    {
        $expected = [$this->productIds['bulk'], $this->productIds['frequent'], $this->productIds['undelivered']];

        $this->assertSame($expected, $this->ownIds(ids: $this->storefrontIds()));
    }

    public function test_best_selling_home_section_ranks_by_units_sold_on_delivered_lines(): void
    {
        $section = app(ProductRetailService::class)->getSectionList(section: ProductRetailService::SECTION_BEST_SELLING, dataLimit: 'all');

        $this->assertSame(
            [$this->productIds['bulk'], $this->productIds['frequent'], $this->productIds['undelivered']],
            $this->ownIds(ids: $section->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()),
        );
    }

    public function test_stored_sold_quantity_is_the_sum_of_delivered_units(): void
    {
        $this->assertSame(131, $this->soldQuantity(product: 'bulk'));
        $this->assertSame(3, $this->soldQuantity(product: 'frequent'));
        $this->assertSame(0, $this->soldQuantity(product: 'undelivered'));
    }

    public function test_delivering_an_order_adds_its_units_to_the_sold_quantity_at_once(): void
    {
        DB::table('order_details')->where('product_id', $this->productIds['undelivered'])->update(['order_id' => self::UNUSED_ORDER_ID]);
        $order = (new Order)->forceFill(['id' => self::UNUSED_ORDER_ID]);

        app(OrderStatusMarkDetailsDeliveredListener::class)->handle(new OrderStatusChangedEvent(
            order: $order,
            orderStatus: OrderService::STATUS_DELIVERED,
            historyUserType: 'admin',
            actorId: 1,
            cause: null,
        ));

        $this->assertSame(50, $this->soldQuantity(product: 'undelivered'));
        $this->assertSame(
            [$this->productIds['bulk'], $this->productIds['undelivered'], $this->productIds['frequent']],
            $this->ownIds(ids: $this->storefrontIds()),
        );
    }

    public function test_a_delivered_line_saved_through_the_model_moves_the_sold_quantity_by_its_units(): void
    {
        $line = OrderDetail::query()->where('product_id', $this->productIds['undelivered'])->firstOrFail();

        $line->update(['delivery_status' => 'delivered']);
        $this->assertSame(50, $this->soldQuantity(product: 'undelivered'));

        $line->update(['delivery_status' => 'returned']);
        $this->assertSame(0, $this->soldQuantity(product: 'undelivered'));
    }

    private function soldQuantity(string $product): int
    {
        return (int) DB::table('products')->where('id', $this->productIds[$product])->value('sold_qty');
    }

    private function storefrontIds(): array
    {
        return collect(app(ProductRetailService::class)->getStorefrontList(filters: [ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_BEST_SELLING], dataLimit: 500)->items())
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function ownIds(array $ids): array
    {
        return array_values(array_intersect($ids, $this->productIds));
    }

    private function insertProduct(string $label): int
    {
        $id = DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Best selling '.$label,
            'slug' => 'best-selling-'.$label.'-'.uniqid(),
            'code' => 'BS'.strtoupper(substr(md5(uniqid($label, true)), 0, 8)),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'unit' => 'pc',
            'images' => json_encode([]),
            'colors' => json_encode([]),
            'attributes' => json_encode([]),
            'choice_options' => json_encode([]),
            'unit_price' => 10,
            'discount' => 0,
            'discount_type' => 'flat',
            'tax' => 0,
            'current_stock' => 500,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => 1,
            'details' => 'Best selling',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('products_retail')->insert(['product_id' => $id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function insertOrderLine(int $productId, int $qty, string $deliveryStatus): void
    {
        DB::table('order_details')->insert([
            'product_id' => $productId,
            'seller_id' => 1,
            'qty' => $qty,
            'price' => 10,
            'tax' => 0,
            'discount' => 0,
            'delivery_status' => $deliveryStatus,
            'payment_status' => 'paid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
