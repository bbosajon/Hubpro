<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Product;
use App\Models\Review;
use App\Models\Seller;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Nwidart\Modules\Json;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class VendorOptionSearchTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const OPTION_LIMIT = 20;

    private const FIXTURE_VENDORS = 25;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/admin-vendor-review-tab-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    protected function setUp(): void
    {
        $this->loadModuleJsonWithoutDeprecationOutput();
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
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

        parent::tearDown();
    }

    public function test_an_empty_search_returns_at_most_twenty_options(): void
    {
        $this->createVendors(token: Str::lower(Str::random(8)), count: self::FIXTURE_VENDORS);

        $response = $this->actingAs($this->admin(), 'admin')->getJson(route('admin.people.vendors.option-search', ['searchValue' => '']));

        $response->assertOk();
        $this->assertCount(self::OPTION_LIMIT, $response->json());
        $this->assertSame(['id', 'text'], array_keys($response->json(0)));
    }

    public function test_a_search_matches_vendor_name_and_shop_name(): void
    {
        $token = Str::lower(Str::random(8));
        $this->createVendors(token: $token, count: 3);

        $response = $this->actingAs($this->admin(), 'admin')->getJson(route('admin.people.vendors.option-search', ['searchValue' => "{$token}shop1"]));

        $response->assertOk();
        $this->assertCount(1, $response->json());
        $this->assertStringContainsString("{$token}shop1", $response->json('0.text'));
        $this->assertStringContainsString("{$token}first1", $response->json('0.text'));
    }

    public function test_a_search_with_no_match_returns_an_empty_list(): void
    {
        $response = $this->actingAs($this->admin(), 'admin')->getJson(route('admin.people.vendors.option-search', ['searchValue' => 'zz'.Str::random(16)]));

        $response->assertOk();
        $this->assertSame([], $response->json());
    }

    public function test_a_guest_cannot_reach_the_lookup(): void
    {
        $response = $this->getJson(route('admin.people.vendors.option-search'));

        $this->assertNotSame(200, $response->getStatusCode());
    }

    public function test_review_tab_search_lists_every_matching_seller_review_without_a_cap(): void
    {
        config(['search.driver' => 'like']);

        $token = Str::lower(Str::random(8));
        $seller = $this->createSeller(token: $token);
        $matching = $this->sellerProduct(seller: $seller, name: "{$token} kettle");
        $other = $this->sellerProduct(seller: $seller, name: "{$token}-other lamp");
        $customer = $this->requireFixture(User::query()->orderBy('id')->first(), 'customer');

        foreach ([$matching, $matching, $other] as $product) {
            Review::query()->forceCreate([
                'product_id' => $product->id,
                'customer_id' => $customer->id,
                'comment' => 'Fine',
                'rating' => 4,
                'status' => 1,
            ]);
        }

        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        $route = route('admin.people.vendors.view.retail', ['id' => $seller->id, 'tab' => 'review']);
        $admin = $this->admin();

        $searched = $this->actingAs($admin, 'admin')->get($route.'?searchValue='.urlencode("{$token} kettle"))->assertOk();
        $emptySearch = $this->actingAs($admin, 'admin')->get($route.'?searchValue=')->assertOk();
        $unsearched = $this->actingAs($admin, 'admin')->get($route)->assertOk();

        $this->assertSame(2, $searched->viewData('reviews')->total());
        $this->assertSame(3, $emptySearch->viewData('reviews')->total());
        $this->assertSame(3, $unsearched->viewData('reviews')->total());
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

    private function createSeller(string $token): Seller
    {
        return Seller::query()->forceCreate([
            'f_name' => "{$token}first",
            'l_name' => "{$token}last",
            'email' => "{$token}.review@example.test",
            'phone' => '8'.random_int(100000000, 999999999),
            'password' => bcrypt('secret'),
            'status' => 'approved',
        ]);
    }

    private function sellerProduct(Seller $seller, string $name): Product
    {
        $template = $this->requireFixture(
            Product::query()->withoutGlobalScopes()->where('added_by', 'seller')->orderBy('id')->first(),
            'seller product',
        );

        $product = $template->replicate();
        $product->user_id = $seller->id;
        $product->name = $name;
        $product->slug = Str::slug($name).'-'.Str::random(6);
        $product->save();

        return $product;
    }

    private function createVendors(string $token, int $count): void
    {
        foreach (range(1, $count) as $index) {
            $seller = Seller::query()->forceCreate([
                'f_name' => "{$token}first{$index}",
                'l_name' => "{$token}last{$index}",
                'email' => "{$token}.{$index}@example.test",
                'phone' => "9{$index}".random_int(10000000, 99999999),
                'password' => bcrypt('secret'),
                'status' => 'approved',
            ]);

            Shop::query()->forceCreate([
                'seller_id' => $seller->id,
                'name' => "{$token}shop{$index}",
                'slug' => "{$token}-shop-{$index}",
                'author_type' => 'vendor',
            ]);
        }
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}
