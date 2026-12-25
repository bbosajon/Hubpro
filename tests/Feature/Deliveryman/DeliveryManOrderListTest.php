<?php

namespace Tests\Feature\Deliveryman;

use App\Enums\BusinessModule;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\Seller;
use App\Models\Shop;
use App\Models\User;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Services\OrderService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\InteractsWithWholesaleDeliveryman;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class DeliveryManOrderListTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleDeliveryman;
    use RequiresWholesaleAddon;

    private const RETAIL_URI = 'api/v6/delivery-man/orders';

    private const WHOLESALE_URI = 'api/v6/wholesale/delivery-man/orders';

    private const SHOP_AVAILABILITY_KEYS = ['temporary_close', 'vacation_status', 'vacation_start_date', 'vacation_end_date', 'vacation_duration_type'];

    private const LARGER_LIST_SIZE = 3;

    private int $nextCustomerId = 0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
    }

    public static function businessModules(): array
    {
        return [
            'retail' => [BusinessModule::RETAIL, self::RETAIL_URI],
            'wholesale' => [BusinessModule::WHOLESALE, self::WHOLESALE_URI],
        ];
    }

    #[DataProvider('businessModules')]
    public function test_list_current_and_search_run_the_same_queries_for_one_order_and_for_many(string $businessModule, string $uri): void
    {
        $nameWord = $this->uniqueNameWord();
        $sellers = $this->approvedVendorSellers(count: self::LARGER_LIST_SIZE);
        $singleRider = $this->createDeliveryMan();
        $busyRider = $this->createDeliveryMan();
        $this->createOrderFor(deliveryMan: $singleRider, businessModule: $businessModule, seller: $sellers[0], firstName: $nameWord);

        foreach ($sellers as $seller) {
            $this->createOrderFor(deliveryMan: $busyRider, businessModule: $businessModule, seller: $seller, firstName: $nameWord);
        }

        foreach (['', '/current', '/search?search='.$nameWord] as $path) {
            $this->getJson($uri.$path, $this->deliveryManHeaders($singleRider))->assertOk();

            $singleCount = $this->countQueries(uri: $uri.$path, deliveryMan: $singleRider, expectedRows: 1);
            $busyCount = $this->countQueries(uri: $uri.$path, deliveryMan: $busyRider, expectedRows: self::LARGER_LIST_SIZE);

            $this->assertSame($singleCount, $busyCount, $uri.$path);
        }
    }

    #[DataProvider('businessModules')]
    public function test_the_shop_block_carries_the_closing_and_vacation_flags_of_the_order_module(string $businessModule, string $uri): void
    {
        $seller = $this->approvedVendorSellers(count: 1)[0];
        Shop::query()->where('seller_id', $seller->id)->update([
            'temporary_close' => $businessModule === BusinessModule::RETAIL ? 1 : 0,
            'wholesale_temporary_close' => $businessModule === BusinessModule::WHOLESALE ? 1 : 0,
            'vacation_status' => 1,
            'vacation_duration_type' => 'custom',
            'vacation_start_date' => '2026-12-01 00:00:00',
            'vacation_end_date' => '2026-12-10 00:00:00',
        ]);
        $deliveryMan = $this->createDeliveryMan();
        $order = $this->createOrderFor(deliveryMan: $deliveryMan, businessModule: $businessModule, seller: $seller, firstName: $this->uniqueNameWord());

        foreach (['', '/current', '/'.$order->id] as $path) {
            $content = $this->getJson($uri.$path, $this->deliveryManHeaders($deliveryMan))->assertOk()->json('content.data');
            $shop = ($path === '/'.$order->id ? $content : $content[0])['seller']['shop'];

            foreach (self::SHOP_AVAILABILITY_KEYS as $key) {
                $this->assertArrayHasKey($key, $shop, $path.' '.$key);
            }
            $this->assertTrue($shop['temporary_close'], $path);
            $this->assertTrue($shop['vacation_status'], $path);
            $this->assertSame('custom', $shop['vacation_duration_type'], $path);
            $this->assertStringStartsWith('2026-12-01', (string) $shop['vacation_start_date'], $path);
            $this->assertStringStartsWith('2026-12-10', (string) $shop['vacation_end_date'], $path);
        }
    }

    #[DataProvider('businessModules')]
    public function test_list_search_matches_a_customer_name_word_and_keeps_the_filters(string $businessModule, string $uri): void
    {
        $firstName = $this->uniqueNameWord();
        $lastName = $this->uniqueNameWord();
        $seller = $this->approvedVendorSellers(count: 1)[0];
        $deliveryMan = $this->createDeliveryMan();
        $pending = $this->createOrderFor(deliveryMan: $deliveryMan, businessModule: $businessModule, seller: $seller, firstName: $firstName, lastName: $lastName);
        $paused = $this->createOrderFor(deliveryMan: $deliveryMan, businessModule: $businessModule, seller: $seller, firstName: $firstName, lastName: $lastName, overrides: ['is_pause' => 1]);
        $otherCustomer = $this->createOrderFor(deliveryMan: $deliveryMan, businessModule: $businessModule, seller: $seller, firstName: $this->uniqueNameWord());

        $this->assertEqualsCanonicalizing([$pending->id, $paused->id], $this->listedIds(uri: $uri.'?search='.$firstName, deliveryMan: $deliveryMan));
        $this->assertEqualsCanonicalizing([$pending->id, $paused->id], $this->listedIds(uri: $uri.'?search='.urlencode('nobody '.$lastName), deliveryMan: $deliveryMan));
        $this->assertSame([$paused->id], $this->listedIds(uri: $uri.'?is_pause=1&search='.$firstName, deliveryMan: $deliveryMan));
        $this->assertSame([], $this->listedIds(uri: $uri.'?status='.OrderService::STATUS_DELIVERED.'&search='.$firstName, deliveryMan: $deliveryMan));
        $this->assertSame([$otherCustomer->id], $this->listedIds(uri: $uri.'?search='.$otherCustomer->id, deliveryMan: $deliveryMan));
    }

    #[DataProvider('businessModules')]
    public function test_the_to_deliver_status_lists_pending_confirmed_processing_and_out_for_delivery_orders(string $businessModule, string $uri): void
    {
        $firstName = $this->uniqueNameWord();
        $seller = $this->approvedVendorSellers(count: 1)[0];
        $deliveryMan = $this->createDeliveryMan();
        $toDeliverIds = [];

        foreach ([OrderService::STATUS_PENDING, OrderService::STATUS_CONFIRMED, OrderService::STATUS_PROCESSING, OrderService::STATUS_OUT_FOR_DELIVERY] as $status) {
            $toDeliverIds[] = $this->createOrderFor(deliveryMan: $deliveryMan, businessModule: $businessModule, seller: $seller, firstName: $firstName, overrides: ['order_status' => $status])->id;
        }

        $toDeliverIds[] = $this->createOrderFor(deliveryMan: $deliveryMan, businessModule: $businessModule, seller: $seller, firstName: $firstName, overrides: ['order_status' => OrderService::STATUS_PROCESSING, 'is_pause' => 1])->id;

        foreach ([OrderService::STATUS_DELIVERED, OrderService::STATUS_RETURNED, OrderService::STATUS_CANCELED, OrderService::STATUS_FAILED] as $status) {
            $this->createOrderFor(deliveryMan: $deliveryMan, businessModule: $businessModule, seller: $seller, firstName: $firstName, overrides: ['order_status' => $status]);
        }

        $this->assertEqualsCanonicalizing($toDeliverIds, $this->listedIds(uri: $uri.'?status='.OrderService::STATUS_GROUP_TO_DELIVER, deliveryMan: $deliveryMan));
        $this->assertEqualsCanonicalizing($toDeliverIds, $this->listedIds(uri: $uri.'/current', deliveryMan: $deliveryMan));
        $this->assertCount(1, $this->listedIds(uri: $uri.'?status='.OrderService::STATUS_PENDING, deliveryMan: $deliveryMan));
        $this->assertCount(count($toDeliverIds) + 4, $this->listedIds(uri: $uri, deliveryMan: $deliveryMan));
    }

    #[DataProvider('businessModules')]
    public function test_search_never_matches_a_guest_order_through_a_customer_sharing_its_id(string $businessModule, string $uri): void
    {
        $firstName = $this->uniqueNameWord();
        $seller = $this->approvedVendorSellers(count: 1)[0];
        $deliveryMan = $this->createDeliveryMan();
        $registered = $this->createOrderFor(deliveryMan: $deliveryMan, businessModule: $businessModule, seller: $seller, firstName: $firstName);
        $guest = $this->createDeliverymanOrder(deliveryMan: $deliveryMan, businessModule: $businessModule, overrides: [
            'customer_id' => $registered->customer_id,
            'is_guest' => 1,
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
        ]);

        $this->assertSame([$registered->id], $this->listedIds(uri: $uri.'?search='.$firstName, deliveryMan: $deliveryMan));
        $this->assertSame([$registered->id], $this->listedIds(uri: $uri.'/search?search='.$firstName, deliveryMan: $deliveryMan));

        $guestRow = collect($this->getJson($uri, $this->deliveryManHeaders($deliveryMan))->assertOk()->json('content.data'))->firstWhere('id', $guest->id);
        $this->assertNull($guestRow['customer']);
    }

    #[DataProvider('businessModules')]
    public function test_a_like_wildcard_in_the_search_matches_only_that_literal_character(string $businessModule, string $uri): void
    {
        $firstName = $this->uniqueNameWord();
        $seller = $this->approvedVendorSellers(count: 1)[0];
        $deliveryMan = $this->createDeliveryMan();
        $plain = $this->createOrderFor(deliveryMan: $deliveryMan, businessModule: $businessModule, seller: $seller, firstName: $firstName);
        $percent = $this->createOrderFor(deliveryMan: $deliveryMan, businessModule: $businessModule, seller: $seller, firstName: $this->uniqueNameWord().'%x');
        $underscore = $this->createOrderFor(deliveryMan: $deliveryMan, businessModule: $businessModule, seller: $seller, firstName: $this->uniqueNameWord().'_x');

        foreach (['', '/search'] as $path) {
            $this->assertSame([$percent->id], $this->listedIds(uri: $uri.$path.'?search='.urlencode('%'), deliveryMan: $deliveryMan), $path);
            $this->assertSame([$underscore->id], $this->listedIds(uri: $uri.$path.'?search='.urlencode('_'), deliveryMan: $deliveryMan), $path);
            $this->assertSame([], $this->listedIds(uri: $uri.$path.'?search='.urlencode('%%'), deliveryMan: $deliveryMan), $path);
            $this->assertSame([], $this->listedIds(uri: $uri.$path.'?search='.urlencode('__'), deliveryMan: $deliveryMan), $path);
            $this->assertSame([$plain->id], $this->listedIds(uri: $uri.$path.'?search='.$firstName, deliveryMan: $deliveryMan), $path);
            $this->assertSame([$plain->id], $this->listedIds(uri: $uri.$path.'?search='.$plain->id, deliveryMan: $deliveryMan), $path);
        }
    }

    private function listedIds(string $uri, DeliveryMan $deliveryMan): array
    {
        return array_column($this->getJson($uri, $this->deliveryManHeaders($deliveryMan))->assertOk()->json('content.data'), 'id');
    }

    private function countQueries(string $uri, DeliveryMan $deliveryMan, int $expectedRows): int
    {
        $headers = $this->deliveryManHeaders($deliveryMan);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->getJson($uri, $headers);

        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $response->assertOk();
        $this->assertCount($expectedRows, $response->json('content.data'), $uri);
        $this->assertNotNull($response->json('content.data.0.customer.image_full_url'), $uri);
        $this->assertNotNull($response->json('content.data.0.seller.shop'), $uri);

        return $queryCount;
    }

    private function createOrderFor(
        DeliveryMan $deliveryMan,
        string $businessModule,
        Seller $seller,
        string $firstName,
        string $lastName = 'Listed',
        array $overrides = [],
    ): Order {
        $customer = $this->createCustomer(firstName: $firstName, lastName: $lastName);

        return $this->createDeliverymanOrder(deliveryMan: $deliveryMan, businessModule: $businessModule, overrides: [
            'customer_id' => $customer->id,
            'seller_id' => $seller->id,
            'seller_is' => 'seller',
            'order_status' => OrderService::STATUS_CONFIRMED,
            ...$overrides,
        ]);
    }

    /** @return array<int, Seller> */
    private function approvedVendorSellers(int $count): array
    {
        $sellers = Seller::query()
            ->where('status', 'approved')
            ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
            ->orderBy('id')
            ->limit($count)
            ->get()
            ->all();

        if (count($sellers) < $count) {
            $this->markTestSkipped('Test database has fewer than '.$count.' approved vendors with a shop.');
        }

        return $sellers;
    }

    private function createCustomer(string $firstName, string $lastName): User
    {
        $template = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $customer = $template->replicate();
        $customer->forceFill([
            'id' => $this->nextCustomerId(),
            'name' => $firstName.' '.$lastName,
            'f_name' => $firstName,
            'l_name' => $lastName,
            'email' => Str::lower($firstName).'-'.Str::lower(Str::random(8)).'@example.test',
            'phone' => '01'.random_int(100000000, 999999999),
            'referral_code' => Str::upper(Str::random(10)),
            'image' => 'rider-list-'.Str::lower(Str::random(8)).'.webp',
        ])->save();

        return $customer;
    }

    private function uniqueNameWord(): string
    {
        return 'Rdr'.Str::lower(Str::random(8));
    }

    private function nextCustomerId(): int
    {
        if ($this->nextCustomerId === 0) {
            $this->nextCustomerId = (int) User::query()->max('id') + random_int(100000, 900000);
        }

        return ++$this->nextCustomerId;
    }
}
