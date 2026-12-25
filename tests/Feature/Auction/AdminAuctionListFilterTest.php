<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Auction\app\Enums\AuctionStatus;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class AdminAuctionListFilterTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const AUCTION_NAME = 'Qzrefund filter probe';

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
    public function no_auction_list_filter_offers_a_refund_due_option(): void
    {
        foreach (['inhouse', 'vendors'] as $type) {
            foreach (['all', AuctionStatus::LIVE, AuctionStatus::DELIVERED] as $status) {
                $html = $this->getListAsAdmin(type: $type, query: ['auction_status' => $status]);

                $this->assertStringNotContainsString('name="refund_due"', $html);
                $this->assertStringNotContainsString('refund_due=', $html);
                $this->assertStringNotContainsString('filterRefundDue', $html);
            }
        }
    }

    #[Test]
    public function a_refund_due_parameter_no_longer_narrows_the_list(): void
    {
        $this->seedAuction(['name' => self::AUCTION_NAME]);

        $html = $this->getListAsAdmin(type: 'inhouse', query: ['auction_status' => 'all', 'searchValue' => self::AUCTION_NAME, 'refund_due' => 1]);

        $this->assertStringContainsString(self::AUCTION_NAME, $html);
    }

    private function getListAsAdmin(string $type, array $query): string
    {
        $admin = Admin::query()->where('admin_role_id', 1)->orderBy('id')->first();

        if ($admin === null) {
            $this->markTestSkipped('The test database has no master admin.');
        }

        $this->applyHttpViewSettings();

        return (string) $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.auction.products.list', ['type' => $type, ...$query]))
            ->assertOk()
            ->getContent();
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
