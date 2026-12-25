<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\Seller;
use App\Services\New\AdvancedSearch\AdvancedSearchService;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\IndexesAdvancedSearchRecords;
use Tests\TestCase;

class GuestOrderTitleTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;

    private const FIRST_NAME = 'Zqxguesttitlefirst';

    private const LAST_NAME = 'Zqxguesttitlelast';

    private const SUPER_ADMIN_ID = 1;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ENGLISH_SESSION = ['local' => 'en'];

    private const ORDER_TYPE = 'orders';

    private const REFUND_TYPE = 'refund_requests';

    private const RETAIL_PREFIX = 'Retail › ';

    private const ORDER_REFUND_SOURCE_TYPES = [self::ORDER_TYPE, self::REFUND_TYPE];

    private const CUSTOMER_TITLE_PATH_PREFIX = 'customer.';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        config(['search.driver' => 'like']);
    }

    public function test_an_admin_finds_a_guest_order_by_its_id_titled_by_the_id_and_never_by_the_user_sharing_its_customer_id(): void
    {
        $seller = $this->approvedSeller();
        $guestOrderId = $this->createOrder(customerId: $this->createCustomer(), seller: $seller, isGuest: true);
        $orderUri = $this->relativeRoute(name: 'admin.retail.orders.details', parameters: ['id' => $guestOrderId]);

        $titles = $this->titlesByUri(response: $this->adminSearch(keyword: (string) $guestOrderId, type: self::ORDER_TYPE), type: self::ORDER_TYPE);

        $this->assertSame(self::RETAIL_PREFIX.'#'.$guestOrderId, $titles[$orderUri] ?? null);
    }

    public function test_the_owning_vendor_finds_a_guest_order_by_its_id_titled_by_the_id(): void
    {
        $seller = $this->approvedSeller();
        $guestOrderId = $this->createOrder(customerId: $this->createCustomer(), seller: $seller, isGuest: true);
        $orderUri = $this->relativeRoute(name: 'vendor.retail.orders.details', parameters: ['id' => $guestOrderId]);

        $titles = $this->titlesByUri(response: $this->vendorSearch(seller: $seller, keyword: (string) $guestOrderId), type: self::ORDER_TYPE);

        $this->assertSame(self::RETAIL_PREFIX.'#'.$guestOrderId, $titles[$orderUri] ?? null);
    }

    public function test_a_registered_order_is_still_titled_by_its_customers_name(): void
    {
        $seller = $this->approvedSeller();
        $orderId = $this->createOrder(customerId: $this->createCustomer(), seller: $seller, isGuest: false);
        $orderUri = $this->relativeRoute(name: 'admin.retail.orders.details', parameters: ['id' => $orderId]);

        $titles = $this->titlesByUri(response: $this->adminSearch(keyword: (string) $orderId, type: self::ORDER_TYPE), type: self::ORDER_TYPE);

        $this->assertSame(self::RETAIL_PREFIX.self::FIRST_NAME.' '.self::LAST_NAME, $titles[$orderUri] ?? null);
    }

    public function test_a_refund_of_a_guest_order_is_titled_by_its_id_and_never_indexes_the_user_sharing_its_customer_id(): void
    {
        $seller = $this->approvedSeller();
        $customerId = $this->createCustomer();
        $refundId = $this->createRefund(orderId: $this->createOrder(customerId: $customerId, seller: $seller, isGuest: true), customerId: $customerId);
        $refundUri = $this->relativeRoute(name: 'admin.retail.refund-section.refund.details', parameters: ['id' => $refundId]);

        $titles = $this->titlesByUri(response: $this->adminSearch(keyword: (string) $refundId, type: self::REFUND_TYPE), type: self::REFUND_TYPE);
        $searchText = (string) DB::table('advanced_search_records')->where('record_type', self::REFUND_TYPE)->where('record_id', $refundId)->value('search_text');

        $this->assertSame(self::RETAIL_PREFIX.'#'.$refundId, $titles[$refundUri] ?? null);
        $this->assertStringNotContainsString(Str::lower(self::FIRST_NAME), $searchText);
    }

    public function test_no_order_or_refund_source_titles_a_row_by_the_raw_customer_relation(): void
    {
        foreach (AdvancedSearchService::PANELS as $panel) {
            foreach (app(AdvancedSearchService::class)->forPanel(panel: $panel)->getSources() as $businessModule => $sources) {
                foreach (array_intersect_key($sources, array_flip(self::ORDER_REFUND_SOURCE_TYPES)) as $type => $source) {
                    foreach ([...$source['title'], ...($source['title_fallback'] ?? []), ...($source['subtitle'] ?? [])] as $path) {
                        $this->assertStringStartsNotWith(self::CUSTOMER_TITLE_PATH_PREFIX, $path, "{$panel} {$businessModule}.{$type}");
                    }
                }
            }
        }
    }

    private function createCustomer(): int
    {
        return DB::table('users')->insertGetId([
            'f_name' => self::FIRST_NAME,
            'l_name' => self::LAST_NAME,
            'phone' => '017'.random_int(10000000, 99999999),
            'email' => Str::lower(self::FIRST_NAME).'-'.uniqid().'@example.test',
            'password' => bcrypt(Str::random(16)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createOrder(int $customerId, Seller $seller, bool $isGuest): int
    {
        $id = DB::table('orders')->insertGetId([
            'customer_id' => $customerId,
            'customer_type' => 'customer',
            'is_guest' => (int) $isGuest,
            'seller_is' => OrderService::SELLER_IS_SELLER,
            'seller_id' => $seller->id,
            'business_module' => BusinessModule::RETAIL,
            'order_status' => 'pending',
            'payment_status' => 'unpaid',
            'payment_method' => 'cash_on_delivery',
            'order_amount' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->indexAdvancedSearchRecord(modelClass: Order::class, id: $id);

        return $id;
    }

    private function createRefund(int $orderId, int $customerId): int
    {
        $id = DB::table('refund_requests')->insertGetId([
            'order_details_id' => 0,
            'customer_id' => $customerId,
            'status' => 'pending',
            'amount' => 10,
            'product_id' => 0,
            'order_id' => $orderId,
            'refund_reason' => 'Zqx refund reason',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->indexAdvancedSearchRecord(modelClass: RefundRequest::class, id: $id);

        return $id;
    }

    private function adminSearch(string $keyword, string $type): TestResponse
    {
        $admin = $this->requireFixture(Admin::query()->find(self::SUPER_ADMIN_ID), 'super admin');

        return $this->actingAs($admin, 'admin')
            ->withSession(self::ENGLISH_SESSION)
            ->getJson(route('admin.v2.advanced-search', ['keyword' => $keyword, 'business_module' => BusinessModule::RETAIL, 'type' => $type]))
            ->assertOk();
    }

    private function vendorSearch(Seller $seller, string $keyword): TestResponse
    {
        return $this->actingAs($seller, 'seller')
            ->withSession(self::ENGLISH_SESSION)
            ->getJson(route('vendor.advanced-search', ['keyword' => $keyword, 'business_module' => BusinessModule::RETAIL, 'type' => self::ORDER_TYPE]))
            ->assertOk();
    }

    private function titlesByUri(TestResponse $response, string $type): array
    {
        return collect($response->json('result'))->flatten(depth: 1)->where('type', $type)->pluck('page_title_value', 'uri')->all();
    }

    private function relativeRoute(string $name, array $parameters = []): string
    {
        return ltrim(route($name, $parameters, false), '/');
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(Seller::query()
            ->where('status', 'approved')
            ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
            ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
            ->orderBy('id')
            ->first(), 'approved seller with a vendor shop');
    }
}
