<?php

namespace Tests\Feature\Customer;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\User;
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

class ProfileSummaryCardsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const WALLET_CARD_MARKERS = [
        'default' => 'img/icons/wallet-sm.png',
        'theme_aster' => 'img/icons/profile-icon5.png',
    ];

    private const LOYALTY_CARD_MARKERS = [
        'default' => 'img/icons/coin-success.png',
        'theme_aster' => 'img/icons/profile-icon6.png',
    ];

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

    public function test_the_wallet_and_loyalty_cards_are_hidden_when_their_settings_are_off(): void
    {
        $html = $this->renderProfileOnEveryTheme(walletStatus: 0, loyaltyPointStatus: 0);

        foreach ($html as $theme => $page) {
            $this->assertStringNotContainsString(self::WALLET_CARD_MARKERS[$theme], $page, $theme);
            $this->assertStringNotContainsString(self::LOYALTY_CARD_MARKERS[$theme], $page, $theme);
            $this->assertStringNotContainsString(route('loyalty'), $page, $theme);
        }
    }

    public function test_the_wallet_and_loyalty_cards_show_when_their_settings_are_on(): void
    {
        $html = $this->renderProfileOnEveryTheme(walletStatus: 1, loyaltyPointStatus: 1);

        foreach ($html as $theme => $page) {
            $this->assertStringContainsString(self::WALLET_CARD_MARKERS[$theme], $page, $theme);
            $this->assertStringContainsString(self::LOYALTY_CARD_MARKERS[$theme], $page, $theme);
        }
    }

    public function test_each_card_follows_its_own_setting(): void
    {
        $html = $this->renderProfileOnEveryTheme(walletStatus: 0, loyaltyPointStatus: 1);

        foreach ($html as $theme => $page) {
            $this->assertStringNotContainsString(self::WALLET_CARD_MARKERS[$theme], $page, $theme);
            $this->assertStringContainsString(self::LOYALTY_CARD_MARKERS[$theme], $page, $theme);
        }
    }

    /**
     * @return array<string, string>
     */
    private function renderProfileOnEveryTheme(int $walletStatus, int $loyaltyPointStatus): array
    {
        $this->bootActiveTheme();
        DB::table('business_settings')->updateOrInsert(['type' => 'wallet_status'], ['value' => $walletStatus]);
        DB::table('business_settings')->updateOrInsert(['type' => 'loyalty_point_status'], ['value' => $loyaltyPointStatus]);
        Cache::flush();
        RequestMemo::flush();

        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');

        $response = $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('user-profile'))
            ->assertOk();

        $this->assertSame($walletStatus === 1, $response->viewData('isWalletEnabled'));
        $this->assertSame($loyaltyPointStatus === 1, $response->viewData('isLoyaltyPointEnabled'));

        $html = [];

        foreach (array_keys(self::WALLET_CARD_MARKERS) as $theme) {
            $themeViewNames = $this->useTheme(theme: $theme);
            session(['local' => 'en']);
            RequestMemo::flush();

            $html[$theme] = view($themeViewNames['user_profile'], $response->original->getData())->render();
        }

        return $html;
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
