<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Services\New\BusinessSettingService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Auction\app\Services\New\BusinessSettingService as AuctionBusinessSettingService;
use Modules\Wholesale\app\Services\HeroSectionService;
use Modules\Wholesale\app\Services\TrustPolicyService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Cache\Concerns\CountsGroupRotations;
use Tests\TestCase;

class PagesAndMediaCacheInvalidationTest extends TestCase
{
    use CountsGroupRotations;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
    }

    public function test_saving_the_wholesale_hero_section_shows_the_new_text_on_the_cached_storefront(): void
    {
        $service = app(HeroSectionService::class);
        $this->saveHeroTitle(service: $service, title: 'First hero title');
        $service->getCachedStorefrontSection(section: HeroSectionService::SECTION_PRODUCTS, locale: 'en');
        $before = $this->groupRotationCounts();

        $this->saveHeroTitle(service: $service, title: 'Second hero title');
        RequestMemo::flush();

        $after = $this->groupRotationCounts();
        $this->assertGreaterThanOrEqual(1, $after[CacheGroup::SETTINGS] - $before[CacheGroup::SETTINGS]);
        $this->assertGreaterThanOrEqual(1, $after[CacheGroup::WHOLESALE] - $before[CacheGroup::WHOLESALE]);
        $this->assertSame('Second hero title', $service->getCachedStorefrontSection(section: HeroSectionService::SECTION_PRODUCTS, locale: 'en')['title']);
    }

    public function test_saving_the_wholesale_trust_policy_shows_the_new_card_title_on_the_cached_storefront(): void
    {
        $service = app(TrustPolicyService::class);
        $this->saveFirstTrustCard(service: $service, title: 'First card title');
        $service->getCachedStorefrontCards();

        $this->saveFirstTrustCard(service: $service, title: 'Second card title');
        RequestMemo::flush();

        $this->assertSame('Second card title', $service->getCachedStorefrontCards()[0]['title']);
    }

    public function test_saving_the_company_reliability_section_shows_the_new_value_on_the_storefront(): void
    {
        $service = app(BusinessSettingService::class);
        $service->updateOrInsert(params: ['type' => 'company_reliability'], data: ['value' => json_encode([['item' => 'delivery_info', 'title' => 'First reliability', 'status' => 1, 'image' => '']])]);
        getWebConfig(name: 'company_reliability');
        RequestMemo::flush();

        $service->updateOrInsert(params: ['type' => 'company_reliability'], data: ['value' => json_encode([['item' => 'delivery_info', 'title' => 'Second reliability', 'status' => 1, 'image' => '']])]);
        RequestMemo::flush();

        $this->assertSame('Second reliability', getWebConfig(name: 'company_reliability')[0]['title']);
    }

    public function test_saving_the_auction_hero_section_shows_the_new_title_on_the_storefront(): void
    {
        $service = app(AuctionBusinessSettingService::class);
        $service->updateHeroSectionSetup(data: ['auction_home_title' => 'First auction title', 'auction_home_subtitle' => 'Subtitle']);
        getWebConfig(name: 'auction_home_page_setup');
        RequestMemo::flush();

        $service->updateHeroSectionSetup(data: ['auction_home_title' => 'Second auction title', 'auction_home_subtitle' => 'Subtitle']);
        RequestMemo::flush();

        $this->assertSame('Second auction title', $service->getHeroSectionSetup()['auctionHomePageSetup']['title']);
        $this->assertSame('Second auction title', getWebConfig(name: 'auction_home_page_setup')['title']);
    }

    private function saveHeroTitle(HeroSectionService $service, string $title): void
    {
        $data = [];

        foreach (HeroSectionService::SECTIONS as $section) {
            $data["{$section}_lang"] = ['en'];
            $data["{$section}_name"] = [$title];
            $data["{$section}_sub_title"] = ['Subtitle'];
            $data["{$section}_trust_section"] = ['Trust'];
        }

        $service->updateSections(data: $data);
    }

    private function saveFirstTrustCard(TrustPolicyService $service, string $title): void
    {
        $data = [];

        foreach (array_keys($service->getCards()) as $key) {
            $data['title_'.($key + 1)] = $key === 0 ? $title : 'Card '.($key + 1);
            $data['status_'.($key + 1)] = 1;
        }

        $service->updateCards(data: $data);
    }
}
