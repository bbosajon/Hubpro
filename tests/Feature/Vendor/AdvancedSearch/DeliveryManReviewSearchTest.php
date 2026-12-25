<?php

namespace Tests\Feature\Vendor\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Models\DeliveryMan;
use App\Models\Review;
use App\Models\Seller;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\IndexesAdvancedSearchRecords;
use Tests\TestCase;

class DeliveryManReviewSearchTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;

    private const PROBE = 'Zqxdmreviewprobe';

    private const DELIVERY_MAN_REVIEW_TYPE = 'delivery_man_reviews';

    private const PRODUCT_REVIEW_TYPE = 'reviews';

    private const ADMIN_DELIVERY_MAN_SELLER_ID = 0;

    private const INACTIVE_STATUS = 0;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ENGLISH_LOCALE = 'en';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        config(['search.driver' => 'like']);
    }

    public function test_a_vendor_finds_the_reviews_of_its_own_delivery_man_and_another_vendor_never_does(): void
    {
        [$owner, $otherVendor] = $this->approvedSellers(count: 2);
        $deliveryMan = $this->createDeliveryMan(sellerId: $owner->id);
        $this->createDeliveryManReview(deliveryMan: $deliveryMan, status: self::INACTIVE_STATUS);
        $ratingUri = $this->relativeRoute(name: 'vendor.delivery-man.rating', parameters: ['id' => $deliveryMan->id, 'search' => Str::lower(self::PROBE)]);

        $ownerResponse = $this->search(seller: $owner);

        $this->assertSame([$ratingUri], $this->uris(response: $ownerResponse, type: self::DELIVERY_MAN_REVIEW_TYPE));
        $this->assertSame([], $this->uris(response: $ownerResponse, type: self::PRODUCT_REVIEW_TYPE));
        $this->assertSame([], $this->uris(response: $this->search(seller: $otherVendor), type: self::DELIVERY_MAN_REVIEW_TYPE));
    }

    public function test_the_review_is_owned_by_the_delivery_mans_vendor_and_follows_a_move_to_another_vendor(): void
    {
        [$owner, $otherVendor] = $this->approvedSellers(count: 2);
        $deliveryMan = $this->createDeliveryMan(sellerId: $owner->id);
        $reviewId = $this->createDeliveryManReview(deliveryMan: $deliveryMan);

        $this->assertSame($owner->id, (int) $this->reviewRecord(reviewId: $reviewId)?->seller_id);

        $deliveryMan->update(['seller_id' => $otherVendor->id]);

        $this->assertSame($otherVendor->id, (int) $this->reviewRecord(reviewId: $reviewId)?->seller_id);
        $this->assertSame([], $this->uris(response: $this->search(seller: $owner), type: self::DELIVERY_MAN_REVIEW_TYPE));
    }

    public function test_a_review_of_an_admin_delivery_man_belongs_to_no_vendor(): void
    {
        [$owner] = $this->approvedSellers(count: 1);
        $reviewId = $this->createDeliveryManReview(deliveryMan: $this->createDeliveryMan(sellerId: self::ADMIN_DELIVERY_MAN_SELLER_ID));

        $this->assertNull($this->reviewRecord(reviewId: $reviewId)?->seller_id);
        $this->assertSame([], $this->uris(response: $this->search(seller: $owner), type: self::DELIVERY_MAN_REVIEW_TYPE));
    }

    private function createDeliveryMan(int $sellerId): DeliveryMan
    {
        $id = DB::table('delivery_men')->insertGetId([
            'seller_id' => $sellerId,
            'f_name' => 'Zqxrider',
            'l_name' => 'Probe',
            'phone' => '019'.random_int(10000000, 99999999),
            'email' => 'zqxrider-'.uniqid().'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->indexAdvancedSearchRecord(modelClass: DeliveryMan::class, id: $id);

        return DeliveryMan::query()->findOrFail($id);
    }

    private function createDeliveryManReview(DeliveryMan $deliveryMan, int $status = 1): int
    {
        $customerId = (int) $this->requireFixture(DB::table('users')->where('id', '>', 0)->value('id'), 'customer');
        $reviewId = DB::table('reviews')->insertGetId([
            'product_id' => null,
            'delivery_man_id' => $deliveryMan->id,
            'customer_id' => $customerId,
            'comment' => self::PROBE.' late but polite',
            'rating' => 4,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->indexAdvancedSearchRecord(modelClass: Review::class, id: $reviewId);

        return $reviewId;
    }

    private function reviewRecord(int $reviewId): ?object
    {
        return DB::table('advanced_search_records')->where('record_type', self::PRODUCT_REVIEW_TYPE)->where('record_id', $reviewId)->first();
    }

    private function search(Seller $seller): TestResponse
    {
        return $this->actingAs($seller, 'seller')
            ->withSession(['local' => self::ENGLISH_LOCALE])
            ->getJson(route('vendor.advanced-search', ['keyword' => self::PROBE, 'business_module' => BusinessModule::RETAIL]))
            ->assertOk();
    }

    private function uris(TestResponse $response, string $type): array
    {
        return collect($response->json('result'))->flatten(depth: 1)->where('type', $type)->pluck('uri')->values()->all();
    }

    private function relativeRoute(string $name, array $parameters = []): string
    {
        return ltrim(route($name, $parameters, false), '/');
    }

    private function approvedSellers(int $count): array
    {
        $sellers = Seller::query()
            ->where('status', 'approved')
            ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
            ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
            ->orderBy('id')
            ->limit($count)
            ->get()
            ->all();

        if (count($sellers) < $count) {
            $this->markTestSkipped('Test database has fewer than '.$count.' approved sellers with a vendor shop.');
        }

        return $sellers;
    }
}
