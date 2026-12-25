<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\View;
use Nwidart\Modules\Json;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class AdminReviewListPaginationTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/admin-review-pagination-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    private const VENDOR_CARD_LIMIT = 20;

    protected function setUp(): void
    {
        $this->loadModuleJsonWithoutDeprecationOutput();
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    private function loadModuleJsonWithoutDeprecationOutput(): void
    {
        @class_exists(Json::class);
    }

    protected function tearDown(): void
    {
        if (is_file(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php')) {
            unlink(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php');
        }

        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_review_list_renders_paged_vendor_cards_and_no_customer_option_list(): void
    {
        $this->customer(firstName: 'Zebulonbystander');

        $response = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.people.reviews.list', ['business_module' => 'retail']))
            ->assertOk()
            ->assertDontSee('Zebulonbystander', false);

        $this->assertLessThanOrEqual(self::VENDOR_CARD_LIMIT + 1, count($response->viewData('shopList')));
        $response->assertViewMissing('customers');
    }

    public function test_selected_customer_filter_renders_only_that_customer(): void
    {
        $selected = $this->customer(firstName: 'Zebuloncustomer');
        $this->customer(firstName: 'Zebulonother');

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.people.reviews.list', ['business_module' => 'retail', 'customer_id' => $selected->id]))
            ->assertOk()
            ->assertSee('Zebuloncustomer', false)
            ->assertDontSee('Zebulonother', false);
    }

    public function test_vendor_search_is_limited_to_one_page(): void
    {
        $response = $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.people.reviews.search-vendor', ['business_module' => 'retail', 'searchValue' => '']))
            ->assertOk();

        $this->assertLessThanOrEqual(self::VENDOR_CARD_LIMIT + 1, $response->json('count'));
    }

    public function test_vendor_cards_ignore_the_review_list_page_and_search_pages_report_more(): void
    {
        $admin = $this->admin();
        $route = route('admin.people.reviews.list', ['business_module' => 'retail']);

        $firstPage = $this->actingAs($admin, 'admin')->get($route)->assertOk()->viewData('shopList');
        $secondReviewPage = $this->actingAs($admin, 'admin')->get($route.'?page=2')->assertOk()->viewData('shopList');

        $this->assertEquals($firstPage->pluck('seller_id')->all(), $secondReviewPage->pluck('seller_id')->all());

        $search = $this->actingAs($admin, 'admin')
            ->getJson(route('admin.people.reviews.search-vendor', ['business_module' => 'retail', 'searchValue' => '', 'page' => 2]))
            ->assertOk();

        $this->assertIsBool($search->json('hasMore'));
        $this->assertLessThanOrEqual(self::VENDOR_CARD_LIMIT, $search->json('count'));
    }

    public function test_customer_search_endpoint_is_server_side_and_bounded(): void
    {
        $this->customer(firstName: 'Zebulonfind');

        $response = $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.people.reviews.customer-list-search', ['business_module' => 'retail', 'searchValue' => 'Zebulonfind']))
            ->assertOk();

        $this->assertStringContainsString('Zebulonfind', $response->getContent());
        $this->assertLessThanOrEqual(DEFAULT_DATA_LIMIT + 1, count($response->json()));
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }

    private function customer(string $firstName): User
    {
        return User::query()->create([
            'f_name' => $firstName,
            'l_name' => 'Customer',
            'phone' => '0190000'.random_int(1000, 9999),
            'email' => 'review-customer-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
        ]);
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
}
