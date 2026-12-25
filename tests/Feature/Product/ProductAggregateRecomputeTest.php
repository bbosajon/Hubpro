<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\Review;
use App\Services\Cache\AppCache;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Concerns\RunsMigrationSteps;
use Tests\TestCase;

#[Group('serial')]
class ProductAggregateRecomputeTest extends TestCase
{
    use DatabaseTransactions;
    use RunsMigrationSteps;

    private const MIGRATION = 'database/migrations/2026_10_19_152510_add_product_read_models_and_report_indexes.php';

    private const DELIVERY_MAN_ID = 987651;

    public function test_the_upgrade_migration_restores_the_storefront_rating_on_every_product(): void
    {
        $mixedProductId = $this->insertProduct(label: 'mixed');
        $deliveryOnlyProductId = $this->insertProduct(label: 'delivery-only');
        $unreviewedProductId = $this->insertProduct(label: 'unreviewed');

        $this->createReview(productId: $mixedProductId, rating: 5);
        $this->createReview(productId: $mixedProductId, rating: 4);
        $this->createReview(productId: $mixedProductId, rating: 1, status: 0);
        $this->createReview(productId: $mixedProductId, rating: 1, deliveryManId: self::DELIVERY_MAN_ID);
        $this->createReview(productId: $deliveryOnlyProductId, rating: 2, deliveryManId: self::DELIVERY_MAN_ID);

        DB::table('products')
            ->whereIn('id', [$mixedProductId, $deliveryOnlyProductId, $unreviewedProductId])
            ->update(['rating_avg' => 2.33, 'rating_count' => 3]);

        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'recomputeProductRatings');

        $this->assertStoredRating(productId: $mixedProductId, average: 4.5, count: 2);
        $this->assertStoredRating(productId: $deliveryOnlyProductId, average: 0.0, count: 0);
        $this->assertStoredRating(productId: $unreviewedProductId, average: 0.0, count: 0);

        $this->runMigrationStep(migrationPath: self::MIGRATION, step: 'recomputeProductRatings');

        $this->assertStoredRating(productId: $mixedProductId, average: 4.5, count: 2);
    }

    public function test_reconcile_drops_the_products_cache_once_however_many_chunks_it_runs(): void
    {
        $productIds = [$this->insertProduct(label: 'first'), $this->insertProduct(label: 'second'), $this->insertProduct(label: 'third')];

        $this->artisan('products:reconcile-aggregates')->assertSuccessful();

        DB::table('products')->whereIn('id', $productIds)->update(['rating_count' => 7]);

        $this->assertSame(1, $this->countProductsCacheRotations(fn () => $this->artisan('products:reconcile-aggregates', ['--chunk' => 1])->assertSuccessful()));
        $this->assertSame(0, $this->countProductsCacheRotations(fn () => $this->artisan('products:reconcile-aggregates', ['--chunk' => 1])->assertSuccessful()));
    }

    public function test_backfill_drops_the_products_cache_once_however_many_chunks_it_runs(): void
    {
        $productIds = [$this->insertProduct(label: 'first'), $this->insertProduct(label: 'second')];

        $this->artisan('products:reconcile-aggregates')->assertSuccessful();

        DB::table('products')->whereIn('id', $productIds)->update(['rating_count' => 7]);

        $this->assertSame(1, $this->countProductsCacheRotations(fn () => $this->artisan('products:backfill-aggregates', ['--fresh' => true, '--chunk' => 1])->run()));

        foreach ($productIds as $productId) {
            $this->assertStoredRating(productId: $productId, average: 0.0, count: 0);
        }
    }

    private function countProductsCacheRotations(callable $run): int
    {
        $versionKey = AppCache::PREFIX.'ver:'.CacheGroup::PRODUCTS;
        $rotations = 0;

        Event::listen(KeyWritten::class, function (KeyWritten $event) use ($versionKey, &$rotations): void {
            if ($event->key === $versionKey) {
                $rotations++;
            }
        });

        $run();

        Event::forget(KeyWritten::class);

        return $rotations;
    }

    private function insertProduct(string $label): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Aggregate recompute '.$label,
            'slug' => 'aggregate-recompute-'.$label.'-'.uniqid(),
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
            'status' => 1,
            'request_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createReview(int $productId, int $rating, ?int $deliveryManId = null, int $status = 1): Review
    {
        return Review::query()->create([
            'product_id' => $productId,
            'customer_id' => 0,
            'delivery_man_id' => $deliveryManId,
            'comment' => 'Aggregate recompute review',
            'rating' => $rating,
            'status' => $status,
        ]);
    }

    private function assertStoredRating(int $productId, float $average, int $count): void
    {
        $stored = DB::table('products')->where('id', $productId)->first(['rating_avg', 'rating_count']);

        $this->assertSame($average, round((float) $stored->rating_avg, 2), "rating_avg of product {$productId}");
        $this->assertSame($count, (int) $stored->rating_count, "rating_count of product {$productId}");
    }
}
