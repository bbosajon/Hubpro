<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\New\CustomerService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DashboardTopCustomersTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const FILTERS = ['is_active' => 1, CustomerService::FILTER_EXCLUDE_WALKING_CUSTOMER => true];

    private float $topAmount;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->topAmount = (float) DB::table('orders')->selectRaw('COALESCE(MAX(total), 0) AS top')
            ->fromSub(DB::table('orders')->selectRaw('SUM(order_amount) AS total')->groupBy('customer_id'), 'spending')
            ->value('top') + 1000000;
    }

    public function test_top_spenders_rank_by_total_order_amount_with_the_order_count(): void
    {
        $second = $this->customer();
        $first = $this->customer();
        $this->order(customerId: $second->id, amount: $this->topAmount + 10);
        $this->order(customerId: $first->id, amount: $this->topAmount);
        $this->order(customerId: $first->id, amount: 50);

        $spenders = app(CustomerService::class)->getTopSpenders(limit: 2, filters: self::FILTERS);

        $this->assertSame([$first->id, $second->id], $spenders->pluck('id')->all());
        $this->assertSame(2, $spenders->first()->orders_count);
        $this->assertEquals($this->topAmount + 50, (float) $spenders->first()->orders_sum_order_amount);
    }

    public function test_inactive_customers_are_skipped_and_ties_go_to_the_newest_customer(): void
    {
        $inactive = $this->customer(isActive: false);
        $older = $this->customer();
        $newer = $this->customer();
        $this->order(customerId: $inactive->id, amount: $this->topAmount + 500);
        $this->order(customerId: $older->id, amount: $this->topAmount);
        $this->order(customerId: $newer->id, amount: $this->topAmount);

        $spenders = app(CustomerService::class)->getTopSpenders(limit: 2, filters: self::FILTERS);

        $this->assertSame([$newer->id, $older->id], $spenders->pluck('id')->all());
    }

    public function test_top_spenders_match_the_order_amount_sorted_customer_list(): void
    {
        $this->order(customerId: $this->customer()->id, amount: $this->topAmount);

        $service = app(CustomerService::class);
        $expected = $service->getList(dataLimit: 'all', withCount: ['orders'], filters: self::FILTERS + [CustomerService::FILTER_LIMIT => 5], sortBy: CustomerService::SORT_ORDER_AMOUNT);
        $spenders = $service->getTopSpenders(limit: 5, filters: self::FILTERS);

        $this->assertSame($expected->pluck('id')->all(), $spenders->pluck('id')->all());
        $this->assertSame($expected->pluck('orders_count')->map(fn ($count) => (int) $count)->all(), $spenders->pluck('orders_count')->all());
    }

    private function customer(bool $isActive = true): User
    {
        return User::query()->create([
            'f_name' => 'Top',
            'l_name' => 'Spender',
            'phone' => '0170'.random_int(1000000, 9999999),
            'email' => 'top-spender-'.Str::lower(Str::random(10)).'@example.com',
            'password' => bcrypt('12345678'),
            'is_active' => $isActive,
        ]);
    }

    private function order(int $customerId, float $amount): void
    {
        DB::table('orders')->insert([
            'customer_id' => $customerId,
            'is_guest' => 0,
            'seller_id' => 1,
            'seller_is' => 'admin',
            'order_status' => 'delivered',
            'payment_status' => 'paid',
            'order_type' => 'default_type',
            'business_module' => 'retail',
            'order_amount' => $amount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
