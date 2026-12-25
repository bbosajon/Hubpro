<?php

namespace Tests\Feature\Vendor;

use App\Models\Order;
use App\Models\User;
use App\Services\New\CustomerService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorDashboardCustomerCountTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private int $nextOrderId = 0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_the_vendor_customer_count_matches_the_customers_who_ordered_from_that_vendor(): void
    {
        $sellerId = (int) Order::query()->max('seller_id') + random_int(100000, 900000);
        $customerIds = User::query()->where('id', '>', 0)->orderBy('id')->limit(3)->pluck('id')->all();
        $this->requireFixture(count($customerIds) === 3 ? $customerIds : null, 'three customers');
        $this->createOrder(sellerId: $sellerId, customerId: $customerIds[0], isGuest: 0);
        $this->createOrder(sellerId: $sellerId, customerId: $customerIds[0], isGuest: 0);
        $this->createOrder(sellerId: $sellerId, customerId: $customerIds[1], isGuest: 0);
        $this->createOrder(sellerId: $sellerId, customerId: $customerIds[2], isGuest: 1);
        $this->createOrder(sellerId: $sellerId + 1, customerId: $customerIds[2], isGuest: 0);

        DB::enableQueryLog();
        $count = app(CustomerService::class)->count(filters: [CustomerService::FILTER_ORDERED_FROM_SELLER => $sellerId]);
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $expected = User::query()
            ->whereHas('orders', fn (Builder $order) => $order->where(['seller_is' => 'seller', 'seller_id' => $sellerId, 'is_guest' => 0]))
            ->count();

        $this->assertSame(2, $count);
        $this->assertSame($expected, $count);
        $this->assertTrue($queries->contains(fn (string $sql): bool => str_contains($sql, '`id` in (select `customer_id` from `orders`')));
        $this->assertFalse($queries->contains(fn (string $sql): bool => str_contains($sql, 'exists (select * from `orders`')));
    }

    private function createOrder(int $sellerId, int $customerId, int $isGuest): void
    {
        $order = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order')->replicate();
        $order->forceFill([
            'id' => $this->nextOrderId(),
            'seller_is' => 'seller',
            'seller_id' => $sellerId,
            'customer_id' => $customerId,
            'is_guest' => $isGuest,
            'order_group_id' => 'vendor-customer-count-'.Str::lower(Str::random(16)),
        ])->save();
    }

    private function nextOrderId(): int
    {
        if ($this->nextOrderId === 0) {
            $this->nextOrderId = (int) Order::query()->max('id') + random_int(100000, 900000);
        }

        return ++$this->nextOrderId;
    }
}
