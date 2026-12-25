<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class OrderListCustomerImageQueryCountTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SELLER_ORDERS_URI = 'api/v6/seller/orders';

    private const ORDER_COUNT = 4;

    private const IN_HOUSE_SELLER_ID = 1;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
    }

    public function test_customer_images_on_an_order_list_load_their_storage_in_one_query(): void
    {
        $seller = $this->approvedSeller();
        $deliveryMan = $this->createDeliveryMan(sellerId: (int) $seller->id);
        $customerIds = [];

        for ($index = 0; $index < self::ORDER_COUNT; $index++) {
            $customer = $this->createCustomer();
            $customerIds[] = $customer->id;
            $this->createOrder(customer: $customer, seller: $seller, deliveryMan: $deliveryMan, minutesAgo: $index);
        }

        $headers = $this->sellerHeaders($seller);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->getJson(self::SELLER_ORDERS_URI.'?limit='.self::ORDER_COUNT, $headers);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertOk();
        $listedCustomerIds = collect($response->json('content.data'))->pluck('customer.id')->all();
        $this->assertEqualsCanonicalizing($customerIds, $listedCustomerIds);
        $this->assertNotNull($response->json('content.data.0.customer.image_full_url'));
        $this->assertSame(1, $this->countStorageQueriesFor(queries: $queries, modelClass: User::class));
        $this->assertSame(1, $this->countStorageQueriesFor(queries: $queries, modelClass: DeliveryMan::class));
    }

    public function test_a_plain_customer_lookup_loads_no_storage(): void
    {
        $customer = $this->createCustomer();

        DB::flushQueryLog();
        DB::enableQueryLog();

        User::query()->find($customer->id);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(0, $this->countStorageQueriesFor(queries: $queries, modelClass: User::class));
    }

    private function countStorageQueriesFor(array $queries, string $modelClass): int
    {
        return count(array_filter(
            $queries,
            fn (array $query): bool => str_contains($query['query'], '`storages`') && in_array($modelClass, $query['bindings'], true),
        ));
    }

    private function createOrder(User $customer, Seller $seller, DeliveryMan $deliveryMan, int $minutesAgo): void
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
            'order_type' => 'default_type',
            'order_group_id' => 'image-query-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_PENDING,
            'delivery_man_id' => $deliveryMan->id,
            'created_at' => now()->addYear()->subMinutes($minutesAgo),
        ])->save();
    }

    private function createCustomer(): User
    {
        $template = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $customer = $template->replicate();
        $customer->forceFill([
            'email' => 'image-query-'.Str::lower(Str::random(12)).'@example.test',
            'phone' => '01'.random_int(100000000, 999999999),
            'referral_code' => Str::upper(Str::random(10)),
            'image' => 'image-query-'.Str::lower(Str::random(8)).'.webp',
        ])->save();

        return $customer;
    }

    private function createDeliveryMan(int $sellerId): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => $sellerId,
            'f_name' => 'Image',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'image-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ])->save();

        return $deliveryMan;
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()
                ->where('status', 'approved')
                ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
                ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
                ->orderBy('id')
                ->first(),
            'approved seller with a vendor shop',
        );
    }
}
