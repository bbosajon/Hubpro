<?php

namespace Tests\Feature\Translation;

use App\Enums\BusinessModule;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Translation;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\Language\LanguageDefaultRebaseService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Modules\Blog\app\Models\BlogCategory;
use Modules\Blog\app\Models\BlogTranslation;
use Modules\Blog\app\Services\New\BlogCategoryService;
use Tests\TestCase;

class LocaleUniqueNameTest extends TestCase
{
    use DatabaseTransactions;

    private const OTHER_LOCALE = 'zz';

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->token = uniqid();
    }

    public function test_a_brand_name_used_in_another_language_counts_as_taken_in_that_language_only(): void
    {
        $brand = $this->createBrand(mainName: 'Main brand '.$this->token);
        $this->translate(type: Brand::class, id: $brand->id, key: 'name', locale: self::OTHER_LOCALE, value: 'Shared brand '.$this->token);

        $brandService = app(BrandService::class);

        $this->assertTrue($brandService->isNameTaken(name: 'Shared brand '.$this->token, locale: self::OTHER_LOCALE));
        $this->assertFalse($brandService->isNameTaken(name: 'Shared brand '.$this->token, locale: getSystemDefaultLanguage()));
        $this->assertFalse($brandService->isNameTaken(name: 'Shared brand '.$this->token, locale: self::OTHER_LOCALE, excludeId: $brand->id));
        $this->assertTrue($brandService->isNameTaken(name: 'Main brand '.$this->token, locale: getSystemDefaultLanguage()));
    }

    public function test_a_category_name_is_checked_per_language_within_its_level(): void
    {
        $category = $this->createCategory(mainName: 'Main category '.$this->token);
        $this->translate(type: Category::class, id: $category->id, key: 'name', locale: self::OTHER_LOCALE, value: 'Shared category '.$this->token);

        $categoryService = app(CategoryService::class);

        $this->assertTrue($categoryService->isDuplicateName(name: 'Shared category '.$this->token, position: 0, locale: self::OTHER_LOCALE));
        $this->assertFalse($categoryService->isDuplicateName(name: 'Shared category '.$this->token, position: 1, locale: self::OTHER_LOCALE));
        $this->assertFalse($categoryService->isDuplicateName(name: 'Shared category '.$this->token, position: 0, excludeId: $category->id, locale: self::OTHER_LOCALE));
    }

    public function test_switching_the_default_renames_the_later_duplicate_with_the_new_language_code(): void
    {
        $sharedName = 'Shoes '.$this->token;
        $first = $this->createCategory(mainName: $sharedName);
        $this->translate(type: Category::class, id: $first->id, key: 'name', locale: self::OTHER_LOCALE, value: $sharedName);
        $second = $this->createCategory(mainName: 'Joota '.$this->token);
        $this->translate(type: Category::class, id: $second->id, key: 'name', locale: self::OTHER_LOCALE, value: $sharedName);

        $summary = app(LanguageDefaultRebaseService::class)->rebase(from: getSystemDefaultLanguage(), to: self::OTHER_LOCALE);

        $this->assertSame($sharedName, $first->refresh()->getRawOriginal('name'));
        $this->assertSame($sharedName.'-'.self::OTHER_LOCALE, $second->refresh()->getRawOriginal('name'));
        $this->assertSame($sharedName.'-'.self::OTHER_LOCALE, $this->translationValue(type: Category::class, id: $second->id, locale: self::OTHER_LOCALE));
        $this->assertGreaterThanOrEqual(1, $summary[Category::class]['renamed']);

        $secondRun = app(LanguageDefaultRebaseService::class)->rebase(from: getSystemDefaultLanguage(), to: self::OTHER_LOCALE);

        $this->assertSame(0, $secondRun[Category::class]['renamed']);
    }

    public function test_duplicates_in_different_scopes_are_left_alone(): void
    {
        $sharedName = 'Scoped '.$this->token;
        $retail = $this->createCategory(mainName: $sharedName);
        $wholesale = $this->createCategory(mainName: $sharedName, businessModule: BusinessModule::WHOLESALE);
        $this->translate(type: Category::class, id: $retail->id, key: 'name', locale: self::OTHER_LOCALE, value: $sharedName);
        $this->translate(type: Category::class, id: $wholesale->id, key: 'name', locale: self::OTHER_LOCALE, value: $sharedName);

        app(LanguageDefaultRebaseService::class)->rebase(from: getSystemDefaultLanguage(), to: self::OTHER_LOCALE);

        $this->assertSame($sharedName, $retail->refresh()->getRawOriginal('name'));
        $this->assertSame($sharedName, $wholesale->refresh()->getRawOriginal('name'));
    }

    public function test_blog_category_duplicates_no_longer_break_the_unique_name_index(): void
    {
        if (! Schema::hasTable('blog_categories') || ! Schema::hasTable('blog_translations')) {
            $this->markTestSkipped('Blog tables are not installed.');
        }

        $sharedName = 'Blog shared '.$this->token;
        $first = BlogCategory::query()->withoutGlobalScopes()->create(['name' => 'Blog first '.$this->token, 'slug' => 'blog-first-'.$this->token, 'status' => 1]);
        $second = BlogCategory::query()->withoutGlobalScopes()->create(['name' => 'Blog second '.$this->token, 'slug' => 'blog-second-'.$this->token, 'status' => 1]);

        foreach ([$first, $second] as $category) {
            BlogTranslation::query()->create(['translation_type' => BlogCategory::class, 'translation_id' => $category->id, 'locale' => self::OTHER_LOCALE, 'key' => 'name', 'value' => $sharedName, 'is_draft' => 0]);
        }

        $this->assertTrue(app(BlogCategoryService::class)->nameExists(name: $sharedName, locale: self::OTHER_LOCALE));

        app(LanguageDefaultRebaseService::class)->rebase(from: getSystemDefaultLanguage(), to: self::OTHER_LOCALE);

        $this->assertSame($sharedName, $first->refresh()->getRawOriginal('name'));
        $this->assertSame($sharedName.'-'.self::OTHER_LOCALE, $second->refresh()->getRawOriginal('name'));
    }

    public function test_blog_categories_that_swap_names_switch_the_default_without_breaking_the_unique_name_index(): void
    {
        if (! Schema::hasTable('blog_categories') || ! Schema::hasTable('blog_translations')) {
            $this->markTestSkipped('Blog tables are not installed.');
        }

        $firstName = 'Blog swap first '.$this->token;
        $secondName = 'Blog swap second '.$this->token;
        $first = BlogCategory::query()->withoutGlobalScopes()->create(['name' => $firstName, 'slug' => 'blog-swap-first-'.$this->token, 'status' => 1]);
        $second = BlogCategory::query()->withoutGlobalScopes()->create(['name' => $secondName, 'slug' => 'blog-swap-second-'.$this->token, 'status' => 1]);

        foreach ([$first->id => $secondName, $second->id => $firstName] as $id => $swappedName) {
            BlogTranslation::query()->create(['translation_type' => BlogCategory::class, 'translation_id' => $id, 'locale' => self::OTHER_LOCALE, 'key' => 'name', 'value' => $swappedName, 'is_draft' => 0]);
        }

        $summary = app(LanguageDefaultRebaseService::class)->rebase(from: getSystemDefaultLanguage(), to: self::OTHER_LOCALE);

        $this->assertSame($secondName, $first->refresh()->getRawOriginal('name'));
        $this->assertSame($firstName, $second->refresh()->getRawOriginal('name'));
        $this->assertSame(0, $summary[BlogCategory::class]['renamed']);
    }

    public function test_a_blog_category_taking_a_name_another_one_gives_up_switches_the_default(): void
    {
        if (! Schema::hasTable('blog_categories') || ! Schema::hasTable('blog_translations')) {
            $this->markTestSkipped('Blog tables are not installed.');
        }

        $handedOverName = 'Blog handed over '.$this->token;
        $newName = 'Blog new name '.$this->token;
        $taker = BlogCategory::query()->withoutGlobalScopes()->create(['name' => 'Blog taker '.$this->token, 'slug' => 'blog-taker-'.$this->token, 'status' => 1]);
        $giver = BlogCategory::query()->withoutGlobalScopes()->create(['name' => $handedOverName, 'slug' => 'blog-giver-'.$this->token, 'status' => 1]);

        foreach ([$taker->id => $handedOverName, $giver->id => $newName] as $id => $targetName) {
            BlogTranslation::query()->create(['translation_type' => BlogCategory::class, 'translation_id' => $id, 'locale' => self::OTHER_LOCALE, 'key' => 'name', 'value' => $targetName, 'is_draft' => 0]);
        }

        app(LanguageDefaultRebaseService::class)->rebase(from: getSystemDefaultLanguage(), to: self::OTHER_LOCALE);

        $this->assertSame($handedOverName, $taker->refresh()->getRawOriginal('name'));
        $this->assertSame($newName, $giver->refresh()->getRawOriginal('name'));
    }

    private function createBrand(string $mainName): Brand
    {
        return Brand::query()->withoutGlobalScopes()->create([
            'name' => $mainName,
            'slug' => 'brand-'.uniqid(),
            'image' => 'def.png',
            'status' => 1,
            'business_module' => BusinessModule::RETAIL,
        ]);
    }

    private function createCategory(string $mainName, string $businessModule = BusinessModule::RETAIL): Category
    {
        return Category::query()->withoutGlobalScopes()->create([
            'name' => $mainName,
            'slug' => 'category-'.uniqid(),
            'parent_id' => 0,
            'position' => 0,
            'business_module' => $businessModule,
            'home_status' => 0,
        ]);
    }

    private function translate(string $type, int $id, string $key, string $locale, string $value): void
    {
        Translation::query()->create([
            'translationable_type' => $type,
            'translationable_id' => $id,
            'locale' => $locale,
            'key' => $key,
            'value' => $value,
        ]);
    }

    private function translationValue(string $type, int $id, string $locale): ?string
    {
        return Translation::query()
            ->where('translationable_type', $type)
            ->where('translationable_id', $id)
            ->where('locale', $locale)
            ->where('key', 'name')
            ->value('value');
    }
}
