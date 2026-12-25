<?php

namespace Tests\Feature\Translation;

use App\Services\New\BrandService;
use App\Services\New\BusinessPageService;
use App\Services\New\CategoryService;
use App\Services\New\Deal\FlashDealService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Blog\app\Services\New\BlogCategoryService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class SlugLanguageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public static function scripts(): array
    {
        return [
            'arabic' => ['ملابس رجالية'],
            'bangla' => ['পুরুষদের পোশাক'],
            'chinese' => ['男士时装'],
            'japanese' => ['メンズ'],
            'korean' => ['남성 패션'],
            'thai' => ['แฟชั่นผู้ชาย'],
            'hebrew' => ['מגזין'],
        ];
    }

    #[DataProvider('scripts')]
    public function test_every_script_gives_a_readable_latin_slug(string $text): void
    {
        $slug = slugFromText(text: $text, fallback: 'item');

        $this->assertNotSame('item', $slug);
        $this->assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug);
    }

    public function test_fallback_word_is_used_when_nothing_is_left(): void
    {
        $this->assertSame('item', slugFromText(text: '!!!', fallback: 'item'));
        $this->assertSame('item', slugFromText(text: null, fallback: 'item'));
    }

    public function test_slug_is_limited_in_length(): void
    {
        $slug = slugFromText(text: str_repeat('ملابس رجالية ', 40), fallback: 'item');

        $this->assertLessThanOrEqual(80, strlen($slug));
        $this->assertStringEndsNotWith('-', $slug);
    }

    public function test_same_chinese_brand_name_gets_a_numbered_slug_and_keeps_it_on_save(): void
    {
        $this->skipWithoutBusinessModuleColumn(table: 'brands');

        $service = app(BrandService::class);
        $data = ['lang' => ['zh-CN'], 'name' => ['男士时装测试品牌']];

        $first = $service->create(data: $data);
        $second = $service->create(data: $data);

        $this->assertSame(slugFromText(text: '男士时装测试品牌', fallback: 'brand'), $first->slug);
        $this->assertSame($first->slug.'-02', $second->slug);

        $service->update(id: $second->id, data: $data);

        $this->assertSame($first->slug.'-02', DB::table('brands')->where('id', $second->id)->value('slug'));
    }

    public function test_category_slug_changes_only_when_the_name_changes(): void
    {
        $this->skipWithoutBusinessModuleColumn(table: 'categories');

        $service = app(CategoryService::class);
        $category = $service->create(data: ['lang' => ['zh-CN'], 'name' => ['测试分类名称'], 'position' => 0]);

        if ($category === null) {
            $this->markTestSkipped('Category service refused the test row.');
        }

        $service->update(id: $category->id, data: ['lang' => ['zh-CN'], 'name' => ['测试分类名称']]);
        $this->assertSame($category->slug, DB::table('categories')->where('id', $category->id)->value('slug'));

        $service->update(id: $category->id, data: ['lang' => ['zh-CN'], 'name' => ['新的测试分类']]);
        $this->assertSame(slugFromText(text: '新的测试分类', fallback: 'category'), DB::table('categories')->where('id', $category->id)->value('slug'));
    }

    public function test_business_page_with_a_chinese_title_is_never_empty_or_duplicated(): void
    {
        $service = app(BusinessPageService::class);

        $first = $service->create(data: ['title' => '关于我们测试', 'description' => 'x', 'status' => 0]);
        $second = $service->create(data: ['title' => '关于我们测试', 'description' => 'x', 'status' => 0]);

        $this->assertNotSame('', $first->slug);
        $this->assertSame($first->slug.'-02', $second->slug);
    }

    public function test_repair_fixes_empty_flash_deal_slugs_once_and_the_index_rejects_duplicates(): void
    {
        $base = ['deal_type' => 'flash_deal', 'status' => 0, 'featured' => 0, 'background_color' => null, 'text_color' => null, 'banner' => 'def.png', 'product_id' => null];
        $keptId = DB::table('flash_deals')->insertGetId([...$base, 'title' => 'Repair probe', 'slug' => 'repair-probe-slug']);
        DB::table('flash_deals')->where('slug', '')->update(['slug' => DB::raw("CONCAT('pre-existing-', id)")]);
        $emptyId = DB::table('flash_deals')->insertGetId([...$base, 'title' => '限时抢购测试', 'slug' => '']);

        $service = app(FlashDealService::class);
        $service->repairSlugs();

        $this->assertSame('repair-probe-slug', DB::table('flash_deals')->where('id', $keptId)->value('slug'));
        $this->assertSame(slugFromText(text: '限时抢购测试', fallback: 'deal'), DB::table('flash_deals')->where('id', $emptyId)->value('slug'));
        $this->assertSame(0, $service->repairSlugs());

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('flash_deals')->insert([...$base, 'title' => 'Repair probe', 'slug' => 'repair-probe-slug']);
    }

    public function test_blog_category_stores_its_slug_and_keeps_it_on_an_unchanged_save(): void
    {
        if (! Schema::hasTable('blog_categories')) {
            $this->markTestSkipped('The test database has no blog categories table.');
        }

        $service = app(BlogCategoryService::class);
        $data = ['lang' => ['zh-CN' => 'zh-CN'], 'name' => ['zh-CN' => '时尚资讯测试']];
        $category = $service->create(data: $data);
        $slug = DB::table('blog_categories')->where('id', $category->id)->value('slug');

        $this->assertStringStartsWith(slugFromText(text: '时尚资讯测试', fallback: 'blog-category').'-', $slug);

        $service->update(id: $category->id, data: $data);

        $this->assertSame($slug, DB::table('blog_categories')->where('id', $category->id)->value('slug'));
    }

    private function skipWithoutBusinessModuleColumn(string $table): void
    {
        if (! Schema::hasColumn($table, 'business_module')) {
            $this->markTestSkipped('The test database predates the business module column.');
        }
    }
}
