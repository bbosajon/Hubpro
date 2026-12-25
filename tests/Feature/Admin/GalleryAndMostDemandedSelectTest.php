<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\MostDemanded;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class GalleryAndMostDemandedSelectTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/gallery-most-demanded-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        if (is_file(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php')) {
            unlink(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php');
        }

        parent::tearDown();
    }

    public function test_the_gallery_no_longer_loads_a_full_vendor_list(): void
    {
        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        $response = $this->actingAs($this->admin(), 'admin')->get(route('admin.retail.products.product-gallery'));

        $response->assertOk();
        $this->assertArrayNotHasKey('vendors', $response->original->getData());
    }

    public function test_the_product_search_endpoint_returns_at_most_twenty_rows_for_the_select(): void
    {
        $response = $this->actingAs($this->admin(), 'admin')->getJson(route('admin.retail.products.search-all-type-product', [
            'searchValue' => '',
            'all_products_option' => 0,
        ]));

        $response->assertOk();
        $this->assertLessThanOrEqual(20, substr_count($response->json('result'), 'data-id='));
        $this->assertStringNotContainsString('All Products', $response->json('result'));
    }

    public function test_most_demanded_forms_render_without_full_product_lists(): void
    {
        if (theme_root_path() !== 'theme_fashion') {
            $this->markTestSkipped('Most demanded screens require the fashion theme.');
        }

        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $product = $this->requireFixture(Product::query()->orderBy('id')->first(), 'product');
        $entry = MostDemanded::query()->create(['product_id' => $product->id, 'banner' => 'x.png', 'status' => 1]);
        $admin = $this->admin();

        $add = $this->actingAs($admin, 'admin')->get(route('admin.retail.most-demanded.index'))->assertOk();
        $edit = $this->actingAs($admin, 'admin')->get(route('admin.retail.most-demanded.edit', ['id' => $entry->id]))->assertOk();

        $this->assertArrayNotHasKey('products', $add->original->getData());
        $this->assertArrayNotHasKey('products', $edit->original->getData());
        $this->assertSame(1, substr_count($edit->getContent(), 'name="product_id"'));
        $edit->assertSee('value="'.$product->id.'" selected', false);
        $edit->assertSee(route('admin.retail.most-demanded.product-options'), false);
        $add->assertSee(route('admin.retail.most-demanded.product-options'), false);
        $this->assertStringNotContainsString('js-product-search', $add->getContent().$edit->getContent());
        $this->assertSame(1, substr_count($edit->getContent(), '<option value="'.$product->id.'"'));
    }

    public function test_most_demanded_product_options_return_id_and_name_of_active_retail_products(): void
    {
        $response = $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.retail.most-demanded.product-options'))
            ->assertOk();

        $options = $response->json();
        $this->assertNotEmpty($options);
        $this->assertLessThanOrEqual(20, count($options));
        $this->assertSame(['id', 'text'], array_keys($options[0]));
        $this->assertSame(
            [],
            Product::query()->whereIn('id', array_column($options, 'id'))->where('business_module', '!=', 'retail')->pluck('id')->all(),
        );
    }

    public function test_most_demanded_product_options_narrow_by_the_search_term(): void
    {
        $product = $this->requireFixture(
            Product::query()->where('business_module', 'retail')->where('status', 1)->orderBy('id')->first(),
            'product',
        );

        $options = $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.retail.most-demanded.product-options', ['searchValue' => $product->name]))
            ->assertOk()
            ->json();

        foreach ($options as $option) {
            $this->assertStringContainsStringIgnoringCase($product->name, $option['text']);
        }
    }

    public function test_an_employee_with_marketing_access_only_can_pick_most_demanded_products(): void
    {
        $this->actingAs($this->employeeHolding(permissions: ['retail.marketing']), 'admin')
            ->getJson(route('admin.retail.most-demanded.product-options'))
            ->assertOk()
            ->assertJsonStructure([['id', 'text']]);

        $this->actingAs($this->employeeHolding(permissions: ['retail.catalog']), 'admin')
            ->get(route('admin.retail.most-demanded.product-options'))
            ->assertForbidden();
    }

    private function employeeHolding(array $permissions): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => 'most demanded fixture '.uniqid(),
            'status' => 1,
            'module_access' => json_encode(array_values($permissions)),
        ]);

        $employeeId = DB::table('admins')->insertGetId([
            'name' => 'most demanded employee',
            'email' => uniqid('md').'@example.test',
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
