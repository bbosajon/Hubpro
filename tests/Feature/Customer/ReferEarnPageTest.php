<?php

namespace Tests\Feature\Customer;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\User;
use App\Services\New\BusinessSettingService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ReferEarnPageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const THEMES = ['default', 'theme_aster'];

    private const REFERRAL_CODE = 'REFTEST42';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_refer_and_earn_page_reads_as_plain_english_on_every_theme(): void
    {
        $this->bootActiveTheme();
        DB::table('business_settings')->updateOrInsert(['type' => BusinessSettingService::REFERRAL_EARNING_STATUS], ['value' => 1]);
        Cache::flush();
        RequestMemo::flush();

        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $customer->forceFill(['referral_code' => self::REFERRAL_CODE])->save();
        $companyName = (string) getWebConfig(name: 'company_name');

        $response = $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('refer-earn'))
            ->assertOk();

        $this->assertSame(
            'Greetings, '.$companyName.' is the best eCommerce platform in the country. New here? Use '.self::REFERRAL_CODE.' as the referral code when you sign up on '.$companyName.'.',
            $response->viewData('referralShareText'),
        );

        foreach (self::THEMES as $theme) {
            $themeViewNames = $this->useTheme(theme: $theme);
            session(['local' => 'en']);
            RequestMemo::flush();

            $html = html_entity_decode(view($themeViewNames['refer_earn'], $response->original->getData())->render());

            $this->assertStringContainsString('How it works?', $html, $theme);
            $this->assertStringContainsString('They register on '.$companyName.' with a special offer', $html, $theme);
            $this->assertStringContainsString('You earn your reward', $html, $theme);
            $this->assertStringContainsString(rawurlencode($response->viewData('referralShareText')), $html, $theme);
            $this->assertStringNotContainsString('How you it works', $html, $theme);
            $this->assertStringNotContainsString('You made your earning', $html, $theme);
        }
    }

    private function bootActiveTheme(): void
    {
        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include base_path('resources/themes/'.config('app.theme').'/file_names.php'));
        }

        $this->app['view']->addLocation(base_path('resources/themes/'.config('app.theme')));

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    /**
     * @return array<string, string>
     */
    private function useTheme(string $theme): array
    {
        $themePath = base_path('resources/themes/'.$theme);

        config(['app.theme' => $theme]);
        $this->app['view']->addLocation($themePath);

        return include $themePath.'/file_names.php';
    }
}
