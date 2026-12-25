<?php

namespace Tests\Feature\Providers;

use App\Contracts\BusinessModuleServiceResolver;
use App\Contracts\SitemapUrlProvider;
use App\Contracts\WholesaleConfigurationProvider;
use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Jobs\GenerateSiteMapJob;
use App\Models\Admin;
use App\Services\BusinessModule\NullBusinessModuleServiceResolver;
use App\Services\BusinessModule\NullSitemapUrlProvider;
use App\Services\BusinessModule\NullWholesaleConfigurationProvider;
use App\Services\New\SiteMapService;
use App\Utils\RequestMemo;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Nwidart\Modules\Json;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\TestDatabase;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class WholesaleDisabledCoreSurfacesTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const TESTING_ROOT = __DIR__.'/../../../storage/framework/testing/wholesale-disabled';

    private const STATUSES_FILE = self::TESTING_ROOT.'/modules_statuses.json';

    private const STUB_LAYOUT = 'layouts/admin/app';

    private string $siteMapDirectory;

    private array $siteMapFilesBefore = [];

    public function createApplication(): Application
    {
        RequestMemo::flush();
        $this->useApiTestEnvironment();
        $this->writeStatusesWithWholesaleDisabled();

        $app = require TestDatabase::basePath().'/bootstrap/app.php';

        $this->tolerateModuleFileRedeclarations($app);
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
            $app['config']->set('modules.activators.file.statuses-file', self::STATUSES_FILE);
        });

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        @class_exists(Json::class);
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->siteMapDirectory = storage_path('app/public/'.SiteMapService::STORAGE_DIRECTORY);
        File::ensureDirectoryExists($this->siteMapDirectory);
        $this->siteMapFilesBefore = $this->siteMapEntries();
    }

    protected function tearDown(): void
    {
        File::delete(array_diff($this->siteMapEntries(), $this->siteMapFilesBefore));
        $this->restoreLanguageFiles();
        File::deleteDirectory(self::TESTING_ROOT);

        parent::tearDown();
    }

    public function test_wholesale_is_off_and_core_contracts_fall_back_to_their_null_defaults(): void
    {
        $this->assertFalse(addon_published_status(moduleName: 'Wholesale'));
        $this->assertFalse(Route::has('wholesale.products.index'));
        $this->assertInstanceOf(NullSitemapUrlProvider::class, app(SitemapUrlProvider::class));
        $this->assertInstanceOf(NullBusinessModuleServiceResolver::class, app(BusinessModuleServiceResolver::class));
        $this->assertInstanceOf(NullWholesaleConfigurationProvider::class, app(WholesaleConfigurationProvider::class));
    }

    public function test_sitemap_job_generates_the_retail_sitemap_without_wholesale_urls(): void
    {
        $fileName = app()->call([new GenerateSiteMapJob, 'handle']);

        $contents = File::get($this->siteMapDirectory.'/'.$fileName);

        $this->assertStringContainsString('<loc>'.route('home').'</loc>', $contents);
        $this->assertStringNotContainsString('/wholesale', $contents);
    }

    public function test_admin_review_page_renders_with_only_the_retail_tab(): void
    {
        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        $response = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.people.reviews.list', ['business_module' => BusinessModule::WHOLESALE]))
            ->assertOk()
            ->assertViewHas('activeBusinessModule', BusinessModule::RETAIL);

        $this->assertSame([BusinessModule::RETAIL], array_keys($response->viewData('businessModuleTabs')));
    }

    public function test_v6_config_endpoint_answers_with_a_null_wholesale_section(): void
    {
        $this->getJson('api/v6/config')
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->assertJsonPath('content.wholesale', null)
            ->assertJsonPath('content.modules.wholesale', false);
    }

    private function writeStatusesWithWholesaleDisabled(): void
    {
        $statuses = json_decode((string) file_get_contents(TestDatabase::basePath().'/modules_statuses.json'), true) ?: [];
        $statuses['Wholesale'] = false;

        if (! is_dir(self::TESTING_ROOT)) {
            mkdir(self::TESTING_ROOT, 0755, true);
        }

        file_put_contents(self::STATUSES_FILE, json_encode($statuses, JSON_PRETTY_PRINT));
    }

    private function stubAdminLayout(): void
    {
        $path = self::TESTING_ROOT.'/views/'.self::STUB_LAYOUT.'.blade.php';

        File::ensureDirectoryExists(dirname($path));
        File::put($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::TESTING_ROOT.'/views');
        View::getFinder()->flush();
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }

    private function siteMapEntries(): array
    {
        return File::glob($this->siteMapDirectory.'/{,.}*.{xml,tmp}', GLOB_BRACE) ?: [];
    }
}
