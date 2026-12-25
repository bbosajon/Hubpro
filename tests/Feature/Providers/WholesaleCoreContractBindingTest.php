<?php

namespace Tests\Feature\Providers;

use App\Contracts\BusinessModuleServiceResolver;
use App\Contracts\SitemapUrlProvider;
use App\Contracts\WholesaleConfigurationProvider;
use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Services\New\ProductService;
use App\Services\New\ReviewService;
use App\Services\New\SiteMapService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Modules\Wholesale\app\Services\ConfigurationProvider;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Modules\Wholesale\app\Services\ReviewService as WholesaleReviewService;
use Modules\Wholesale\app\Services\ServiceResolver;
use Modules\Wholesale\app\Services\SitemapUrlProvider as WholesaleSitemapUrlProvider;
use Nwidart\Modules\Json;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class WholesaleCoreContractBindingTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/wholesale-contract-binding-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    protected function setUp(): void
    {
        @class_exists(Json::class);
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! addon_published_status(moduleName: 'Wholesale')) {
            $this->markTestSkipped('The Wholesale addon is not published.');
        }

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();
        File::deleteDirectory(self::STUB_VIEW_ROOT);

        parent::tearDown();
    }

    public function test_wholesale_binds_its_implementations_of_the_core_contracts(): void
    {
        $this->assertInstanceOf(WholesaleSitemapUrlProvider::class, app(SitemapUrlProvider::class));
        $this->assertInstanceOf(ServiceResolver::class, app(BusinessModuleServiceResolver::class));
        $this->assertInstanceOf(ConfigurationProvider::class, app(WholesaleConfigurationProvider::class));
    }

    public function test_service_resolver_answers_wholesale_services_only_for_the_wholesale_module(): void
    {
        $resolver = app(BusinessModuleServiceResolver::class);

        $this->assertInstanceOf(WholesaleReviewService::class, $resolver->resolve(businessModule: BusinessModule::WHOLESALE, service: ReviewService::class));
        $this->assertInstanceOf(ProductWholesaleService::class, $resolver->resolve(businessModule: BusinessModule::WHOLESALE, service: ProductService::class));
        $this->assertNull($resolver->resolve(businessModule: BusinessModule::RETAIL, service: ReviewService::class));
        $this->assertNull($resolver->resolve(businessModule: BusinessModule::WHOLESALE, service: SiteMapService::class));
    }

    public function test_sitemap_urls_start_with_the_wholesale_landing_page_when_wholesale_is_available(): void
    {
        $urls = iterator_to_array(app(SitemapUrlProvider::class)->urls(), false);

        if (! businessModuleManager()->isAvailable(BusinessModule::WHOLESALE)) {
            $this->assertSame([], $urls);

            return;
        }

        $this->assertSame(route('wholesale.products.index'), $urls[0]['loc']);
    }

    public function test_configuration_provider_answers_the_wholesale_section(): void
    {
        $configuration = app(WholesaleConfigurationProvider::class)->configuration();

        $this->assertIsArray($configuration);
        $this->assertArrayHasKey('status', $configuration);
        $this->assertArrayHasKey('hero_sections', $configuration);
    }

    public function test_admin_review_page_keeps_the_wholesale_tab(): void
    {
        if (! businessModuleManager()->isAvailableInPanel(BusinessModule::WHOLESALE)) {
            $this->markTestSkipped('Wholesale is not available in the admin panel.');
        }

        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        $response = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.people.reviews.list', ['business_module' => BusinessModule::WHOLESALE]))
            ->assertOk()
            ->assertViewHas('activeBusinessModule', BusinessModule::WHOLESALE);

        $this->assertSame([BusinessModule::RETAIL, BusinessModule::WHOLESALE], array_keys($response->viewData('businessModuleTabs')));
    }

    private function stubAdminLayout(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        File::ensureDirectoryExists(dirname($path));
        File::put($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}
