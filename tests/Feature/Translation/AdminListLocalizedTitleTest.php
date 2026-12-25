<?php

namespace Tests\Feature\Translation;

use App\Enums\BusinessModule;
use App\Enums\DealType;
use App\Models\Category;
use App\Models\FlashDeal;
use App\Models\Translation;
use App\Services\New\Analytics\CategoryAnalyticsService;
use App\Services\New\Deal\FlashDealService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AdminListLocalizedTitleTest extends TestCase
{
    use DatabaseTransactions;

    private const DISPLAY_LOCALE = 'zz';

    protected function tearDown(): void
    {
        contentLanguageOverride(code: null, replace: true);

        parent::tearDown();
    }

    public function test_the_flash_deal_list_shows_the_title_in_the_chosen_language_when_translations_are_requested(): void
    {
        $deal = FlashDeal::query()->withoutGlobalScopes()->create([
            'title' => 'Base deal title',
            'start_date' => now()->subDay(),
            'end_date' => now()->addDay(),
            'status' => 0,
            'deal_type' => DealType::FLASH,
        ]);
        $this->translate(type: FlashDeal::class, id: $deal->id, key: 'title', value: 'Localized deal title');

        $titles = $this->inDisplayLocale(fn () => [
            'with_translations' => $this->dealTitle(relations: ['translations'], id: $deal->id),
            'without_translations' => $this->dealTitle(relations: [], id: $deal->id),
        ]);

        $this->assertSame('Localized deal title', $titles['with_translations']);
        $this->assertSame('Base deal title', $titles['without_translations']);
    }

    public function test_analytics_category_names_follow_the_chosen_language(): void
    {
        $category = Category::query()->withoutGlobalScopes()->create([
            'name' => 'Base category name',
            'slug' => 'base-category-name-'.uniqid(),
            'parent_id' => 0,
            'position' => 0,
            'business_module' => BusinessModule::RETAIL,
            'home_status' => 0,
        ]);
        $this->translate(type: Category::class, id: $category->id, key: 'name', value: 'Localized category name');

        $names = $this->inDisplayLocale(fn () => app(CategoryAnalyticsService::class)->getNamesByIds(ids: [$category->id]));

        $this->assertSame('Localized category name', $names[$category->id]);
    }

    private function dealTitle(array $relations, int $id): ?string
    {
        return app(FlashDealService::class)
            ->getList(dataLimit: 'all', relations: $relations, filters: ['id' => $id])
            ->first()
            ?->title;
    }

    private function translate(string $type, int $id, string $key, string $value): void
    {
        Translation::query()->create([
            'translationable_type' => $type,
            'translationable_id' => $id,
            'locale' => self::DISPLAY_LOCALE,
            'key' => $key,
            'value' => $value,
        ]);
    }

    private function inDisplayLocale(callable $callback): mixed
    {
        contentLanguageOverride(code: self::DISPLAY_LOCALE, replace: true);

        try {
            return $callback();
        } finally {
            contentLanguageOverride(code: null, replace: true);
        }
    }
}
