<?php

namespace Tests\Feature\Order;

use App\Enums\BusinessModule;
use App\Services\New\OrderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class SellerOrderGuestSearchTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const FIRST_NAME = 'Zqxguestsearchfirst';

    private const LAST_NAME = 'Zqxguestsearchlast';

    private const ALL_ROWS = 'all';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_a_guest_order_never_matches_the_name_of_the_registered_customer_sharing_its_id(): void
    {
        $sellerId = (int) $this->requireFixture(DB::table('sellers')->where('status', 'approved')->value('id'), 'approved seller');
        $customerId = $this->createCustomer();
        $registeredOrderId = $this->createOrder(customerId: $customerId, sellerId: $sellerId, isGuest: false);
        $guestOrderId = $this->createOrder(customerId: $customerId, sellerId: $sellerId, isGuest: true);

        foreach ([self::FIRST_NAME, self::LAST_NAME, self::FIRST_NAME.' '.self::LAST_NAME] as $keyword) {
            $matchedIds = app(OrderService::class)->getSellerOrderList(sellerId: $sellerId, searchValue: $keyword, dataLimit: self::ALL_ROWS)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            $this->assertContains($registeredOrderId, $matchedIds, 'Keyword: '.$keyword);
            $this->assertNotContains($guestOrderId, $matchedIds, 'Keyword: '.$keyword);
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

    private function createOrder(int $customerId, int $sellerId, bool $isGuest): int
    {
        return DB::table('orders')->insertGetId([
            'customer_id' => $customerId,
            'customer_type' => 'customer',
            'is_guest' => (int) $isGuest,
            'seller_is' => OrderService::SELLER_IS_SELLER,
            'seller_id' => $sellerId,
            'business_module' => BusinessModule::RETAIL,
            'order_status' => 'pending',
            'payment_status' => 'unpaid',
            'payment_method' => 'cash_on_delivery',
            'order_amount' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
