<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Category;
use App\Models\Seller;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Wholesale\app\Events\CampaignDiscountRangeChangedEvent;
use Modules\Wholesale\app\Events\ProductCampaignDiscountChangedEvent;
use Modules\Wholesale\app\Listeners\CampaignParticipationReconcileListener;
use Modules\Wholesale\app\Services\Campaign\CampaignParticipationService;
use Modules\Wholesale\app\Services\Campaign\CampaignService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use RuntimeException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class CampaignRangeReconcileTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresWholesaleAddon;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_range_change_revises_removes_and_keeps_rows_like_the_per_row_logic(): void
    {
        $campaign = $this->createCampaign();
        $kept = $this->createProduct(discount: 12);
        $revised = $this->createProduct(discount: 18);
        $removed = $this->createProduct(discount: 8);

        $this->enrol($campaign, [$kept->id => 12.0, $revised->id => 1.0, $removed->id => 8.0]);

        $this->narrowRange($campaign, min: 10, max: 20);

        $this->assertSame(
            [$kept->id => 12.0, $revised->id => 18.0],
            $this->discountsByProductId($campaign),
        );
        $this->assertSame(
            $this->expectedDiscounts([$kept, $revised, $removed], min: 10.0, max: 20.0),
            $this->discountsByProductId($campaign),
        );
    }

    public function test_participation_with_no_remaining_product_is_removed(): void
    {
        $campaign = $this->createCampaign();
        $product = $this->createProduct(discount: 8);

        $this->enrol($campaign, [$product->id => 8.0]);

        $this->narrowRange($campaign, min: 10, max: 20);

        $this->assertSame([], $this->discountsByProductId($campaign));
        $this->assertSame(0, $this->participationCount($campaign));
    }

    public function test_range_change_issues_constant_write_queries_regardless_of_product_count(): void
    {
        $small = $this->writeQueryCountForRangeChange(productCount: 3);
        $large = $this->writeQueryCountForRangeChange(productCount: 30);

        $this->assertGreaterThan(0, $small);
        $this->assertSame($small, $large);
    }

    public function test_product_handler_stays_synchronous_and_range_handler_is_not_queued(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, app(CampaignParticipationReconcileListener::class));
        $this->assertCount(1, Event::getListeners(ProductCampaignDiscountChangedEvent::class));
        $this->assertCount(1, Event::getListeners(CampaignDiscountRangeChangedEvent::class));
    }

    public function test_product_update_that_throws_leaves_participation_unchanged(): void
    {
        $campaign = $this->createCampaign();
        $product = $this->createProduct(discount: 12);

        $this->enrol($campaign, [$product->id => 12.0]);

        try {
            DB::transaction(function () use ($product): void {
                $product->forceFill(['discount' => 99])->save();

                event(new ProductCampaignDiscountChangedEvent(productId: $product->id));

                throw new RuntimeException('product update failed');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame([$product->id => 12.0], $this->discountsByProductId($campaign));
    }

    public function test_product_discount_change_inside_the_transaction_reconciles_synchronously(): void
    {
        $campaign = $this->createCampaign();
        $product = $this->createProduct(discount: 12);

        $this->enrol($campaign, [$product->id => 12.0]);

        DB::transaction(function () use ($product): void {
            $product->forceFill(['discount' => 20])->save();

            event(new ProductCampaignDiscountChangedEvent(productId: $product->id));

            $this->assertSame([$product->id => 20.0], $this->discountsByProductId($this->campaignFor($product)));
        });
    }

    private function writeQueryCountForRangeChange(int $productCount): int
    {
        $campaign = $this->createCampaign();
        $discountsByProductId = [];

        for ($index = 0; $index < $productCount; $index++) {
            $product = $this->createProduct(discount: $index % 2 === 0 ? 12 + ($index % 5) : 8);
            $discountsByProductId[$product->id] = 1.0;
        }

        $this->enrol($campaign, $discountsByProductId);

        $writes = 0;

        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(update|delete|insert)\b/i', $query->sql) === 1 && str_contains($query->sql, 'campaign_shop')) {
                $writes++;
            }
        });

        $this->narrowRange($campaign, min: 10, max: 20);

        return $writes;
    }

    private function narrowRange(Model $campaign, float $min, float $max): void
    {
        $campaign->forceFill(['min_discount' => $min, 'max_discount' => $max])->save();

        event(new CampaignDiscountRangeChangedEvent(campaignId: $campaign->id));
    }

    private function expectedDiscounts(array $products, float $min, float $max): array
    {
        $expected = [];

        foreach ($products as $product) {
            $discount = app(ProductWholesaleService::class)->getQualifyingCampaignDiscountForProduct(
                product: $product->fresh('wholesaleDetail'),
                minDiscount: $min,
                maxDiscount: $max,
            );

            if ($discount !== null) {
                $expected[$product->id] = $discount;
            }
        }

        return $expected;
    }

    private function discountsByProductId(Model $campaign): array
    {
        return app(CampaignParticipationService::class)
            ->getProductRowsByCampaign(campaignId: $campaign->id)
            ->mapWithKeys(fn (Model $row): array => [(int) $row->product_id => (float) $row->discount])
            ->sortKeys()
            ->all();
    }

    private function participationCount(Model $campaign): int
    {
        return app(CampaignParticipationService::class)->getList(
            dataLimit: 'all',
            filters: ['campaign_id' => $campaign->id],
        )->count();
    }

    private function campaignFor(Model $product): Model
    {
        $row = app(CampaignParticipationService::class)->getProductRowsByProduct(productId: $product->id)->first();

        return app(CampaignService::class)->find(id: $row->campaignShop->campaign_id, relations: []);
    }

    private function createCampaign(): Model
    {
        return app(CampaignService::class)->create(data: [
            'lang' => ['en'],
            'title' => ['Range reconcile fixture campaign'],
            'description' => ['Range reconcile fixture'],
            'min_discount' => 5,
            'max_discount' => 50,
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ]);
    }

    private function enrol(Model $campaign, array $discountsByProductId): void
    {
        app(CampaignParticipationService::class)->enrolShop(
            campaignId: $campaign->id,
            sellerId: $this->seller()->id,
            discountsByProductId: $discountsByProductId,
        );
    }

    private function createProduct(int $discount): Model
    {
        $product = app(ProductWholesaleService::class)->create(data: [
            'lang' => ['en'],
            'name' => ['Range reconcile product fixture'],
            'description' => ['Range reconcile product fixture'],
            'code' => 'WSRNG'.random_int(10000, 99999),
            'category_id' => $this->categoryId(),
            'unit' => 'pc',
            'shipping_cost' => 0,
            'minimum_order_qty' => 1,
            'current_stock' => 100,
            'discount' => 0,
            'discount_type' => ProductWholesaleService::DISCOUNT_TYPE_FLAT,
            'tax_model' => ProductWholesaleService::TAX_MODEL_EXCLUDE,
            'quantity_based_price' => 1,
            'tier_min_qty' => [1],
            'tier_max_qty' => [''],
            'tier_unit_price' => [100],
        ]);

        $product->forceFill([
            'status' => 1,
            'request_status' => 1,
            'discount' => $discount,
            'discount_type' => ProductWholesaleService::DISCOUNT_TYPE_PERCENT,
        ])->save();

        return $product;
    }

    private function seller(): Seller
    {
        static $seller = null;

        return $seller ??= $this->requireFixture(Seller::query()->orderBy('id')->first(), 'seller');
    }

    private function categoryId(): int
    {
        static $categoryId = null;

        return $categoryId ??= (int) $this->requireFixture(
            Category::query()->where('business_module', BusinessModule::WHOLESALE)->where('position', 0)->value('id'),
            'wholesale category',
        );
    }
}
