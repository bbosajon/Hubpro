<?php

namespace Tests\Feature\Auction;

use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Models\AuctionProduct;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsActiveLanguages;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class VendorProductViewTranslationTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsActiveLanguages;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const LOCALE_NAMES = [
        'en' => 'Vintage clock english name',
        'bn' => 'Vintage clock bengali name',
        'ar' => 'Vintage clock arabic name',
    ];

    private array $languageFiles = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->applyHttpViewSettings();
        $this->activateLanguages(codes: array_keys(self::LOCALE_NAMES));
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_vendor_auction_view_shows_each_language_tab_its_own_name(): void
    {
        $vendor = Seller::query()->where('status', 'approved')->orderBy('id')->firstOrFail();
        $auction = $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $vendor->id]);

        foreach (self::LOCALE_NAMES as $locale => $name) {
            DB::table('translations')->insert([
                'translationable_type' => AuctionProduct::class,
                'translationable_id' => $auction->id,
                'locale' => $locale,
                'key' => 'name',
                'value' => $name,
            ]);
        }

        $response = $this->actingAs($vendor, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.auction.products.view', ['id' => $auction->id]));

        $response->assertOk();

        foreach (self::LOCALE_NAMES as $locale => $name) {
            $response->assertSee($name, false);
        }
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
