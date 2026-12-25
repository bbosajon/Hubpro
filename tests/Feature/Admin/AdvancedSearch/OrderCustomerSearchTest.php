<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Order;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\BusinessSettingService;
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

class OrderCustomerSearchTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;

    private const FIRST_NAME = 'Zqxorderfirst';

    private const LAST_NAME = 'Zqxorderlast';

    private const RENAMED_FIRST_NAME = 'Zqxorderrenamed';

    private const PHONE_SUFFIX_LENGTHS = [4, 6];

    private const ORDER_TYPE = 'orders';

    private const SUPER_ADMIN_ID = 1;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ENGLISH_LOCALE = 'en';

    private string $phone;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        config(['search.driver' => 'like']);

        $this->phone = '017'.random_int(10000000, 99999999);
        app(BusinessSettingService::class)->updateOrInsert(
            params: ['type' => BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION],
            data: ['value' => AdvancedSearchRecordService::INDEX_VERSION],
        );
    }

    public function test_an_admin_finds_an_order_by_its_customers_first_name_last_name_full_phone_and_last_digits(): void
    {
        [$owner] = $this->approvedSellers(count: 1);
        $order = $this->createOrder(customer: $this->createCustomer(), seller: $owner);
        $orderUri = $this->relativeRoute(name: 'admin.retail.orders.details', parameters: ['id' => $order->id]);

        foreach ($this->customerKeywords() as $keyword) {
            $this->assertContains($orderUri, $this->orderUris(response: $this->adminSearch(keyword: $keyword)), 'Keyword: '.$keyword);
        }
    }

    public function test_the_owning_vendor_finds_its_order_by_the_customer_and_never_another_vendors_order_of_the_same_customer(): void
    {
        [$owner, $otherVendor] = $this->approvedSellers(count: 2);
        $customer = $this->createCustomer();
        $order = $this->createOrder(customer: $customer, seller: $owner);
        $foreignOrder = $this->createOrder(customer: $customer, seller: $otherVendor);
        $orderUri = $this->relativeRoute(name: 'vendor.retail.orders.details', parameters: ['id' => $order->id]);
        $foreignOrderUri = $this->relativeRoute(name: 'vendor.retail.orders.details', parameters: ['id' => $foreignOrder->id]);

        foreach ($this->customerKeywords() as $keyword) {
            $ownerUris = $this->orderUris(response: $this->vendorSearch(seller: $owner, keyword: $keyword));

            $this->assertContains($orderUri, $ownerUris, 'Keyword: '.$keyword);
            $this->assertNotContains($foreignOrderUri, $ownerUris, 'Keyword: '.$keyword);
            $this->assertNotContains($orderUri, $this->orderUris(response: $this->vendorSearch(seller: $otherVendor, keyword: $keyword)), 'Keyword: '.$keyword);
        }
    }

    public function test_the_customer_phone_gets_the_code_and_reversed_phone_tokens(): void
    {
        [$owner] = $this->approvedSellers(count: 1);
        $order = $this->createOrder(customer: $this->createCustomer(), seller: $owner);
        $searchText = (string) $this->orderRecord(order: $order)?->search_text;

        $this->assertStringContainsString('zzc'.$this->phone, $searchText);
        $this->assertStringContainsString('zzp'.strrev($this->phone), $searchText);
        $this->assertStringContainsString(Str::lower(self::FIRST_NAME.' '.self::LAST_NAME), $searchText);
    }

    public function test_a_guest_order_never_takes_the_name_of_the_registered_customer_sharing_its_id(): void
    {
        [$owner] = $this->approvedSellers(count: 1);
        $customer = $this->createCustomer();
        $guestOrder = $this->createOrder(customer: $customer, seller: $owner, isGuest: true);
        $searchText = (string) $this->orderRecord(order: $guestOrder)?->search_text;

        $this->assertNotSame('', $searchText);
        $this->assertStringNotContainsString(Str::lower(self::FIRST_NAME), $searchText);
        $this->assertStringNotContainsString($this->phone, $searchText);
    }

    public function test_renaming_the_customer_rewrites_the_index_rows_of_their_orders(): void
    {
        [$owner] = $this->approvedSellers(count: 1);
        $customer = $this->createCustomer();
        $order = $this->createOrder(customer: $customer, seller: $owner);
        $orderUri = $this->relativeRoute(name: 'admin.retail.orders.details', parameters: ['id' => $order->id]);

        $customer->update(['f_name' => self::RENAMED_FIRST_NAME]);

        $searchText = (string) $this->orderRecord(order: $order)?->search_text;
        $this->assertStringContainsString(Str::lower(self::RENAMED_FIRST_NAME), $searchText);
        $this->assertStringNotContainsString(Str::lower(self::FIRST_NAME), $searchText);
        $this->assertContains($orderUri, $this->orderUris(response: $this->adminSearch(keyword: self::RENAMED_FIRST_NAME)));
    }

    private function customerKeywords(): array
    {
        return [
            self::FIRST_NAME,
            self::LAST_NAME,
            $this->phone,
            ...array_map(fn (int $length): string => substr($this->phone, -$length), self::PHONE_SUFFIX_LENGTHS),
        ];
    }

    private function createCustomer(): User
    {
        $id = DB::table('users')->insertGetId([
            'f_name' => self::FIRST_NAME,
            'l_name' => self::LAST_NAME,
            'phone' => $this->phone,
            'email' => Str::lower(self::FIRST_NAME).'-'.uniqid().'@example.test',
            'password' => bcrypt(Str::random(16)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function createOrder(User $customer, Seller $seller, bool $isGuest = false): Order
    {
        $id = DB::table('orders')->insertGetId([
            'customer_id' => $customer->id,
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

        return Order::query()->findOrFail($id);
    }

    private function orderRecord(Order $order): ?object
    {
        return DB::table('advanced_search_records')->where('record_type', self::ORDER_TYPE)->where('record_id', $order->id)->first();
    }

    private function adminSearch(string $keyword): TestResponse
    {
        $admin = $this->requireFixture(Admin::query()->find(self::SUPER_ADMIN_ID), 'super admin');

        return $this->actingAs($admin, 'admin')
            ->withSession(['local' => self::ENGLISH_LOCALE])
            ->getJson(route('admin.v2.advanced-search', ['keyword' => $keyword, 'business_module' => BusinessModule::RETAIL, 'type' => self::ORDER_TYPE]))
            ->assertOk();
    }

    private function vendorSearch(Seller $seller, string $keyword): TestResponse
    {
        return $this->actingAs($seller, 'seller')
            ->withSession(['local' => self::ENGLISH_LOCALE])
            ->getJson(route('vendor.advanced-search', ['keyword' => $keyword, 'business_module' => BusinessModule::RETAIL, 'type' => self::ORDER_TYPE]))
            ->assertOk();
    }

    private function orderUris(TestResponse $response): array
    {
        return collect($response->json('result'))->flatten(depth: 1)->where('type', self::ORDER_TYPE)->pluck('uri')->values()->all();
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
