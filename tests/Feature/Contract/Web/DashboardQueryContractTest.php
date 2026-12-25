<?php

namespace Tests\Feature\Contract\Web;

use App\Http\Controllers\Admin\DashboardController as AdminDashboard;
use App\Http\Controllers\Vendor\DashboardController as VendorDashboard;
use App\Models\Seller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\ContractTestCase;

class DashboardQueryContractTest extends ContractTestCase
{
    private function seedDashboard(): int
    {
        $sellerId = DB::table('sellers')->insertGetId([
            'f_name' => 'Dash', 'l_name' => 'Vendor', 'email' => 'dash.vendor@example.test',
            'password' => bcrypt('x'), 'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('seller_wallets')->insert(['seller_id' => $sellerId, 'created_at' => now(), 'updated_at' => now()]);

        $customerIds = array_map(fn (int $number): int => DB::table('users')->insertGetId([
            'f_name' => 'Dash', 'l_name' => "Customer {$number}", 'email' => "dash.customer{$number}@example.test",
            'phone' => "+88017000000{$number}", 'password' => bcrypt('x'), 'created_at' => now(), 'updated_at' => now(),
        ]), [1, 2]);

        foreach (getOrderStatusList() as $i => $status) {
            DB::table('orders')->insert([
                'customer_id' => $customerIds[$i % 2], 'is_guest' => 0, 'seller_id' => $sellerId, 'seller_is' => 'seller',
                'order_status' => $status, 'payment_status' => 'paid', 'order_type' => 'default_type',
                'order_amount' => 100, 'created_at' => '2024-06-01 00:00:00', 'updated_at' => '2024-06-01 00:00:00',
            ]);
            DB::table('order_transactions')->insert([
                'seller_id' => $sellerId, 'seller_is' => 'seller', 'status' => 'disburse',
                'seller_amount' => 50, 'admin_commission' => 10,
                'created_at' => '2024-06-01 00:00:00', 'updated_at' => '2024-06-01 00:00:00',
            ]);
        }

        return $sellerId;
    }

    private function countIndexQueries(object $controller): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $controller->index(Request::create('/', 'GET'), null);
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    }

    #[Test]
    public function vendor_dashboard_query_count(): void
    {
        $sellerId = $this->seedDashboard();

        $otherSellerId = DB::table('sellers')->insertGetId([
            'f_name' => 'Other', 'l_name' => 'Vendor', 'email' => 'other.vendor@example.test',
            'password' => bcrypt('x'), 'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('orders')->insert([
            'customer_id' => 99, 'is_guest' => 0, 'seller_id' => $otherSellerId, 'seller_is' => 'seller',
            'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'default_type',
            'order_amount' => 100, 'created_at' => '2024-06-01 00:00:00', 'updated_at' => '2024-06-01 00:00:00',
        ]);

        $this->actingAs(Seller::find($sellerId), 'seller');
        $controller = app(VendorDashboard::class);

        Cache::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $dashboardData = $controller->index(Request::create('/', 'GET'), null)->getData()['dashboardData'];
        $orderStatus = $dashboardData['orderStatus'];
        $cold = count(DB::getQueryLog());
        DB::disableQueryLog();
        $warm = $this->countIndexQueries($controller);

        fwrite(STDERR, "\n[VENDOR-DASH] cold={$cold}, warm(cache)={$warm}\n");

        $this->assertSame(1, $orderStatus['delivered'], 'Vendor status count leaked another seller\'s order.');
        foreach (getOrderStatusList() as $status) {
            $this->assertSame(1, $orderStatus[$status], "Status {$status} count wrong.");
        }

        $this->assertSame(2, $dashboardData['customers'], 'Vendor customer count is not scoped to this vendor\'s buyers.');

        $this->assertSame(count(getOrderStatusList()), $dashboardData['orders'], 'Vendor order count wrong/leaked.');
        $this->assertSame(0, $dashboardData['products'], 'Vendor product count not scoped.');
        $this->assertLessThanOrEqual($cold, $warm);
    }

    #[Test]
    public function admin_dashboard_query_count(): void
    {
        $this->seedDashboard();
        $controller = app(AdminDashboard::class);

        Cache::flush();
        $cold = $this->countIndexQueries($controller);
        $warm = $this->countIndexQueries($controller);

        fwrite(STDERR, "\n[ADMIN-DASH] cold={$cold}, warm(cache)={$warm}\n");
        $this->assertGreaterThan(0, $cold);
        $this->assertLessThanOrEqual($cold, $warm);
    }
}
