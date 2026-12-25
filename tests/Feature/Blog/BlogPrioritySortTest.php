<?php

namespace Tests\Feature\Blog;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Modules\Blog\app\Models\Blog;
use Modules\Blog\app\Models\BlogCategory;
use Modules\Blog\app\Models\BlogTranslation;
use Modules\Blog\app\Services\New\BlogCategoryService;
use Modules\Blog\app\Services\New\BlogService;
use Tests\TestCase;

class BlogPrioritySortTest extends TestCase
{
    use DatabaseTransactions;

    private object $blogSorter;

    private object $categorySorter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->blogSorter = new class(new Blog) extends BlogService
        {
            public function applyBlogPrioritySort(Builder $query, ?string $sortBy): Builder
            {
                return $this->applyPrioritySort(query: $query, sortBy: $sortBy);
            }
        };
        $this->categorySorter = new class(new BlogCategory) extends BlogCategoryService
        {
            public function applyBlogCategoryPrioritySort(Builder $query, ?string $sortBy): Builder
            {
                return $this->applySidebarPrioritySort(query: $query, sortBy: $sortBy);
            }
        };
    }

    public function test_blogs_sort_by_most_clicked_with_id_tie_break_in_sql(): void
    {
        $blogs = $this->createBlogs([['Charlie', 5], ['alpha', 9], ['Bravo', 5], ['delta', 0]]);

        $sorted = $this->blogSorter->applyBlogPrioritySort(query: $this->scopedBlogs($blogs), sortBy: 'most_clicked');

        $this->assertSame([$blogs[1]->id, $blogs[0]->id, $blogs[2]->id, $blogs[3]->id], $sorted->pluck('id')->all());
        $this->assertStringContainsString('order by `click_count` desc, `id` asc', $sorted->toSql());
    }

    public function test_blogs_sort_alphabetically_both_directions_ignoring_case(): void
    {
        $blogs = $this->createBlogs([['Charlie', 1], ['alpha', 2], ['Bravo', 3], ['delta', 4]]);

        $ascending = $this->blogSorter->applyBlogPrioritySort(query: $this->scopedBlogs($blogs), sortBy: 'a_to_z');
        $descending = $this->blogSorter->applyBlogPrioritySort(query: $this->scopedBlogs($blogs), sortBy: 'z_to_a');

        $this->assertSame([$blogs[1]->id, $blogs[2]->id, $blogs[0]->id, $blogs[3]->id], $ascending->pluck('id')->all());
        $this->assertSame([$blogs[3]->id, $blogs[0]->id, $blogs[2]->id, $blogs[1]->id], $descending->pluck('id')->all());
    }

    public function test_unknown_sort_key_leaves_query_untouched(): void
    {
        $query = Blog::query();

        $this->assertSame($query->toSql(), $this->blogSorter->applyBlogPrioritySort(query: Blog::query(), sortBy: 'nonsense')->toSql());
    }

    public function test_sorted_blogs_paginate_in_the_database_with_stable_pages(): void
    {
        $blogs = $this->createBlogs([['E', 1], ['D', 2], ['C', 3], ['B', 4], ['A', 5]]);

        $sorted = $this->blogSorter->applyBlogPrioritySort(query: $this->scopedBlogs($blogs), sortBy: 'most_clicked');
        $first = (clone $sorted)->paginate(2, ['*'], 'page', 1);
        $second = (clone $sorted)->paginate(2, ['*'], 'page', 2);
        $third = (clone $sorted)->paginate(2, ['*'], 'page', 3);

        $this->assertSame(5, $first->total());
        $this->assertSame([$blogs[4]->id, $blogs[3]->id], $first->pluck('id')->all());
        $this->assertSame([$blogs[2]->id, $blogs[1]->id], $second->pluck('id')->all());
        $this->assertSame([$blogs[0]->id], $third->pluck('id')->all());
    }

    public function test_categories_replace_existing_order_and_sort_by_name_in_sql(): void
    {
        $categories = [
            $this->createCategory(name: 'Zulu', clicks: 9),
            $this->createCategory(name: 'alpha', clicks: 1),
            $this->createCategory(name: 'Mike', clicks: 5),
        ];
        $ids = collect($categories)->pluck('id')->all();

        $ascending = $this->categorySorter->applyBlogCategoryPrioritySort(query: BlogCategory::whereIn('id', $ids)->orderBy('click_count', 'desc'), sortBy: 'a_to_z');
        $descending = $this->categorySorter->applyBlogCategoryPrioritySort(query: BlogCategory::whereIn('id', $ids)->orderBy('click_count', 'desc'), sortBy: 'z_to_a');
        $clicked = $this->categorySorter->applyBlogCategoryPrioritySort(query: BlogCategory::whereIn('id', $ids), sortBy: 'most_clicked');

        $this->assertSame([$categories[1]->id, $categories[2]->id, $categories[0]->id], $ascending->pluck('id')->all());
        $this->assertSame([$categories[0]->id, $categories[2]->id, $categories[1]->id], $descending->pluck('id')->all());
        $this->assertSame([$categories[0]->id, $categories[2]->id, $categories[1]->id], $clicked->pluck('id')->all());
        $this->assertStringNotContainsString('click_count` desc, `name`', $ascending->toSql());
    }

    public function test_alphabetical_sort_follows_default_language_translation_with_raw_fallback(): void
    {
        $blogs = $this->createBlogs([['Alpha', 1], ['Bravo', 2], ['Charlie', 3]]);
        $categories = [
            $this->createCategory(name: 'Alpha', clicks: 1),
            $this->createCategory(name: 'Bravo', clicks: 2),
            $this->createCategory(name: 'Charlie', clicks: 3),
        ];
        $language = getDefaultLanguage();
        $this->createTranslation(model: $blogs[0], key: 'title', locale: $language, value: 'Zulu', draft: 0);
        $this->createTranslation(model: $blogs[1], key: 'title', locale: $language, value: 'Aardvark', draft: 1);
        $this->createTranslation(model: $blogs[2], key: 'title', locale: $language.'-other', value: 'Aaa', draft: 0);
        $this->createTranslation(model: $categories[0], key: 'name', locale: $language, value: 'Zulu');
        $categoryIds = collect($categories)->pluck('id')->all();

        $ascending = $this->blogSorter->applyBlogPrioritySort(query: $this->scopedBlogs($blogs), sortBy: 'a_to_z');
        $descending = $this->blogSorter->applyBlogPrioritySort(query: $this->scopedBlogs($blogs), sortBy: 'z_to_a');
        $categoriesAscending = $this->categorySorter->applyBlogCategoryPrioritySort(query: BlogCategory::whereIn('id', $categoryIds), sortBy: 'a_to_z');

        $this->assertSame([$blogs[1]->id, $blogs[2]->id, $blogs[0]->id], $ascending->pluck('id')->all());
        $this->assertSame([$blogs[0]->id, $blogs[2]->id, $blogs[1]->id], $descending->pluck('id')->all());
        $this->assertSame([$categories[1]->id, $categories[2]->id, $categories[0]->id], $categoriesAscending->pluck('id')->all());
    }

    private function createTranslation(object $model, string $key, string $locale, string $value, int $draft = 0): void
    {
        BlogTranslation::forceCreate([
            'translation_type' => $model->getMorphClass(),
            'translation_id' => $model->id,
            'locale' => $locale,
            'key' => $key,
            'value' => $value,
            'is_draft' => $draft,
        ]);
    }

    private function scopedBlogs(array $blogs)
    {
        return Blog::query()->whereIn('id', collect($blogs)->pluck('id')->all());
    }

    private function createBlogs(array $rows): array
    {
        return array_map(function (array $row): Blog {
            [$title, $clicks] = $row;

            return Blog::create([
                'slug' => Str::slug($title).'-'.Str::random(8),
                'readable_id' => (string) random_int(900000000, 999999999),
                'title' => $title,
                'description' => 'body',
                'status' => 1,
                'click_count' => $clicks,
            ]);
        }, $rows);
    }

    private function createCategory(string $name, int $clicks): BlogCategory
    {
        return BlogCategory::forceCreate([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(8),
            'status' => 1,
            'click_count' => $clicks,
        ]);
    }
}
