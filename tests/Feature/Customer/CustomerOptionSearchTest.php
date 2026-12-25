<?php

namespace Tests\Feature\Customer;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerOptionSearchTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/customer-option-search-views';

    private const STUB_LAYOUTS = ['layouts/admin/app', 'layouts/vendor/app'];

    private const REFUSED_STATUSES = [301, 302, 303, 307, 401, 403, 404];

    private const OPTION_ROUTES = [
        'admin.people.customer.customer-option-search',
        'admin.retail.coupon.customer-option-search',
        'admin.wholesale.coupon.customer-option-search',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        foreach (self::STUB_LAYOUTS as $layout) {
            if (is_file(self::STUB_VIEW_ROOT.'/'.$layout.'.blade.php')) {
                unlink(self::STUB_VIEW_ROOT.'/'.$layout.'.blade.php');
            }
        }

        parent::tearDown();
    }

    public function test_every_admin_customer_search_finds_a_customer_by_name_and_never_the_walk_in_customer(): void
    {
        $token = Str::lower(Str::random(10));
        $customer = $this->insertCustomer(firstName: 'Option'.$token);
        $admin = $this->admin();

        foreach (self::OPTION_ROUTES as $routeName) {
            $options = $this->actingAs($admin, 'admin')
                ->getJson(route($routeName, ['searchValue' => $token]))
                ->assertOk()
                ->json();

            $this->assertSame([$customer->id], array_column($options, 'id'), $routeName);
            $this->assertStringContainsString('Option'.$token, $options[0]['text']);

            $unfiltered = $this->actingAs($admin, 'admin')->getJson(route($routeName))->assertOk()->json();
            $this->assertLessThanOrEqual(20, count($unfiltered));
            $this->assertNotContains(0, array_column($unfiltered, 'id'));
        }
    }

    public function test_a_guest_a_vendor_and_an_employee_without_access_cannot_search_admin_customers(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->first(), 'approved seller');
        $employee = $this->employeeHolding(permissions: ['retail.catalog']);

        foreach (self::OPTION_ROUTES as $routeName) {
            $this->assertContains($this->get(route($routeName))->getStatusCode(), self::REFUSED_STATUSES, $routeName);
            $this->assertContains($this->actingAs($seller, 'seller')->get(route($routeName))->getStatusCode(), self::REFUSED_STATUSES, $routeName);
            $this->assertContains($this->actingAs($employee, 'admin')->get(route($routeName))->getStatusCode(), self::REFUSED_STATUSES, $routeName);
        }
    }

    public function test_wallet_and_loyalty_reports_preselect_only_the_filtered_customer(): void
    {
        $this->stubLayouts();
        $customer = $this->insertCustomer(firstName: 'Filtered'.Str::random(6));
        $admin = $this->admin();

        foreach (['admin.people.customer.wallet.report', 'admin.people.customer.loyalty.report'] as $routeName) {
            $response = $this->actingAs($admin, 'admin')
                ->withSession(['local' => 'en'])
                ->get(route($routeName, ['customer_id' => $customer->id]))
                ->assertOk();

            $data = $response->original->getData();
            $this->assertArrayNotHasKey('customers', $data);
            $this->assertArrayNotHasKey('sidebarCustomers', $data);
            $this->assertSame($customer->id, $data['selectedCustomer']['id']);
            $response->assertSee('value="'.$customer->id.'" selected', false);
            $response->assertSee(route('admin.people.customer.customer-option-search'), false);
        }
    }

    public function test_coupon_edit_forms_preselect_only_the_saved_customer(): void
    {
        $this->stubLayouts();
        $customer = $this->insertCustomer(firstName: 'Coupon'.Str::random(6));
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->first(), 'approved seller');
        $cases = [
            ['admin', $this->admin(), 'admin.retail.coupon.update', 'admin.retail.coupon.customer-option-search', $this->insertCoupon(customerId: $customer->id, businessModule: 'retail', addedBy: 'admin', sellerId: null)],
            ['admin', $this->admin(), 'admin.wholesale.coupon.update', 'admin.wholesale.coupon.customer-option-search', $this->insertCoupon(customerId: $customer->id, businessModule: 'wholesale', addedBy: 'admin', sellerId: null)],
            ['seller', $seller, 'vendor.retail.coupon.update', 'vendor.customer.list', $this->insertCoupon(customerId: $customer->id, businessModule: 'retail', addedBy: 'seller', sellerId: $seller->id)],
            ['seller', $seller, 'vendor.wholesale.coupon.update', 'vendor.customer.list', $this->insertCoupon(customerId: $customer->id, businessModule: 'wholesale', addedBy: 'seller', sellerId: $seller->id)],
        ];

        foreach ($cases as [$guard, $user, $routeName, $searchRouteName, $couponId]) {
            $response = $this->actingAs($user, $guard)
                ->withSession(['local' => 'en'])
                ->get(route($routeName, ['id' => $couponId]))
                ->assertOk();

            $this->assertArrayNotHasKey('customers', $response->original->getData(), $routeName);
            $this->assertSame($customer->id, $response->original->getData()['selectedCustomer']['id'], $routeName);
            $response->assertSee('value="'.$customer->id.'" selected', false);
            $response->assertSee(route($searchRouteName), false);
        }
    }

    private function insertCustomer(string $firstName): User
    {
        $id = DB::table('users')->insertGetId([
            'f_name' => $firstName,
            'l_name' => 'Fixture',
            'name' => $firstName.' Fixture',
            'email' => Str::lower($firstName).'@example.test',
            'phone' => '+1'.random_int(1000000000, 9999999999),
            'password' => bcrypt('secret'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function insertCoupon(int $customerId, string $businessModule, string $addedBy, ?int $sellerId): int
    {
        return (int) DB::table('coupons')->insertGetId([
            'added_by' => $addedBy,
            'business_module' => $businessModule,
            'coupon_type' => 'discount_on_purchase',
            'coupon_bearer' => $addedBy === 'seller' ? 'seller' : 'inhouse',
            'seller_id' => $sellerId,
            'customer_id' => $customerId,
            'title' => 'Option search coupon',
            'code' => Str::upper(Str::random(8)),
            'start_date' => now()->toDateString(),
            'expire_date' => now()->addMonth()->toDateString(),
            'discount' => 10,
            'discount_type' => 'percentage',
            'status' => 1,
            'limit' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function employeeHolding(array $permissions): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => 'customer option fixture '.uniqid(),
            'status' => 1,
            'module_access' => json_encode(array_values($permissions)),
        ]);

        $employeeId = DB::table('admins')->insertGetId([
            'name' => 'customer option employee',
            'email' => uniqid('co').'@example.test',
            'password' => bcrypt('secret'),
            'admin_role_id' => $roleId,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail($employeeId)->load('role');
    }

    private function stubLayouts(): void
    {
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        foreach (self::STUB_LAYOUTS as $layout) {
            $path = self::STUB_VIEW_ROOT.'/'.$layout.'.blade.php';

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0755, true);
            }

            file_put_contents($path, "@yield('content')@stack('script')");
        }

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}
