<?php

namespace Tests\Feature\Admin;

use App\Enums\SessionKey;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Seller;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AdminAjaxOptionSelectTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/admin-ajax-option-select-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    private const UNSELECTED_FIXTURES = 3;

    private string $token;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->token = Str::lower(Str::random(8));
        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        if (is_file(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php')) {
            unlink(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php');
        }

        parent::tearDown();
    }

    public function test_order_list_pre_renders_only_the_selected_customer_and_vendor(): void
    {
        $customer = $this->createCustomer(index: 0);
        $vendor = $this->createVendor(index: 0);
        $this->createUnselectedFixtures();

        $response = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.retail.orders.list', ['status' => 'all', 'customer_id' => $customer->id, 'seller_id' => $vendor->id]))
            ->assertOk();

        $this->assertSame($customer->id, $response->viewData('selectedCustomer')?->id);
        $this->assertSame($vendor->id, $response->viewData('selectedVendor')?->id);
        $this->assertSelectOptionValues($response, 'id="customer_id_value"', ['all', (string) $customer->id]);
        $this->assertSelectOptionValues($response, 'id="vendor_list"', ['all', (string) $vendor->id]);
        $this->assertFixtureNamesAbsent($response);
        $response->assertSee('data-ajax-url="'.route('admin.retail.orders.customers').'"', false);
        $response->assertSee('data-ajax-url="'.route('admin.retail.orders.vendors').'"', false);
    }

    public function test_order_list_without_filters_pre_renders_no_customer_or_vendor(): void
    {
        $this->createUnselectedFixtures();

        $response = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.retail.orders.list', ['status' => 'all']))
            ->assertOk();

        $this->assertNull($response->viewData('selectedCustomer'));
        $this->assertNull($response->viewData('selectedVendor'));
        $this->assertSelectOptionValues($response, 'id="customer_id_value"', ['all']);
        $this->assertSelectOptionValues($response, 'id="vendor_list"', ['all']);
        $this->assertFixtureNamesAbsent($response);
    }

    public function test_pos_pre_renders_only_walk_in_for_a_walk_in_cart(): void
    {
        $this->createUnselectedFixtures();

        $response = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.retail.pos.index'))
            ->assertOk();

        $this->assertNull($response->viewData('selectedCustomer'));
        $this->assertSame(0, $response->viewData('selectedCustomerId'));
        $this->assertSelectOptionValues($response, 'id="pos-customer-select"', ['0']);
        $this->assertFixtureNamesAbsent($response);
        $response->assertSee('data-ajax-url="'.route('admin.retail.pos.customer-options').'"', false);
    }

    public function test_pos_pre_renders_the_customer_of_the_current_cart(): void
    {
        $customer = $this->createCustomer(index: 0);
        $this->createUnselectedFixtures();

        $response = $this->actingAs($this->admin(), 'admin')
            ->withSession([SessionKey::CURRENT_USER => 'saved-customer-'.$customer->id])
            ->get(route('admin.retail.pos.index'))
            ->assertOk();

        $this->assertSame($customer->id, $response->viewData('selectedCustomer')?->id);
        $this->assertSelectOptionValues($response, 'id="pos-customer-select"', ['0', (string) $customer->id]);
        $this->assertFixtureNamesAbsent($response);
    }

    public function test_pos_customer_lookup_lists_matching_customers_with_their_phone(): void
    {
        $customer = $this->createCustomer(index: 1);

        $options = $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.retail.pos.customer-options', ['searchValue' => $this->token]))
            ->assertOk()
            ->json();

        $this->assertSame([['id' => $customer->id, 'text' => "{$this->token}customer1 Fixture ({$customer->getRawOriginal('phone')})"]], $options);
    }

    public function test_pos_customer_lookup_masks_phones_in_demo_mode(): void
    {
        $customer = $this->createCustomer(index: 1);
        config(['app.mode' => 'demo']);

        $options = $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.retail.pos.customer-options', ['searchValue' => $this->token]))
            ->assertOk()
            ->json();

        $this->assertCount(1, $options);
        $this->assertMatchesRegularExpression('/^'.$this->token.'customer1 Fixture \(\+88017\d{3}XXXXX\)$/', $options[0]['text']);
        $this->assertStringNotContainsString($customer->getRawOriginal('phone'), $options[0]['text']);
    }

    public function test_an_employee_with_pos_access_only_gets_customer_results(): void
    {
        $customer = $this->createCustomer(index: 1);

        $customerIds = array_column($this->actingAs($this->employeeHolding(permissions: ['retail.pos']), 'admin')
            ->getJson(route('admin.retail.pos.customer-options', ['searchValue' => $this->token]))
            ->assertOk()
            ->json(), 'id');

        $this->assertSame([$customer->id], $customerIds);

        $this->actingAs($this->employeeHolding(permissions: ['people.customers']), 'admin')
            ->get(route('admin.retail.pos.customer-options', ['searchValue' => $this->token]))
            ->assertRedirect();
    }

    public function test_an_employee_with_order_access_only_gets_vendor_results(): void
    {
        $vendor = $this->createVendor(index: 1);

        $vendorIds = array_column($this->actingAs($this->employeeHolding(permissions: ['retail.orders']), 'admin')
            ->getJson(route('admin.retail.orders.vendors', ['q' => $this->token]))
            ->assertOk()
            ->json(), 'id');

        $this->assertSame([$vendor->id], $vendorIds);

        $this->actingAs($this->employeeHolding(permissions: ['people.vendors']), 'admin')
            ->get(route('admin.retail.orders.vendors', ['q' => $this->token]))
            ->assertRedirect();
    }

    private function assertSelectOptionValues(TestResponse $response, string $selectAttribute, array $expectedValues): void
    {
        $pattern = '/<select[^>]*'.preg_quote($selectAttribute, '/').'[^>]*>(.*?)<\/select>/s';

        $this->assertSame(1, preg_match($pattern, $response->getContent(), $select), "Select with {$selectAttribute} not rendered");
        preg_match_all('/<option[^>]*value="([^"]*)"/', $select[1], $values);

        $this->assertSame($expectedValues, $values[1]);
    }

    private function assertFixtureNamesAbsent(TestResponse $response): void
    {
        foreach (range(1, self::UNSELECTED_FIXTURES) as $index) {
            $response->assertDontSee("{$this->token}customer{$index}", false);
            $response->assertDontSee("{$this->token}vendor{$index}", false);
        }
    }

    private function createUnselectedFixtures(): void
    {
        foreach (range(1, self::UNSELECTED_FIXTURES) as $index) {
            $this->createCustomer(index: $index);
            $this->createVendor(index: $index);
        }
    }

    private function createCustomer(int $index): User
    {
        return User::query()->forceCreate([
            'f_name' => "{$this->token}customer{$index}",
            'l_name' => 'Fixture',
            'email' => "{$this->token}.customer{$index}@example.test",
            'phone' => '7'.$index.random_int(10000000, 99999999),
            'password' => bcrypt('secret'),
            'is_active' => 1,
        ]);
    }

    private function createVendor(int $index): Seller
    {
        $seller = Seller::query()->forceCreate([
            'f_name' => "{$this->token}vendor{$index}",
            'l_name' => 'Fixture',
            'email' => "{$this->token}.vendor{$index}@example.test",
            'phone' => '6'.$index.random_int(10000000, 99999999),
            'password' => bcrypt('secret'),
            'status' => 'approved',
        ]);

        Shop::query()->forceCreate([
            'seller_id' => $seller->id,
            'name' => "{$this->token}vendor{$index} shop",
            'slug' => "{$this->token}-vendor-shop-{$index}",
            'author_type' => 'vendor',
        ]);

        return $seller;
    }

    private function employeeHolding(array $permissions): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => "{$this->token} pos fixture",
            'status' => 1,
            'module_access' => json_encode(array_values($permissions)),
        ]);

        $employeeId = DB::table('admins')->insertGetId([
            'name' => "{$this->token} pos employee",
            'email' => "{$this->token}.{$roleId}@example.test",
            'password' => bcrypt('secret'),
            'admin_role_id' => $roleId,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail($employeeId)->load('role');
    }

    private function stubAdminLayout(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}
