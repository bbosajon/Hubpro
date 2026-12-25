<?php

namespace Tests\Feature\Language;

use App\Services\New\Language\LanguageCodeConversionService;
use App\Services\New\Language\LanguageDefaultRebaseService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Services\HeroSectionService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class LocalizedSettingDefaultLanguageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PRODUCT_HERO_KEY = 'wholesale_product_hero_section';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
    }

    public function test_switching_the_default_language_copies_hero_texts_into_the_new_default(): void
    {
        $this->storeHero(values: [
            'name' => ['bn' => 'বাংলা শিরোনাম'],
            'sub_title' => ['bn' => 'বাংলা উপশিরোনাম', 'en' => 'Existing English subtitle'],
            'trust_section' => ['bn' => 'বাংলা আস্থা'],
        ]);

        app(LanguageDefaultRebaseService::class)->rebase(from: 'bn', to: 'en');

        $stored = $this->storedHero();
        $this->assertSame('বাংলা শিরোনাম', $stored['name']['en']);
        $this->assertSame('Existing English subtitle', $stored['sub_title']['en']);
        $this->assertSame('বাংলা আস্থা', $stored['trust_section']['en']);
        $this->assertSame('বাংলা শিরোনাম', $stored['name']['bn']);
    }

    public function test_the_hero_form_shows_the_previous_default_text_in_an_empty_default_tab(): void
    {
        $this->storeHero(values: [
            'name' => ['bn' => 'বাংলা শিরোনাম', 'en' => ''],
            'sub_title' => ['bn' => 'বাংলা উপশিরোনাম'],
            'trust_section' => ['bn' => 'বাংলা আস্থা'],
        ]);

        $sections = app(HeroSectionService::class)->getEditableSections(defaultLanguage: 'en');

        $this->assertSame('বাংলা শিরোনাম', $sections[HeroSectionService::SECTION_PRODUCTS]['name']['en']);
        $this->assertSame('বাংলা উপশিরোনাম', $sections[HeroSectionService::SECTION_PRODUCTS]['sub_title']['en']);
        $this->assertSame('বাংলা শিরোনাম', $sections[HeroSectionService::SECTION_PRODUCTS]['name']['bn']);
    }

    public function test_hero_texts_saved_under_legacy_country_codes_move_to_the_standard_codes(): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => 'language_code_aliases'], ['value' => json_encode(['sa' => 'ar', 'bd' => 'bn', 'in' => 'hi']), 'updated_at' => now()]);
        $this->storeHero(values: [
            'name' => ['en' => 'English title', 'bd' => 'বাংলা শিরোনাম', 'sa' => 'عنوان'],
            'sub_title' => ['en' => 'English subtitle', 'bd' => 'বাংলা উপশিরোনাম'],
            'trust_section' => ['en' => 'English trust'],
        ]);

        $renamedSettings = app(LanguageCodeConversionService::class)->renameAliasedKeysInLocalizedSettings();

        $stored = $this->storedHero();
        $this->assertGreaterThanOrEqual(1, $renamedSettings);
        $this->assertSame('বাংলা শিরোনাম', $stored['name']['bn']);
        $this->assertSame('عنوان', $stored['name']['ar']);
        $this->assertArrayNotHasKey('bd', $stored['name']);
        $this->assertSame('বাংলা উপশিরোনাম', $stored['sub_title']['bn']);
        $this->assertSame(0, app(LanguageCodeConversionService::class)->renameAliasedKeysInLocalizedSettings());
    }

    private function storeHero(array $values): void
    {
        DB::table('business_settings')->updateOrInsert(
            ['type' => self::PRODUCT_HERO_KEY],
            ['value' => json_encode(['image' => '', ...$values]), 'updated_at' => now()],
        );
    }

    private function storedHero(): array
    {
        return json_decode((string) DB::table('business_settings')->where('type', self::PRODUCT_HERO_KEY)->value('value'), true);
    }
}
