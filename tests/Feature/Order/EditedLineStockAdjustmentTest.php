<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Models\Product;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Order\Concerns\SimulatesConcurrentCommit;
use Tests\TestCase;

class EditedLineStockAdjustmentTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use SimulatesConcurrentCommit;

    private const STARTING_STOCK = 10;

    private const CONCURRENT_CHECKOUT_QUANTITY = 3;

    private const RETURNED_QUANTITY = 2;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_an_edited_line_adds_its_change_to_the_current_stock(): void
    {
        $productId = $this->stockedProductId();

        app(ProductRetailService::class)->adjustStockForEditedLine(productId: $productId, variant: null, quantityChange: self::RETURNED_QUANTITY);

        $this->assertSame(self::STARTING_STOCK + self::RETURNED_QUANTITY, $this->currentStock(productId: $productId));
    }

    public function test_an_edited_line_keeps_a_checkout_that_sold_the_product_meanwhile(): void
    {
        $productId = $this->stockedProductId();
        $this->commitConcurrentlyAfterFirstRead(
            tables: ['products', 'products_retail'],
            rowId: $productId,
            concurrentCommit: fn () => DB::table('products')->where('id', $productId)->decrement('current_stock', self::CONCURRENT_CHECKOUT_QUANTITY),
            isLockingReadIncluded: true,
        );

        app(ProductRetailService::class)->adjustStockForEditedLine(productId: $productId, variant: null, quantityChange: self::RETURNED_QUANTITY);

        $this->assertTrue($this->isConcurrentCommitApplied);
        $this->assertSame(
            self::STARTING_STOCK - self::CONCURRENT_CHECKOUT_QUANTITY + self::RETURNED_QUANTITY,
            $this->currentStock(productId: $productId),
        );
    }

    private function stockedProductId(): int
    {
        $product = $this->requireFixture(
            Product::query()->where('business_module', BusinessModule::RETAIL)->where('product_type', 'physical')->orderBy('id')->first(),
            'retail physical product',
        );
        DB::table('products')->where('id', $product->id)->update(['current_stock' => self::STARTING_STOCK]);

        return (int) $product->id;
    }

    private function currentStock(int $productId): int
    {
        return (int) DB::table('products')->where('id', $productId)->value('current_stock');
    }
}
