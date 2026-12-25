<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Blog\app\Models\BlogCategory;
use Modules\Blog\app\Services\New\BlogCategoryService;
use Tests\TestCase;

class BlogCategoryCacheTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        AppCache::forgetGroup(CacheGroup::CONTENT);
    }

    protected function tearDown(): void
    {
        contentLanguageOverride(code: null, replace: true);

        parent::tearDown();
    }

    public function test_sidebar_list_is_served_warm_for_list_and_detail_views_after_the_first_build(): void
    {
        $category = $this->createCategory();
        $service = $this->app->make(BlogCategoryService::class);

        $cold = $service->getCachedSidebarList();

        $this->assertContains($category->id, $cold->pluck('id')->all());

        DB::flushQueryLog();
        DB::enableQueryLog();

        $service->getCachedSidebarList();
        $service->getCachedSidebarList();

        $warmQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $warmQueryCount);
    }

    public function test_a_new_category_appears_in_the_sidebar_after_it_is_saved(): void
    {
        $service = $this->app->make(BlogCategoryService::class);

        $existingIds = $service->getCachedSidebarList()->pluck('id')->all();

        $newCategory = $this->createCategory();

        $this->assertNotContains($newCategory->id, $existingIds);
        $this->assertContains($newCategory->id, $service->getCachedSidebarList()->pluck('id')->all());
    }

    public function test_a_status_toggle_through_the_query_builder_rebuilds_the_sidebar(): void
    {
        $category = $this->createCategory();
        $service = $this->app->make(BlogCategoryService::class);

        $this->assertContains($category->id, $service->getCachedSidebarList()->pluck('id')->all());

        $service->updateStatus(id: $category->id, status: false);

        $this->assertNotContains($category->id, $service->getCachedSidebarList()->pluck('id')->all());
    }

    public function test_the_sidebar_is_cached_per_locale(): void
    {
        $service = $this->app->make(BlogCategoryService::class);

        $service->getCachedSidebarList();

        contentLanguageOverride(code: 'es', replace: true);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $service->getCachedSidebarList();

        $localizedBuildQueryCount = count(array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'blog_categories')));
        DB::disableQueryLog();

        $this->assertGreaterThan(0, $localizedBuildQueryCount);
    }

    private function createCategory(): BlogCategory
    {
        $name = 'Blog category cache '.Str::random(8);

        return BlogCategory::create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(6),
            'status' => 1,
            'click_count' => 0,
        ]);
    }
}
