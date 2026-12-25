<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Product;
use App\Models\Seller;
use App\Models\User;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class VendorReviewFilterExportTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresWholesaleAddon;

    private Seller $vendor;

    private Product $product;

    private User $firstCustomer;

    private User $secondCustomer;

    private array $reviewIds = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();
        RequestMemo::flush();

        parent::setUp();

        $this->rememberLanguageFiles();
        Cache::flush();
        RequestMemo::flush();
        $this->applyHttpViewSettings();
        $this->seedReviews();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function the_list_offers_only_the_vendors_reviewed_products_and_their_reviewers(): void
    {
        $page = $this->listPage(query: []);

        $page->assertSee('offcanvasReviewFilter', false)->assertSee(route('vendor.wholesale.reviews.export'), false);
        $this->assertContains($this->product->id, $page->viewData('productOptions')->pluck('id')->all());
        $this->assertEqualsCanonicalizing(
            [$this->firstCustomer->id, $this->secondCustomer->id],
            array_values(array_intersect(
                $page->viewData('customerOptions')->pluck('id')->all(),
                [$this->firstCustomer->id, $this->secondCustomer->id],
            )),
        );
        $this->assertFalse($page->viewData('hasActiveFilters'));
    }

    #[Test]
    public function the_customer_filter_lists_only_that_customers_reviews(): void
    {
        $page = $this->listPage(query: ['product_id' => $this->product->id, 'customer_id' => $this->secondCustomer->id]);

        $this->assertSame([$this->reviewIds['second']], $page->viewData('reviews')->pluck('id')->all());
        $this->assertTrue($page->viewData('hasActiveFilters'));
    }

    #[Test]
    public function the_status_and_date_filters_narrow_the_list(): void
    {
        $inactive = $this->listPage(query: ['product_id' => $this->product->id, 'status' => '0']);
        $this->assertSame([$this->reviewIds['inactive']], $inactive->viewData('reviews')->pluck('id')->all());

        $dated = $this->listPage(query: ['product_id' => $this->product->id, 'from' => '2001-01-01', 'to' => '2001-01-31']);
        $this->assertSame([$this->reviewIds['old']], $dated->viewData('reviews')->pluck('id')->all());
    }

    #[Test]
    public function a_product_of_another_vendor_matches_nothing(): void
    {
        $otherProductId = Product::query()
            ->where('business_module', BusinessModule::WHOLESALE)
            ->where(fn ($query) => $query->where('added_by', 'admin')->orWhere('user_id', '!=', $this->vendor->id))
            ->value('id');
        $this->requireFixture($otherProductId, 'a wholesale product of another owner');

        $page = $this->listPage(query: ['product_id' => $otherProductId]);

        $this->assertCount(0, $page->viewData('reviews'));
    }

    #[Test]
    public function the_export_downloads_the_filtered_reviews(): void
    {
        $response = $this->actingAs($this->vendor, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.wholesale.reviews.export', ['product_id' => $this->product->id, 'customer_id' => $this->secondCustomer->id]));

        $response->assertOk();
        $this->assertStringContainsString('Wholesale-product-review-list', (string) $response->headers->get('content-disposition'));
    }

    private function listPage(array $query): mixed
    {
        return $this->actingAs($this->vendor, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.wholesale.reviews.index', $query))
            ->assertOk();
    }

    private function seedReviews(): void
    {
        $this->product = $this->requireFixture(
            Product::query()->where('business_module', BusinessModule::WHOLESALE)->where('added_by', 'seller')->orderBy('id')->first(),
            'a vendor wholesale product',
        );
        $this->vendor = $this->requireFixture(Seller::query()->find($this->product->user_id), 'the product vendor');

        $customers = User::query()->where('id', '>', 0)->orderBy('id')->limit(2)->get();
        $this->requireFixture($customers->count() === 2 ? $customers : null, 'two customers');
        [$this->firstCustomer, $this->secondCustomer] = [$customers[0], $customers[1]];

        DB::table('reviews')->where('product_id', $this->product->id)->delete();

        $this->reviewIds = [
            'first' => $this->insertReview(customerId: $this->firstCustomer->id, status: 1, createdAt: now()),
            'second' => $this->insertReview(customerId: $this->secondCustomer->id, status: 1, createdAt: now()),
            'inactive' => $this->insertReview(customerId: $this->firstCustomer->id, status: 0, createdAt: now()),
            'old' => $this->insertReview(customerId: $this->firstCustomer->id, status: 1, createdAt: now()->setDate(2001, 1, 15)),
        ];
    }

    private function insertReview(int $customerId, int $status, mixed $createdAt): int
    {
        return DB::table('reviews')->insertGetId([
            'product_id' => $this->product->id,
            'customer_id' => $customerId,
            'comment' => 'Filter test review',
            'rating' => 4,
            'status' => $status,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
