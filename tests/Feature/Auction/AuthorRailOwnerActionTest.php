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

class AuthorRailOwnerActionTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const RAIL_ACTION_QUERY = '?open_';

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
    public function the_owner_sees_no_participate_or_bid_action_on_their_other_auctions(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        [$owner] = $this->customers();
        $viewed = $this->seedOwnedAuction(ownerId: $owner->id);
        $upcoming = $this->seedOwnedAuction(ownerId: $owner->id, overrides: [
            'start_time' => now()->addDay(),
            'end_time' => now()->addDays(2),
            'auction_current_status' => AuctionStatus::UPCOMING,
        ]);
        $live = $this->seedOwnedAuction(ownerId: $owner->id);

        $response = $this->actingAs($owner, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('auction.product-details', ['slug' => $viewed->slug]));

        $response->assertOk()->assertViewHas('isOwner', true);
        $response->assertSee(route('auction.product-details', $upcoming->slug), false);
        $response->assertDontSee(route('auction.product-details', $upcoming->slug).self::RAIL_ACTION_QUERY, false);
        $response->assertDontSee(route('auction.product-details', $live->slug).self::RAIL_ACTION_QUERY, false);
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function another_customer_still_sees_the_participate_action_on_the_authors_auctions(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        [$owner, $visitor] = $this->customers();
        $viewed = $this->seedOwnedAuction(ownerId: $owner->id);
        $live = $this->seedOwnedAuction(ownerId: $owner->id);

        $response = $this->actingAs($visitor, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('auction.product-details', ['slug' => $viewed->slug]));

        $response->assertOk()->assertViewHas('isOwner', false);
        $response->assertSee(route('auction.product-details', $live->slug).self::RAIL_ACTION_QUERY, false);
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

    private function customers(): array
    {
        $customers = User::query()->where('is_active', 1)->orderBy('id')->limit(2)->get();

        if ($customers->count() < 2) {
            $this->markTestSkipped('The test database needs two active customers.');
        }

        return $customers->all();
    }

    private function seedOwnedAuction(int $ownerId, array $overrides = []): object
    {
        return $this->seedAuction([
            'owner_type' => OwnerType::CUSTOMER,
            'owner_id' => $ownerId,
            ...$overrides,
        ]);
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
