<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Models\Admin;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Blog\app\Models\Blog;
use Modules\Blog\app\Models\BlogCategory;
use Modules\Blog\app\Services\New\BlogCategoryService;
use Modules\Blog\app\Services\New\BlogService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\IndexesAdvancedSearchRecords;
use Tests\TestCase;

class BlogRecordSearchTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;

    private const PROBE = 'Zqxblogsearchprobe';

    private const SECOND_LOCALE = 'bn';

    private const SECOND_LANGUAGE_CATEGORY = 'জেডকিউবিভাগ';

    private const SECOND_LANGUAGE_TITLE = 'জেডকিউশিরোনাম';

    private const DRAFT_ONLY_WORD = 'zqxdraftonlyword';

    private const SUPER_ADMIN_ID = 1;

    private const ENGLISH_SESSION = ['local' => 'en'];

    private const BLOG_TYPE = 'blogs';

    private const BLOG_CATEGORY_TYPE = 'blog_categories';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! Schema::hasTable('blog_translations')) {
            $this->markTestSkipped('The Blog module tables are not installed.');
        }

        Cache::flush();
        RequestMemo::flush();
        config(['search.driver' => 'like']);
    }

    public function test_a_blog_category_is_found_by_its_name_in_a_second_language(): void
    {
        $categoryId = $this->createCategory(name: self::PROBE.' category');
        $this->insertTranslation(type: BlogCategory::class, id: $categoryId, key: 'name', value: self::SECOND_LANGUAGE_CATEGORY);
        $this->indexAdvancedSearchRecord(modelClass: BlogCategory::class, id: $categoryId);

        $this->assertSame(
            [$this->relativeRoute(name: 'admin.settings.content.blog.view', parameters: ['category_id' => $categoryId])],
            $this->urisOfType(response: $this->search(keyword: self::SECOND_LANGUAGE_CATEGORY), type: self::BLOG_CATEGORY_TYPE),
        );
    }

    public function test_a_blog_is_found_by_its_title_in_a_second_language_but_never_by_a_draft_translation(): void
    {
        $blogId = $this->createBlog(title: self::PROBE.' post');
        $this->insertTranslation(type: Blog::class, id: $blogId, key: 'title', value: self::SECOND_LANGUAGE_TITLE);
        $this->insertTranslation(type: Blog::class, id: $blogId, key: 'title', value: self::DRAFT_ONLY_WORD, isDraft: 1);
        $this->indexAdvancedSearchRecord(modelClass: Blog::class, id: $blogId);

        $this->assertSame(
            [$this->relativeRoute(name: 'admin.settings.content.blog.edit', parameters: ['id' => $blogId])],
            $this->urisOfType(response: $this->search(keyword: self::SECOND_LANGUAGE_TITLE), type: self::BLOG_TYPE),
        );
        $this->assertSame([], $this->urisOfType(response: $this->search(keyword: self::DRAFT_ONLY_WORD), type: self::BLOG_TYPE));
    }

    public function test_saving_a_category_translation_through_the_service_refreshes_its_search_entry(): void
    {
        $category = app(BlogCategoryService::class)->create(data: ['name' => [getSystemDefaultLanguage() => self::PROBE.' renamed']]);

        app(BlogCategoryService::class)->update(id: $category->id, data: ['name' => [
            getSystemDefaultLanguage() => self::PROBE.' renamed',
            $this->otherLocale() => self::SECOND_LANGUAGE_CATEGORY,
        ]]);

        $this->assertStringContainsString(self::SECOND_LANGUAGE_CATEGORY, $this->searchText(type: self::BLOG_CATEGORY_TYPE, id: $category->id));
    }

    public function test_saving_a_blog_title_translation_with_other_edits_refreshes_its_search_entry(): void
    {
        $defaultLocale = getSystemDefaultLanguage();
        $otherLocale = $this->otherLocale();
        $blog = app(BlogService::class)->create(data: [
            'lang' => [$defaultLocale, $otherLocale],
            'title' => [self::PROBE.' saved', self::PROBE.' saved'],
            'description' => ['First description', 'First description'],
        ]);
        $this->travel(1)->minutes();

        app(BlogService::class)->update(id: $blog->id, data: [
            'lang' => [$defaultLocale, $otherLocale],
            'title' => [self::PROBE.' saved', self::SECOND_LANGUAGE_TITLE],
            'description' => ['Changed description', 'Changed description'],
            'page' => 'edit',
        ]);

        $this->assertStringContainsString(self::SECOND_LANGUAGE_TITLE, $this->searchText(type: self::BLOG_TYPE, id: $blog->id));
    }

    public function test_an_employee_without_the_content_permission_sees_no_blog_records(): void
    {
        $categoryId = $this->createCategory(name: self::PROBE.' hidden');
        $this->indexAdvancedSearchRecord(modelClass: BlogCategory::class, id: $categoryId);
        $blogId = $this->createBlog(title: self::PROBE.' hidden');
        $this->indexAdvancedSearchRecord(modelClass: Blog::class, id: $blogId);

        $response = $this->search(keyword: self::PROBE, admin: $this->employeeHolding(permissions: ['retail.dashboard']));

        $this->assertSame([], $this->urisOfType(response: $response, type: self::BLOG_TYPE));
        $this->assertSame([], $this->urisOfType(response: $response, type: self::BLOG_CATEGORY_TYPE));
        $this->assertNotSame([], $this->urisOfType(response: $this->search(keyword: self::PROBE), type: self::BLOG_CATEGORY_TYPE));
    }

    private function search(string $keyword, ?Admin $admin = null): TestResponse
    {
        return $this->actingAs($admin ?? $this->requireFixture(Admin::query()->find(self::SUPER_ADMIN_ID), 'super admin'), 'admin')
            ->withSession(self::ENGLISH_SESSION)
            ->getJson(route('admin.v2.advanced-search', ['keyword' => $keyword]))
            ->assertOk();
    }

    private function urisOfType(TestResponse $response, string $type): array
    {
        return collect($response->json('result.'.$type) ?? [])->pluck('uri')->values()->all();
    }

    private function relativeRoute(string $name, array $parameters = []): string
    {
        return ltrim(route($name, $parameters, false), '/');
    }

    private function searchText(string $type, int $id): string
    {
        return (string) DB::table('advanced_search_records')->where('record_type', $type)->where('record_id', $id)->value('search_text');
    }

    private function otherLocale(): string
    {
        return getSystemDefaultLanguage() === self::SECOND_LOCALE ? 'en' : self::SECOND_LOCALE;
    }

    private function employeeHolding(array $permissions): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => 'Blog search probe role',
            'module_access' => json_encode($permissions),
            'status' => 1,
        ]);

        $employeeId = DB::table('admins')->insertGetId([
            'name' => 'Blog search probe employee',
            'email' => 'blog-search-probe-'.Str::lower(Str::random(8)).'@example.test',
            'password' => bcrypt('blog-search-probe'),
            'admin_role_id' => $roleId,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail($employeeId)->load('role');
    }

    private function createCategory(string $name): int
    {
        return DB::table('blog_categories')->insertGetId([
            'name' => $name,
            'slug' => Str::slug($name).'-'.uniqid(),
            'status' => 1,
            'click_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createBlog(string $title): int
    {
        return DB::table('blogs')->insertGetId([
            'slug' => Str::slug($title).'-'.uniqid(),
            'title' => $title,
            'status' => 1,
            'is_published' => 1,
            'is_draft' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertTranslation(string $type, int $id, string $key, string $value, int $isDraft = 0): void
    {
        DB::table('blog_translations')->insert([
            'translation_type' => $type,
            'translation_id' => $id,
            'locale' => self::SECOND_LOCALE,
            'key' => $key,
            'value' => $value,
            'is_draft' => $isDraft,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
