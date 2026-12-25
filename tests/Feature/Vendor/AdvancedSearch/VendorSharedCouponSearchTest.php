<?php

namespace Tests\Feature\Vendor\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Models\Coupon;
use App\Models\Seller;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\CouponService;
use App\Utils\RequestMemo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\IndexesAdvancedSearchRecords;
use Tests\TestCase;

class VendorSharedCouponSearchTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;

    private const PROBE = 'Zqxsharedcouponprobe';

    private const ENGLISH_LOCALE = 'en';

    private const IN_HOUSE_SELLER_ID = 1;

    private const COUPON_TYPE = 'coupons';

    private const FULLTEXT_MATCH = 'MATCH(shared_text)';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        Config::set('search.driver', 'like');
    }

    public function test_a_vendor_finds_admin_coupons_for_every_vendor_and_for_itself_but_never_for_another_vendor(): void
    {
        [$owner, $otherVendor] = $this->approvedSellers(count: 2);
        $forEveryVendor = $this->createCoupon(addedBy: CouponService::ADDED_BY_ADMIN, sellerId: CouponService::VENDOR_ALL, businessModule: BusinessModule::RETAIL, label: 'every');
        $forOwner = $this->createCoupon(addedBy: CouponService::ADDED_BY_ADMIN, sellerId: $owner->id, businessModule: BusinessModule::RETAIL, label: 'owner');
        $forOtherVendor = $this->createCoupon(addedBy: CouponService::ADDED_BY_ADMIN, sellerId: $otherVendor->id, businessModule: BusinessModule::RETAIL, label: 'other');
        $inHouse = $this->createCoupon(addedBy: CouponService::ADDED_BY_ADMIN, sellerId: null, businessModule: BusinessModule::RETAIL, label: 'house');

        $uris = $this->couponUris(response: $this->search(seller: $owner, businessModule: BusinessModule::RETAIL));

        $this->assertContains($this->adminCouponUri(route: 'vendor.retail.coupon.index', coupon: $forEveryVendor), $uris);
        $this->assertContains($this->adminCouponUri(route: 'vendor.retail.coupon.index', coupon: $forOwner), $uris);
        $this->assertNotContains($this->adminCouponUri(route: 'vendor.retail.coupon.index', coupon: $forOtherVendor), $uris);
        $this->assertNotContains($this->adminCouponUri(route: 'vendor.retail.coupon.index', coupon: $inHouse), $uris);
        $this->assertCount(2, $uris);
    }

    public function test_seller_added_coupons_still_open_their_edit_page_and_stay_private(): void
    {
        [$owner, $otherVendor] = $this->approvedSellers(count: 2);
        $own = $this->createCoupon(addedBy: CouponService::ADDED_BY_SELLER, sellerId: $owner->id, businessModule: BusinessModule::RETAIL, label: 'own');
        $foreign = $this->createCoupon(addedBy: CouponService::ADDED_BY_SELLER, sellerId: $otherVendor->id, businessModule: BusinessModule::RETAIL, label: 'foreign');

        $uris = $this->couponUris(response: $this->search(seller: $owner, businessModule: BusinessModule::RETAIL));

        $this->assertSame([$this->relativeRoute(name: 'vendor.retail.coupon.update', parameters: ['id' => $own->id])], $uris);
        $this->assertNotContains($this->relativeRoute(name: 'vendor.retail.coupon.update', parameters: ['id' => $foreign->id]), $uris);
    }

    public function test_a_wholesale_vendor_finds_the_wholesale_admin_coupons_it_can_see_in_its_coupon_list(): void
    {
        if (! getCheckAddonPublishedStatus(moduleName: 'Wholesale')) {
            $this->markTestSkipped('Wholesale addon is not published.');
        }

        [$owner, $otherVendor] = $this->approvedSellers(count: 2);
        $forEveryVendor = $this->createCoupon(addedBy: CouponService::ADDED_BY_ADMIN, sellerId: CouponService::VENDOR_ALL, businessModule: BusinessModule::WHOLESALE, label: 'every');
        $forOtherVendor = $this->createCoupon(addedBy: CouponService::ADDED_BY_ADMIN, sellerId: $otherVendor->id, businessModule: BusinessModule::WHOLESALE, label: 'other');
        $own = $this->createCoupon(addedBy: CouponService::ADDED_BY_SELLER, sellerId: $owner->id, businessModule: BusinessModule::WHOLESALE, label: 'own');

        $uris = $this->couponUris(response: $this->search(seller: $owner, businessModule: BusinessModule::WHOLESALE));

        $this->assertContains($this->adminCouponUri(route: 'vendor.wholesale.coupon.index', coupon: $forEveryVendor), $uris);
        $this->assertContains($this->relativeRoute(name: 'vendor.wholesale.coupon.update', parameters: ['id' => $own->id]), $uris);
        $this->assertNotContains($this->adminCouponUri(route: 'vendor.wholesale.coupon.index', coupon: $forOtherVendor), $uris);
    }

    public function test_the_index_stores_the_shared_owner_for_admin_coupons_of_every_vendor(): void
    {
        [$owner] = $this->approvedSellers(count: 1);
        $forEveryVendor = $this->createCoupon(addedBy: CouponService::ADDED_BY_ADMIN, sellerId: CouponService::VENDOR_ALL, businessModule: BusinessModule::RETAIL, label: 'every');
        $forOwner = $this->createCoupon(addedBy: CouponService::ADDED_BY_ADMIN, sellerId: $owner->id, businessModule: BusinessModule::RETAIL, label: 'owner');
        $inHouse = $this->createCoupon(addedBy: CouponService::ADDED_BY_ADMIN, sellerId: null, businessModule: BusinessModule::RETAIL, label: 'house');
        $sellerAdded = $this->createCoupon(addedBy: CouponService::ADDED_BY_SELLER, sellerId: $owner->id, businessModule: BusinessModule::RETAIL, label: 'seller');

        $this->assertSame(AdvancedSearchRecordService::SHARED_SELLER_ID, $this->indexedSellerId(coupon: $forEveryVendor));
        $this->assertSame($owner->id, $this->indexedSellerId(coupon: $forOwner));
        $this->assertNull($this->indexedSellerId(coupon: $inHouse));
        $this->assertSame($owner->id, $this->indexedSellerId(coupon: $sellerAdded));
    }

    public function test_a_stale_shared_index_row_can_hide_a_coupon_but_never_leak_one(): void
    {
        [$owner, $otherVendor] = $this->approvedSellers(count: 2);
        $coupon = $this->createCoupon(addedBy: CouponService::ADDED_BY_ADMIN, sellerId: CouponService::VENDOR_ALL, businessModule: BusinessModule::RETAIL, label: 'moved');

        DB::table('coupons')->where('id', $coupon->id)->update(['seller_id' => $otherVendor->id]);

        $this->assertSame(AdvancedSearchRecordService::SHARED_SELLER_ID, $this->indexedSellerId(coupon: $coupon));
        $this->assertSame([], $this->couponUris(response: $this->search(seller: $owner, businessModule: BusinessModule::RETAIL)));
    }

    public function test_the_vendor_contains_step_scans_its_rows_until_the_configured_limit_and_matches_fulltext_above_it(): void
    {
        Config::set('search.driver', 'fulltext');
        [$owner] = $this->approvedSellers(count: 1);
        $this->createCoupon(addedBy: CouponService::ADDED_BY_SELLER, sellerId: $owner->id, businessModule: BusinessModule::RETAIL, label: 'scope');

        Config::set('search.vendor_scan_row_limit', AdvancedSearchRecordService::DEFAULT_VENDOR_SCAN_ROW_LIMIT);
        $scanStatements = $this->captureStatements(callback: fn () => $this->search(seller: $owner, businessModule: BusinessModule::RETAIL));
        Config::set('search.vendor_scan_row_limit', 0);
        $fulltextStatements = $this->captureStatements(callback: fn () => $this->search(seller: $owner, businessModule: BusinessModule::RETAIL));

        $this->assertStringContainsString('scope_rows', implode(' ', $scanStatements));
        $this->assertStringNotContainsString(self::FULLTEXT_MATCH, implode(' ', $scanStatements));
        $this->assertStringContainsString(self::FULLTEXT_MATCH, implode(' ', $fulltextStatements));
    }

    private function search(Seller $seller, string $businessModule): TestResponse
    {
        return $this->actingAs($seller, 'seller')
            ->withSession(['local' => self::ENGLISH_LOCALE])
            ->getJson(route('vendor.advanced-search', ['keyword' => self::PROBE, 'business_module' => $businessModule]))
            ->assertOk();
    }

    private function couponUris(TestResponse $response): array
    {
        return $this->resultItems(response: $response)->where('type', self::COUPON_TYPE)->pluck('uri')->values()->all();
    }

    private function resultItems(TestResponse $response): Collection
    {
        return collect($response->json('result'))->flatten(depth: 1);
    }

    private function adminCouponUri(string $route, Coupon $coupon): string
    {
        return $this->relativeRoute(name: $route, parameters: ['searchValue' => $coupon->code]);
    }

    private function relativeRoute(string $name, array $parameters = []): string
    {
        return ltrim(route($name, $parameters, false), '/');
    }

    private function indexedSellerId(Coupon $coupon): ?int
    {
        $sellerId = DB::table('advanced_search_records')
            ->where('record_type', self::COUPON_TYPE)
            ->where('record_id', $coupon->id)
            ->value('seller_id');

        return $sellerId === null ? null : (int) $sellerId;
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

    private function createCoupon(string $addedBy, ?int $sellerId, string $businessModule, string $label): Coupon
    {
        $id = DB::table('coupons')->insertGetId([
            'added_by' => $addedBy,
            'coupon_bearer' => $addedBy === CouponService::ADDED_BY_SELLER ? CouponService::BEARER_SELLER : CouponService::BEARER_INHOUSE,
            'seller_id' => $sellerId,
            'customer_id' => CouponService::CUSTOMER_ALL,
            'business_module' => $businessModule,
            'coupon_type' => CouponService::TYPE_DISCOUNT_ON_PURCHASE,
            'title' => self::PROBE.' '.$label,
            'code' => Str::upper(Str::random(10)),
            'discount' => 5,
            'discount_type' => CouponService::DISCOUNT_TYPE_AMOUNT,
            'status' => CouponService::STATUS_ACTIVE,
            'start_date' => now()->subDay(),
            'expire_date' => now()->addMonth(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->indexAdvancedSearchRecord(modelClass: Coupon::class, id: $id);

        return Coupon::query()->findOrFail($id);
    }

    private function captureStatements(callable $callback): array
    {
        $statements = [];
        $isCapturing = true;
        DB::listen(function (QueryExecuted $query) use (&$statements, &$isCapturing): void {
            if ($isCapturing && str_contains($query->sql, 'advanced_search_records')) {
                $statements[] = $query->sql;
            }
        });

        $callback();
        $isCapturing = false;

        return $statements;
    }
}
