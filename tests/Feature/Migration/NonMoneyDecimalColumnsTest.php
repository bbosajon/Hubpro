<?php

namespace Tests\Feature\Migration;

use App\Enums\BusinessModule;
use App\Http\Resources\V6\Customer\ProductResource;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Wholesale\app\Models\ProductWholesale;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NonMoneyDecimalColumnsTest extends TestCase
{
    use DatabaseTransactions;

    private const DUMP_FILE = 'installation/backup/database.sql';

    public static function restoredColumns(): array
    {
        return [
            'product rating average' => ['products', 'rating_avg', 'decimal(3,2)', "`rating_avg` decimal(3,2) NOT NULL DEFAULT '0.00'", 'idx_products_status_rating_avg'],
            'wholesale discount percentage' => ['products_wholesale', 'discount_percentage', 'decimal(8,2)', "`discount_percentage` decimal(8,2) NOT NULL DEFAULT '0.00'", 'products_wholesale_discount_percentage_index'],
        ];
    }

    public static function moneyColumns(): array
    {
        return [
            'product price' => ['products', 'unit_price'],
            'order amount' => ['orders', 'order_amount'],
            'customer wallet' => ['users', 'wallet_balance'],
            'ledger debit' => ['ledger_entries', 'debit'],
            'order paid amount' => ['orders', 'paid_amount'],
        ];
    }

    #[DataProvider('restoredColumns')]
    public function test_derived_two_decimal_columns_keep_their_original_type_and_index(string $table, string $column, string $type, string $dumpDefinition, string $index): void
    {
        $definition = $this->column(table: $table, column: $column);

        $this->assertSame($type, $definition['type']);
        $this->assertFalse($definition['nullable']);
        $this->assertSame('0.00', trim((string) $definition['default'], "'"));
        $this->assertContains($index, array_column(Schema::getIndexes($table), 'name'));
        $this->assertStringContainsString($dumpDefinition, file_get_contents(base_path(self::DUMP_FILE)));
    }

    #[DataProvider('moneyColumns')]
    public function test_money_columns_stay_decimal_30_12(string $table, string $column): void
    {
        $this->assertSame('decimal(30,12)', $this->column(table: $table, column: $column)['type']);
    }

    public function test_a_stored_rating_reads_back_with_two_decimals_and_the_v6_product_prints_a_number(): void
    {
        $productId = $this->insertProduct(ratingAverage: 4.5);

        $this->assertSame('4.50', (string) DB::table('products')->where('id', $productId)->value('rating_avg'));

        $product = Product::query()->withoutGlobalScopes()->findOrFail($productId);
        $resource = (new ProductResource($product))->toArray(Request::create('/'));

        $this->assertSame(4.5, $product->rating_avg);
        $this->assertSame(4.5, $resource['rating']);
        $this->assertStringContainsString('"rating":4.5,', json_encode(['rating' => $resource['rating'], 'next' => true]));
    }

    public function test_a_stored_wholesale_discount_reads_back_with_two_decimals_and_casts_to_a_number(): void
    {
        $this->requireTable(table: 'products_wholesale');

        $detailId = DB::table('products_wholesale')->insertGetId([
            'product_id' => $this->insertProduct(ratingAverage: 0),
            'discount_percentage' => 12.5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame('12.50', (string) DB::table('products_wholesale')->where('id', $detailId)->value('discount_percentage'));
        $this->assertSame(12.5, ProductWholesale::query()->findOrFail($detailId)->discount_percentage);
    }

    private function column(string $table, string $column): array
    {
        $this->requireTable(table: $table);

        foreach (Schema::getColumns($table) as $definition) {
            if ($definition['name'] === $column) {
                return [...$definition, 'type' => strtolower(str_replace(' ', '', $definition['type']))];
            }
        }

        $this->fail("{$table}.{$column} does not exist.");
    }

    private function requireTable(string $table): void
    {
        if (! Schema::hasTable($table)) {
            $this->markTestSkipped("{$table} is not installed in the test database.");
        }
    }

    private function insertProduct(float $ratingAverage): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Decimal column product',
            'slug' => 'decimal-column-product-'.uniqid(),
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
            'current_stock' => 5,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'rating_avg' => $ratingAverage,
            'status' => 1,
            'request_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
