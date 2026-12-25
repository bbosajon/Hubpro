<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Modules\Auction\app\Enums\AuctionStatus;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\TestCase;

class CanceledAuctionListColumnsTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;

    private array $languageFiles = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function the_canceled_list_has_no_auction_claimer_column_but_keeps_bidding_information(): void
    {
        foreach (['inhouse', 'vendors'] as $type) {
            $html = $this->getListAsAdmin(type: $type, status: AuctionStatus::CANCELED)->getContent();

            $this->assertStringNotContainsString('>Auction Claimer<', $html);
            $this->assertStringContainsString('>Bidding Information<', $html);
        }
    }

    #[Test]
    public function the_delivered_list_still_shows_the_auction_claimer_column(): void
    {
        $html = $this->getListAsAdmin(type: 'vendors', status: AuctionStatus::DELIVERED)->getContent();

        $this->assertStringContainsString('>Auction Claimer<', $html);
    }

    private function getListAsAdmin(string $type, string $status): TestResponse
    {
        $admin = Admin::query()->where('admin_role_id', 1)->orderBy('id')->first();

        if ($admin === null) {
            $this->markTestSkipped('The test database has no master admin.');
        }

        $this->applyHttpViewSettings();

        return $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.auction.products.list', ['type' => $type, 'auction_status' => $status]))
            ->assertOk();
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
