<?php

namespace Tests\Feature\Storefront;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Category;
use App\Services\Cache\AppCache;
use App\Services\New\CategoryService;
use App\Services\ProductRecommendationService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class HomeCategorySectionsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const DEFAULT_THEME = 'default';

    private const ASTER_THEME = 'theme_aster';

    private const SECTIONS_PER_PAGE = 2;

    private const DESKTOP_SLIDER_PRODUCT_LIMIT = 8;

    private const DEFAULT_SECTION_LINK_PATTERN = '/class="category-product-view-all[^"]*">\s*<a class="text-capitalize view-all-btn-text"\s*href="([^"]+)"/';

    private const ASTER_SECTION_ID_PATTERN = '/data-swiper-navigation-next="#next(\d+)"/';

    private const PRODUCT_ID_PATTERN = '/data-product-id="(\d+)"/';

    private const PAGE_GROUP_MARKER = 'data-home-category-sections-page="';

    private const SKELETON_MARKER = 'data-home-category-skeleton';

    private const SLIDE_ITEMS_PATTERN = '/category-wise-product-slider" data-slide-items="(\d+)">(.*?)<\/div>\s*<\/div>\s*<div class="d-sm-none">/s';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        config(['storefront.home_category_sections_per_page' => self::SECTIONS_PER_PAGE]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[RunInSeparateProcess]
    public function test_home_renders_the_first_page_and_the_endpoint_returns_every_other_section_once_in_order(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);
        $expectedIds = $this->requireSectionCategoryIds(minimum: self::SECTIONS_PER_PAGE + 1);

        $home = $this->get(route('home'))->assertOk();
        $firstPageIds = $this->getViewData($home)['homeCategories']->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $this->assertCount(self::SECTIONS_PER_PAGE, $firstPageIds);
        $this->assertSame($firstPageIds, $this->getRenderedDefaultSectionIds(html: $home->getContent()));
        $this->assertSame(2, $this->getViewData($home)['homeCategorySectionsNextPage']);
        $this->assertStringContainsString('data-home-category-sections-url="'.route('home.category-sections').'"', $home->getContent());
        $this->assertReservesEveryRemainingSection(html: $home->getContent(), sectionCount: count($expectedIds));
        $this->assertSame(
            $this->getExpectedRemainingPages(sectionCount: count($expectedIds)),
            $this->getViewData($home)['homeCategorySectionsRemainingPages'],
        );

        $renderedIds = $firstPageIds;
        $page = 2;
        $lastPage = (int) ceil(count($expectedIds) / self::SECTIONS_PER_PAGE);

        while ($page !== null) {
            $response = $this->getJson(route('home.category-sections', ['page' => $page]))->assertOk();
            $pageIds = $this->getRenderedDefaultSectionIds(html: $response->json('html'));

            $this->assertNotSame([], $pageIds, 'Page '.$page.' rendered no section.');
            $this->assertLessThanOrEqual(self::SECTIONS_PER_PAGE, count($pageIds));
            $this->assertSame($page === $lastPage ? null : $page + 1, $response->json('next_page'));

            $renderedIds = [...$renderedIds, ...$pageIds];
            $page = $response->json('next_page');
        }

        $this->assertSame($expectedIds, $renderedIds);
    }

    #[RunInSeparateProcess]
    public function test_home_hides_the_loader_when_every_section_fits_on_the_first_page(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);
        $expectedIds = $this->requireSectionCategoryIds(minimum: 1);
        config(['storefront.home_category_sections_per_page' => count($expectedIds)]);

        $home = $this->get(route('home'))->assertOk();

        $this->assertNull($this->getViewData($home)['homeCategorySectionsNextPage']);
        $this->assertSame($expectedIds, $this->getRenderedDefaultSectionIds(html: $home->getContent()));
        $this->assertStringNotContainsString('data-home-category-sections-url', $home->getContent());
        $this->assertStringNotContainsString(self::PAGE_GROUP_MARKER, $home->getContent());
        $this->assertStringNotContainsString(self::SKELETON_MARKER, $home->getContent());
    }

    #[RunInSeparateProcess]
    public function test_a_page_past_the_last_section_returns_no_html_and_no_next_page(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);
        $expectedIds = $this->requireSectionCategoryIds(minimum: 1);
        $pastLastPage = (int) ceil(count($expectedIds) / self::SECTIONS_PER_PAGE) + 1;

        foreach ([$pastLastPage, 10000] as $page) {
            $this->getJson(route('home.category-sections', ['page' => $page]))
                ->assertOk()
                ->assertExactJson(['html' => '', 'next_page' => null]);
        }
    }

    public static function invalidPages(): array
    {
        return [
            'zero' => [['page' => 0], 'The selected page is not valid'],
            'negative' => [['page' => -1], 'The selected page is not valid'],
            'text' => [['page' => 'abc'], 'The selected page is not valid'],
            'first page' => [['page' => 1], 'The selected page is not valid'],
            'above the limit' => [['page' => 10001], 'The selected page is not valid'],
            'integer overflow' => [['page' => PHP_INT_MAX], 'The selected page is not valid'],
            'missing' => [[], 'Please select a page'],
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('invalidPages')]
    public function test_an_invalid_page_is_rejected(array $query, string $message): void
    {
        $this->bootTheme(self::DEFAULT_THEME);

        $this->getJson(route('home.category-sections', $query))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.error_code', 'page')
            ->assertJsonPath('errors.0.message', translate($message));
    }

    #[RunInSeparateProcess]
    public function test_theme_aster_renders_the_first_page_and_the_endpoint_through_its_own_partial(): void
    {
        $this->bootTheme(self::ASTER_THEME);
        $expectedIds = $this->requireSectionCategoryIds(minimum: self::SECTIONS_PER_PAGE + 1);

        $home = $this->get(route('home'))->assertOk();
        $firstPageIds = $this->getRenderedAsterSectionIds(html: $home->getContent());

        $this->assertSame(array_slice($expectedIds, 0, self::SECTIONS_PER_PAGE), $firstPageIds);
        $this->assertStringContainsString('data-home-category-sections-url="'.route('home.category-sections').'"', $home->getContent());
        $this->assertReservesEveryRemainingSection(html: $home->getContent(), sectionCount: count($expectedIds));

        $html = $this->getJson(route('home.category-sections', ['page' => 2]))->assertOk()->json('html');

        $this->assertSame(array_slice($expectedIds, self::SECTIONS_PER_PAGE, self::SECTIONS_PER_PAGE), $this->getRenderedAsterSectionIds(html: $html));
        $this->assertStringContainsString('swiper-wrapper', $html);
        $this->assertStringNotContainsString('category-wise-product-slider', $html);
        $this->assertStringContainsString('data-swiper-observe-parents="false"', $html);
        $this->assertStringContainsString('data-swiper-preload-images="false"', $html);
        $this->assertStringNotContainsString(self::SKELETON_MARKER, $html);
    }

    #[RunInSeparateProcess]
    public function test_each_desktop_slider_declares_the_number_of_products_it_holds(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);
        $this->requireSectionCategoryIds(minimum: self::SECTIONS_PER_PAGE + 1);

        $html = $this->get(route('home'))->assertOk()->getContent()
            .$this->getJson(route('home.category-sections', ['page' => 2]))->assertOk()->json('html');

        preg_match_all(self::SLIDE_ITEMS_PATTERN, $html, $sliders, PREG_SET_ORDER);

        $this->assertNotSame([], $sliders);

        foreach ($sliders as [, $slideItems, $slider]) {
            preg_match_all(self::PRODUCT_ID_PATTERN, $slider, $productIds);

            $this->assertSame(count(array_unique($productIds[1])), (int) $slideItems);
            $this->assertLessThanOrEqual(self::DESKTOP_SLIDER_PRODUCT_LIMIT, (int) $slideItems);
        }
    }

    #[RunInSeparateProcess]
    public function test_personalised_reordering_applies_to_the_first_page_and_to_endpoint_pages(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);
        $this->requireSectionCategoryIds(minimum: self::SECTIONS_PER_PAGE + 1);

        $this->app->instance(ProductRecommendationService::class, $this->getIdAscendingRecommendationService());

        $home = $this->get(route('home'))->assertOk();
        $personalisedHtml = $this->getJson(route('home.category-sections', ['page' => 2]))->assertOk()->json('html');

        $this->getViewData($home)['homeCategories']->each(function (Model $category): void {
            $ids = $category['products']->pluck('id')->all();
            $this->assertSame($this->sortAscending(ids: $ids), $ids);
            $this->assertSame($ids, $category->product->pluck('id')->all());
        });

        $personalisedSections = $this->getDesktopProductIdsBySection(html: $personalisedHtml);
        $unorderedSections = collect(app(CategoryService::class)->getHomeSectionPage(page: 2, perPage: self::SECTIONS_PER_PAGE)['product_ids'])
            ->map(fn (array $ids): array => array_slice($ids, 0, self::DESKTOP_SLIDER_PRODUCT_LIMIT))
            ->reject(fn (array $ids): bool => $ids === $this->sortAscending(ids: $ids));

        $this->assertNotSame([], $personalisedSections);

        foreach ($personalisedSections as $ids) {
            $this->assertSame($this->sortAscending(ids: $ids), $ids);
        }

        if ($unorderedSections->isEmpty()) {
            $this->markTestSkipped('Every page-two section is already ordered by ascending id in the test database.');
        }
    }

    #[RunInSeparateProcess]
    public function test_a_category_write_rotates_the_endpoint_output(): void
    {
        $this->bootTheme(self::DEFAULT_THEME);
        $expectedIds = $this->requireSectionCategoryIds(minimum: self::SECTIONS_PER_PAGE + 1);
        $hiddenId = $expectedIds[self::SECTIONS_PER_PAGE];

        $before = $this->getRenderedDefaultSectionIds(html: $this->getJson(route('home.category-sections', ['page' => 2]))->assertOk()->json('html'));
        $this->assertContains($hiddenId, $before);

        $category = Category::query()->withoutGlobalScopes()->findOrFail($hiddenId);
        $category->home_status = 0;
        $category->save();

        $this->getJson(route('home.category-sections', ['page' => 2]))->assertOk();
        $after = $this->getRenderedDefaultSectionIds(html: $this->getJson(route('home.category-sections', ['page' => 2]))->assertOk()->json('html'));

        $this->assertNotContains($hiddenId, $after);
        $this->assertSame(array_slice(array_values(array_diff($expectedIds, [$hiddenId])), self::SECTIONS_PER_PAGE, self::SECTIONS_PER_PAGE), $after);
    }

    private function assertReservesEveryRemainingSection(string $html, int $sectionCount): void
    {
        $groups = array_slice(explode(self::PAGE_GROUP_MARKER, $html), 1);
        $reserved = [];

        foreach ($groups as $group) {
            [$page, $markup] = explode('"', $group, 2);
            $groupMarkup = explode(self::PAGE_GROUP_MARKER, explode('data-home-category-sections-retry', $markup, 2)[0], 2)[0];
            $reserved[(int) $page] = substr_count($groupMarkup, self::SKELETON_MARKER);
        }

        $this->assertSame($this->getExpectedRemainingPages(sectionCount: $sectionCount), $reserved);
        $this->assertSame($sectionCount - self::SECTIONS_PER_PAGE, array_sum($reserved));
    }

    /** @return array<int, int> */
    private function getExpectedRemainingPages(int $sectionCount): array
    {
        $pages = [];

        for ($page = 2; ($page - 1) * self::SECTIONS_PER_PAGE < $sectionCount; $page++) {
            $pages[$page] = min(self::SECTIONS_PER_PAGE, $sectionCount - ($page - 1) * self::SECTIONS_PER_PAGE);
        }

        return $pages;
    }

    private function getIdAscendingRecommendationService(): ProductRecommendationService
    {
        return new class extends ProductRecommendationService
        {
            public function isActive(): bool
            {
                return true;
            }

            public function prime(array $productIds): void {}

            public function reorder($products)
            {
                return $products instanceof Collection ? $products->sortBy('id')->values() : $products;
            }
        };
    }

    /** @return array<int, int> */
    private function requireSectionCategoryIds(int $minimum): array
    {
        $categoryService = app(CategoryService::class);
        $productIdsByCategory = $categoryService->getCachedHomeCategorySectionIds();
        $ids = $categoryService->getCachedHomeList()
            ->filter(fn (Model $category): bool => ($productIdsByCategory[$category->id] ?? []) !== [])
            ->map(fn (Model $category): int => (int) $category->id)
            ->values()
            ->all();
        AppCache::forgetAll();
        RequestMemo::flush();

        if (count($ids) < $minimum) {
            $this->markTestSkipped('The test database has fewer than '.$minimum.' home categories with active products.');
        }

        return $ids;
    }

    /** @return array<int, int> */
    private function getRenderedDefaultSectionIds(string $html): array
    {
        $idsBySlug = app(CategoryService::class)->getCachedHomeList()
            ->mapWithKeys(fn (Model $category): array => [route('category-products', ['slug' => $category->slug]) => (int) $category->id])
            ->all();

        preg_match_all(self::DEFAULT_SECTION_LINK_PATTERN, $html, $links);

        return array_map(fn (string $link): int => $idsBySlug[html_entity_decode($link)], $links[1]);
    }

    /** @return array<int, int> */
    private function getRenderedAsterSectionIds(string $html): array
    {
        preg_match_all(self::ASTER_SECTION_ID_PATTERN, $html, $matches);

        return array_map('intval', $matches[1]);
    }

    /** @return array<int, array<int, int>> */
    private function getDesktopProductIdsBySection(string $html): array
    {
        return collect(explode('<section', $html))
            ->filter(fn (string $section): bool => str_contains($section, 'category-wise-product-slider'))
            ->map(function (string $section): array {
                preg_match_all(self::PRODUCT_ID_PATTERN, explode('d-sm-none', $section, 2)[0], $matches);

                return array_slice(array_map('intval', $matches[1]), 0, self::DESKTOP_SLIDER_PRODUCT_LIMIT);
            })
            ->values()
            ->all();
    }

    /** @return array<int, int> */
    private function sortAscending(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    /** @return array<string, mixed> */
    private function getViewData(TestResponse $response): array
    {
        return $response->original->getData();
    }

    private function bootTheme(string $theme): void
    {
        $themePath = base_path('resources/themes/'.$theme);

        config(['app.theme' => $theme]);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }
}
