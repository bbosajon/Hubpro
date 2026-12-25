<?php

namespace Tests\Feature\Deliveryman;

use App\Enums\WebConfigKey;
use App\Http\Controllers\Admin\Deliveryman\DeliveryManController as AdminDeliveryManController;
use App\Http\Controllers\Vendor\DeliveryMan\DeliveryManController as VendorDeliveryManController;
use App\Models\Seller;
use App\Services\New\BusinessSettingService;
use App\Services\New\DeliveryManService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DeliveryManRatingPaginationTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private int $sellerId;

    private int $deliveryManId;

    private int $limit;

    private int $fourStarCount;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->limit = (int) (app(BusinessSettingService::class)->getValueByType(type: WebConfigKey::PAGINATION_LIMIT) ?? DEFAULT_DATA_LIMIT);
        $this->fourStarCount = $this->limit + 2;
        $this->sellerId = random_int(900000, 999999);
        $this->deliveryManId = $this->insertDeliveryMan(sellerId: $this->sellerId);

        $this->insertReview(rating: 5);
        foreach (range(1, $this->fourStarCount) as $ignored) {
            $this->insertReview(rating: 4);
        }
    }

    public function test_admin_rating_page_paginates_in_sql_and_keeps_the_query_string(): void
    {
        $adminDeliveryManId = $this->insertDeliveryMan(sellerId: DeliveryManService::SELLER_ADMIN);
        DB::table('reviews')->where('delivery_man_id', $this->deliveryManId)->update(['delivery_man_id' => $adminDeliveryManId]);

        $data = $this->adminView(id: $adminDeliveryManId, query: ['page' => 2, 'from_date' => '2000-01-01', 'to_date' => '2099-12-31'])->getData();

        $this->assertPaginatedPageTwo($data['reviews']);
        $this->assertStringContainsString('from_date=2000-01-01', $data['reviews']->url(1));
        $this->assertStringContainsString('to_date=2099-12-31', $data['reviews']->url(1));
        $this->assertBreakdown($data, averageKey: 'averageRating');
    }

    public function test_vendor_rating_page_paginates_in_sql_and_keeps_the_query_string(): void
    {
        $data = $this->vendorView(query: ['page' => 2, 'from_date' => '2000-01-01', 'search' => ''])->getData();

        $this->assertPaginatedPageTwo($data['reviews']);
        $this->assertStringContainsString('from_date=2000-01-01', $data['reviews']->url(1));
        $this->assertBreakdown($data, averageKey: 'averageRatting');
    }

    public function test_breakdown_follows_the_rating_filter(): void
    {
        $data = $this->vendorView(query: ['rating' => 5])->getData();

        $this->assertSame(1, $data['total']);
        $this->assertSame(1, $data['five']);
        $this->assertSame(0, $data['four']);
        $this->assertEquals(5.0, $data['averageRatting']);
    }

    public function test_breakdown_follows_the_search_term_on_vendor_and_admin_pages(): void
    {
        DB::table('reviews')->where('delivery_man_id', $this->deliveryManId)->where('rating', 5)->update(['comment' => 'zebra-needle']);

        $vendor = $this->vendorView(query: ['search' => 'zebra-needle'])->getData();

        $this->assertSame(1, $vendor['total']);
        $this->assertSame(1, $vendor['five']);
        $this->assertSame(0, $vendor['four']);

        $adminDeliveryManId = $this->insertDeliveryMan(sellerId: DeliveryManService::SELLER_ADMIN);
        DB::table('reviews')->where('delivery_man_id', $this->deliveryManId)->update(['delivery_man_id' => $adminDeliveryManId]);

        $admin = $this->adminView(id: $adminDeliveryManId, query: ['searchValue' => 'zebra-needle'])->getData();

        $this->assertSame(1, $admin['total']);
        $this->assertSame(1, $admin['five']);
        $this->assertSame(0, $admin['four']);
    }

    private function assertPaginatedPageTwo(mixed $reviews): void
    {
        $this->assertInstanceOf(LengthAwarePaginator::class, $reviews);
        $this->assertSame($this->fourStarCount + 1, $reviews->total());
        $this->assertSame(2, $reviews->currentPage());
        $this->assertSame($this->fourStarCount + 1 - $this->limit, $reviews->count());
    }

    private function assertBreakdown(mixed $data, string $averageKey): void
    {
        $total = $this->fourStarCount + 1;

        $this->assertSame($total, $data['total']);
        $this->assertSame(1, $data['five']);
        $this->assertSame($this->fourStarCount, $data['four']);
        $this->assertSame(0, $data['three']);
        $this->assertEqualsWithDelta((5 + 4 * $this->fourStarCount) / $total, $data[$averageKey], 0.0001);
    }

    private function adminView(int $id, array $query): mixed
    {
        $request = $this->bindRequest(query: $query);

        return app(AdminDeliveryManController::class)->getRatingView($request, $id);
    }

    private function vendorView(array $query): mixed
    {
        $request = $this->bindRequest(query: $query);
        auth('seller')->setUser((new Seller)->forceFill(['id' => $this->sellerId]));

        return app(VendorDeliveryManController::class)->getRatingView($request, $this->deliveryManId);
    }

    private function bindRequest(array $query): Request
    {
        $request = Request::create('/delivery-man/rating', 'GET', $query);
        $this->app->instance('request', $request);

        return $request;
    }

    private function insertDeliveryMan(int $sellerId): int
    {
        return DB::table('delivery_men')->insertGetId([
            'seller_id' => $sellerId,
            'f_name' => 'Rated',
            'l_name' => 'Courier',
            'phone' => (string) random_int(100000000, 999999999),
            'password' => 'x',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertReview(int $rating): void
    {
        DB::table('reviews')->insert([
            'product_id' => null,
            'customer_id' => 1,
            'delivery_man_id' => $this->deliveryManId,
            'comment' => 'ok',
            'rating' => $rating,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
