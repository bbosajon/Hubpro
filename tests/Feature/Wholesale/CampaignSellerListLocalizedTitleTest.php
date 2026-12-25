<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Translation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Wholesale\app\Models\Campaign;
use Modules\Wholesale\app\Services\Campaign\CampaignService;
use Tests\TestCase;

class CampaignSellerListLocalizedTitleTest extends TestCase
{
    use DatabaseTransactions;

    private const DISPLAY_LOCALE = 'zz';

    private const SELLER_ID = 1;

    protected function tearDown(): void
    {
        contentLanguageOverride(code: null, replace: true);

        parent::tearDown();
    }

    public function test_the_vendor_campaign_list_shows_the_title_in_the_chosen_language(): void
    {
        $campaign = $this->createCampaignWithTranslatedTitle();

        contentLanguageOverride(code: self::DISPLAY_LOCALE, replace: true);

        $this->assertSame('Localized campaign title', $this->listedTitle(campaignId: $campaign->id));
    }

    public function test_the_vendor_campaign_list_falls_back_to_the_base_title_without_a_translation_for_the_chosen_language(): void
    {
        $campaign = $this->createCampaignWithTranslatedTitle();

        $this->assertSame('Base campaign title', $this->listedTitle(campaignId: $campaign->id));
    }

    private function createCampaignWithTranslatedTitle(): Campaign
    {
        $campaign = Campaign::query()->create([
            'business_module' => BusinessModule::WHOLESALE,
            'title' => 'Base campaign title',
            'slug' => 'base-campaign-title-'.uniqid(),
            'min_discount' => 1,
            'max_discount' => 10,
            'start_date' => now()->subDay(),
            'end_date' => now()->addDay(),
            'status' => true,
        ]);

        Translation::query()->create([
            'translationable_type' => Campaign::class,
            'translationable_id' => $campaign->id,
            'locale' => self::DISPLAY_LOCALE,
            'key' => 'title',
            'value' => 'Localized campaign title',
        ]);

        return $campaign;
    }

    private function listedTitle(int $campaignId): ?string
    {
        return app(CampaignService::class)
            ->getListForSeller(sellerId: self::SELLER_ID, dataLimit: 'all')
            ->firstWhere('id', $campaignId)
            ?->title;
    }
}
