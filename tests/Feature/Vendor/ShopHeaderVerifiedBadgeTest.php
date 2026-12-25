<?php

namespace Tests\Feature\Vendor;

use App\Enums\WebConfigKey;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class ShopHeaderVerifiedBadgeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const BADGE_MARKUP = 'aria-label="Verified vendor"';

    private const ASTER_SHOP_HEADER = 'resources/themes/theme_aster/theme-views/seller-views/partials/_shop-main-banner-section.blade.php';

    private const ASTER_CHAT_MODAL = 'resources/themes/theme_aster/theme-views/layouts/partials/modal/_chat-with-seller.blade.php';

    private const WHOLESALE_THEME_CSS = 'Modules/Wholesale/module-assets/css/theme-wholesale.css';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();
        RequestMemo::flush();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_aster_in_house_shop_header_shows_the_verified_badge(): void
    {
        $slug = $this->inHouseShopSlug();
        $this->pinBadgeSettings(isInHouseVerified: 1);
        $this->bootAsterTheme();

        $page = $this->withSession(['local' => 'en'])->get(route('vendor-shop', ['slug' => $slug]))->assertOk();

        $this->assertTrue($page->viewData('isShopVerified'));
        $this->assertStringContainsString(self::BADGE_MARKUP, $this->shopHeaderOf(html: $page->getContent()));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_aster_in_house_shop_header_hides_the_badge_while_in_house_verification_is_off(): void
    {
        $slug = $this->inHouseShopSlug();
        $this->pinBadgeSettings(isInHouseVerified: 0);
        $this->bootAsterTheme();

        $page = $this->withSession(['local' => 'en'])->get(route('vendor-shop', ['slug' => $slug]))->assertOk();

        $this->assertStringNotContainsString(self::BADGE_MARKUP, $this->shopHeaderOf(html: $page->getContent()));
    }

    public function test_every_aster_shop_name_heading_and_chat_title_carries_the_badge(): void
    {
        $header = (string) file_get_contents(base_path(self::ASTER_SHOP_HEADER));
        $chatModal = (string) file_get_contents(base_path(self::ASTER_CHAT_MODAL));

        $this->assertSame(2, substr_count($header, "@include('theme-views.partials._verified-badge', ['isVerified' => \$isShopVerified])"));
        $this->assertSame(2, substr_count($chatModal, "@include('theme-views.partials._verified-badge', ['isVerified' => \$isVerified ?? false])"));
    }

    public function test_the_wholesale_shop_banners_follow_the_upload_ratios(): void
    {
        $css = (string) file_get_contents(base_path(self::WHOLESALE_THEME_CSS));

        $this->assertMatchesRegularExpression('/\.wholesale-shop__banner \{\s*aspect-ratio: 4 \/ 1;/', $css);
        $this->assertMatchesRegularExpression('/\.wholesale-shop__bottom-banner \{\s*aspect-ratio: 6 \/ 1;/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.wholesale-shop__bottom-banner img \{[^}]*block-size: auto/', $css);
    }

    private function shopHeaderOf(string $html): string
    {
        $start = strpos($html, 'bg-primary-light p-3');
        $this->assertNotFalse($start, 'The shop header block is missing.');

        return substr($html, $start, 6000);
    }

    private function inHouseShopSlug(): string
    {
        return $this->requireFixture(DB::table('shops')->where('author_type', 'admin')->value('slug'), 'the in-house shop');
    }

    private function pinBadgeSettings(int $isInHouseVerified): void
    {
        $this->pinBusinessSettings(settings: [
            WebConfigKey::VENDOR_VERIFIED_BADGE_STATUS => 1,
            WebConfigKey::IN_HOUSE_SHOP_VERIFIED_BADGE_STATUS => $isInHouseVerified,
        ]);
        Cache::flush();
        RequestMemo::flush();
    }

    private function bootAsterTheme(): void
    {
        $themePath = base_path('resources/themes/theme_aster');

        config(['app.theme' => 'theme_aster']);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }
}
