<?php

namespace Tests\Feature\Admin;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Nwidart\Modules\Json;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class VendorListBusinessModuleFilterTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/admin-vendor-list-module-filter-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    protected function setUp(): void
    {
        @class_exists(Json::class);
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

    public function test_the_filter_button_names_the_selected_business_module(): void
    {
        $response = $this->vendorList(query: ['product_business_module' => BusinessModule::RETAIL]);

        $this->assertSame('Retail', $response->viewData('productBusinessModuleButtonLabel'));
        $this->assertStringContainsString('<span class="fs-12">Retail</span>', $response->getContent());
    }

    public function test_the_filter_button_reads_business_module_without_a_selection(): void
    {
        $response = $this->vendorList(query: []);

        $this->assertSame('Business Module', $response->viewData('productBusinessModuleButtonLabel'));
    }

    public function test_an_unknown_business_module_falls_back_to_the_generic_label(): void
    {
        $response = $this->vendorList(query: ['product_business_module' => 'unknown-module']);

        $this->assertSame('Business Module', $response->viewData('productBusinessModuleButtonLabel'));
    }

    private function vendorList(array $query): TestResponse
    {
        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        $admin = $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');

        return $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.people.vendors.vendor-list', $query))
            ->assertOk();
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
