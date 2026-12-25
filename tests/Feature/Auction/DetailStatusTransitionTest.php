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
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class DetailStatusTransitionTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private array $languageFiles = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function themes(): array
    {
        return ['default' => ['default'], 'theme_aster' => ['theme_aster']];
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function a_live_auction_says_when_it_ends_and_reloads_when_it_closes(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $endTime = now()->addHours(2)->startOfMinute();
        $auction = $this->seedAuction(['start_time' => now()->subHour(), 'end_time' => $endTime]);

        $response = $this->withSession(['local' => 'en'])
            ->get(route('auction.product-details', ['slug' => $auction->slug]));

        $response->assertOk();
        $response->assertSee('Auction Ends at');
        $response->assertSee($endTime->format('d M Y, h:i A'));
        $response->assertDontSee('Auction Expired at');
        $this->assertSecondsUntil(response: $response, transitionAt: $endTime);
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function an_upcoming_auction_reloads_when_bidding_opens(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $startTime = now()->addMinutes(30)->startOfMinute();
        $auction = $this->seedAuction([
            'start_time' => $startTime,
            'end_time' => now()->addDays(2),
            'auction_current_status' => AuctionStatus::UPCOMING,
        ]);

        $response = $this->withSession(['local' => 'en'])
            ->get(route('auction.product-details', ['slug' => $auction->slug]));

        $response->assertOk();
        $response->assertSee('Auction Ends at');
        $response->assertDontSee('Auction Expired at');
        $this->assertSecondsUntil(response: $response, transitionAt: $startTime);
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function an_ended_auction_says_it_expired_and_schedules_no_reload(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $auction = $this->seedAuction([
            'start_time' => now()->subDays(2),
            'end_time' => now()->subHour(),
            'auction_current_status' => AuctionStatus::UNSOLD,
        ]);

        $response = $this->withSession(['local' => 'en'])
            ->get(route('auction.product-details', ['slug' => $auction->slug]));

        $response->assertOk();
        $response->assertSee('Auction Expired at');
        $response->assertDontSee('Auction Ends at');
        $response->assertViewHas('statusTransitionSeconds', null);
        $response->assertDontSee('data-status-transition-in', false);
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function the_owners_profile_view_of_an_upcoming_auction_reloads_when_bidding_opens(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $owner = User::query()->where('is_active', 1)->orderBy('id')->first();

        if ($owner === null) {
            $this->markTestSkipped('The test database needs an active customer.');
        }

        $startTime = now()->addMinutes(45)->startOfMinute();
        $auction = $this->seedAuction([
            'owner_type' => OwnerType::CUSTOMER,
            'owner_id' => $owner->id,
            'start_time' => $startTime,
            'end_time' => now()->addDays(2),
            'auction_current_status' => AuctionStatus::UPCOMING,
        ]);

        $response = $this->actingAs($owner, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('auction.profile-view.product-details', ['slug' => $auction->slug]));

        $response->assertOk();
        $this->assertSecondsUntil(response: $response, transitionAt: $startTime);
    }

    private function assertSecondsUntil(mixed $response, mixed $transitionAt): void
    {
        $response->assertViewHas('statusTransitionSeconds', function (?int $seconds) use ($transitionAt): bool {
            return $seconds !== null && abs($seconds - now()->diffInSeconds($transitionAt)) <= 5;
        });
        $response->assertSee('data-status-transition-in="', false);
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

    private function rememberLanguageFiles(): void
    {
        foreach ([...(glob(base_path('resources/lang/*/{messages,new-messages}.php'), GLOB_BRACE) ?: []), getBaseLanguageMessagesPath()] as $path) {
            $this->languageFiles[$path] = (string) file_get_contents($path);
        }
    }

    private function restoreLanguageFiles(): void
    {
        foreach ($this->languageFiles as $path => $contents) {
            if (is_file($path) && file_get_contents($path) !== $contents) {
                file_put_contents($path, $contents);
            }
        }
    }
}
