<?php

namespace Tests\Feature\Product;

use App\Events\RestockProductNotificationEvent;
use App\Models\Product;
use App\Models\ProductRetail;
use App\Services\New\ProductRetailService;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RestockVariantFulfilmentTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private int $productId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->productId = $this->insertProduct();
        Event::fake([RestockProductNotificationEvent::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_restocked_variant_is_fulfilled_and_notified_once_while_other_variants_are_out_of_stock(): void
    {
        $restockId = $this->insertRestockRequest(variant: 'Red-S');
        $this->insertRestockCustomer(restockId: $restockId);

        $this->updateStock(
            before: ['Red-S' => 0, 'Red-M' => 0, 'Red-L' => 0],
            after: ['Red-S' => 4, 'Red-M' => 0, 'Red-L' => 0],
        );

        Event::assertDispatchedTimes(RestockProductNotificationEvent::class, 1);
        Event::assertDispatched(RestockProductNotificationEvent::class, fn (RestockProductNotificationEvent $event): bool => $event->data['status'] === 'product_restocked');
        $this->assertFalse(DB::table('restock_products')->where('id', $restockId)->exists());
        $this->assertFalse(DB::table('restock_product_customers')->where('restock_product_id', $restockId)->exists());
    }

    public function test_a_variant_that_was_in_stock_keeps_its_request_when_another_variant_was_out_of_stock(): void
    {
        $restockId = $this->insertRestockRequest(variant: 'Red-S');

        $this->updateStock(
            before: ['Red-S' => 5, 'Red-M' => 0, 'Red-L' => 3],
            after: ['Red-S' => 6, 'Red-M' => 0, 'Red-L' => 3],
        );

        Event::assertNotDispatched(RestockProductNotificationEvent::class);
        $this->assertTrue(DB::table('restock_products')->where('id', $restockId)->exists());
    }

    public function test_a_variant_still_out_of_stock_keeps_its_request(): void
    {
        $restockId = $this->insertRestockRequest(variant: 'Red-M');

        $this->updateStock(
            before: ['Red-S' => 0, 'Red-M' => 0, 'Red-L' => 0],
            after: ['Red-S' => 4, 'Red-M' => 0, 'Red-L' => 0],
        );

        Event::assertNotDispatched(RestockProductNotificationEvent::class);
        $this->assertTrue(DB::table('restock_products')->where('id', $restockId)->exists());
    }

    public function test_changing_the_variation_set_clears_every_request_with_an_update_notice(): void
    {
        $restockId = $this->insertRestockRequest(variant: 'Red-M');

        $this->updateStock(
            before: ['Red-S' => 0, 'Red-M' => 0],
            after: ['Red-S' => 0, 'Red-XL' => 2],
        );

        Event::assertDispatchedTimes(RestockProductNotificationEvent::class, 1);
        Event::assertDispatched(RestockProductNotificationEvent::class, fn (RestockProductNotificationEvent $event): bool => $event->data['status'] === 'product_update');
        $this->assertFalse(DB::table('restock_products')->where('id', $restockId)->exists());
    }

    public function test_a_simple_product_back_in_stock_clears_its_request(): void
    {
        $restockId = $this->insertRestockRequest(variant: '');

        $before = $this->productWithVariations(quantities: [], currentStock: 0);
        $after = $this->productWithVariations(quantities: [], currentStock: 3);
        app(ProductRetailService::class)->updateRestockRequestListAndNotify(product: $before, updatedProduct: $after);

        Event::assertDispatchedTimes(RestockProductNotificationEvent::class, 1);
        $this->assertFalse(DB::table('restock_products')->where('id', $restockId)->exists());
    }

    private function updateStock(array $before, array $after): void
    {
        app(ProductRetailService::class)->updateRestockRequestListAndNotify(
            product: $this->productWithVariations(quantities: $before, currentStock: array_sum($before)),
            updatedProduct: $this->productWithVariations(quantities: $after, currentStock: array_sum($after)),
        );
    }

    private function productWithVariations(array $quantities, int $currentStock): Product
    {
        $product = Product::withoutGlobalScopes()->findOrFail($this->productId);
        $product->current_stock = $currentStock;
        $variations = [];
        foreach ($quantities as $type => $quantity) {
            $variations[] = ['type' => $type, 'price' => 10, 'sku' => 'RST-'.$type, 'qty' => $quantity];
        }
        $product->setRelation('retailDetail', new ProductRetail(['variation' => json_encode($variations)]));

        return $product;
    }

    private function insertRestockRequest(string $variant): int
    {
        return DB::table('restock_products')->insertGetId([
            'product_id' => $this->productId,
            'variant' => $variant,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertRestockCustomer(int $restockId): void
    {
        DB::table('restock_product_customers')->insert([
            'restock_product_id' => $restockId,
            'customer_id' => null,
            'variant' => 'Red-S',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => 'retail',
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Restock variant '.uniqid(),
            'slug' => 'restock-variant-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'category_id' => 0,
            'unit' => 'pc',
            'images' => json_encode([]),
            'colors' => json_encode([]),
            'attributes' => json_encode([]),
            'choice_options' => json_encode([]),
            'unit_price' => 10,
            'discount' => 0,
            'discount_type' => 'flat',
            'tax' => 0,
            'current_stock' => 0,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => ProductService::REQUEST_STATUS_APPROVED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
