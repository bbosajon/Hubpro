<?php

namespace Tests\Feature\Auction;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\User;
use App\Utils\Helpers;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\View;
use Modules\Auction\app\Enums\OwnerType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class CardCountdownDaysTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const HIDDEN_DAYS_BOX = '/class="time-box[^"]*\bd-none\b[^"]*"[^<]*<span[^>]*class="time days\b/s';

    private const COUNTDOWN_SCRIPTS = [
        'public/assets/front-end/js/auction-common.js',
        'resources/themes/theme_aster/public/assets/js/auction-common.js',
        'resources/themes/theme_aster/public/assets/js/auction.js',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    public static function themes(): array
    {
        return ['default' => ['default'], 'theme_aster' => ['theme_aster']];
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function every_card_countdown_on_the_detail_page_carries_a_hidden_days_box(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $owner = User::query()->where('is_active', 1)->orderBy('id')->first() ?? $this->markTestSkipped('The test database needs an active customer.');
        $viewed = $this->seedAuction(['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $owner->id]);
        $this->seedAuction([
            'owner_type' => OwnerType::CUSTOMER,
            'owner_id' => $owner->id,
            'category_id' => $viewed->category_id,
            'end_time' => now()->addDays(5),
        ]);

        $content = $this->withSession(['local' => 'en'])
            ->get(route('auction.product-details', ['slug' => $viewed->slug]))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression(self::HIDDEN_DAYS_BOX, $content);
        $this->assertSame(substr_count($content, 'class="time hours'), substr_count($content, 'class="time days'));
    }

    #[Test]
    public function every_countdown_script_splits_the_hours_into_days_when_a_days_box_exists(): void
    {
        foreach (self::COUNTDOWN_SCRIPTS as $script) {
            $source = (string) file_get_contents(base_path($script));

            $this->assertStringContainsString('.days', $source, $script);
            $this->assertMatchesRegularExpression('/totalHours\s*%\s*24/', $source, $script);
            $this->assertStringContainsString("'d-none'", str_replace('"', "'", $source), $script);
        }
    }

    private function bootTheme(string $theme): void
    {
        config(['app.theme' => $theme]);

        $themePath = base_path('resources/themes/'.$theme);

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
