<?php

namespace Tests\Feature\Blog;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Modules\Blog\app\Models\Blog;
use Modules\Blog\app\Services\New\BlogService;
use Tests\TestCase;

class BlogDraftVisibilityTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_draft_that_was_never_published_stays_off_the_storefront_and_the_sitemap(): void
    {
        $published = $this->createBlog(title: 'Published post', isPublished: 1, status: 1);
        $draft = $this->createBlog(title: 'Draft post', isPublished: 0, status: 1);
        $service = app(BlogService::class);

        $listedIds = collect($service->getActiveList(dataLimit: 500)->items())->pluck('id');
        $this->assertTrue($listedIds->contains($published->id));
        $this->assertFalse($listedIds->contains($draft->id));
        $this->assertFalse(collect($service->getLatestList(dataLimit: 500)->items())->pluck('id')->contains($draft->id));
        $this->assertFalse(collect($service->getRecentActiveList(dataLimit: 500)->items())->pluck('id')->contains($draft->id));
        $this->assertFalse($service->getIndexableSlugs()->pluck('id')->contains($draft->id));
        $this->assertNull($service->findStorefrontBySlug(slug: $draft->slug));
        $this->assertNotNull($service->findStorefrontBySlug(slug: $draft->slug, includeUnpublished: true));
    }

    public function test_a_disabled_post_does_not_open_by_its_slug(): void
    {
        $disabled = $this->createBlog(title: 'Disabled post', isPublished: 1, status: 0);

        $this->assertNull(app(BlogService::class)->findStorefrontBySlug(slug: $disabled->slug));
    }

    private function createBlog(string $title, int $isPublished, int $status): Blog
    {
        return Blog::create([
            'slug' => Str::slug($title).'-'.Str::random(8),
            'readable_id' => (string) random_int(900000000, 999999999),
            'title' => $title,
            'description' => 'body',
            'status' => $status,
            'is_published' => $isPublished,
            'is_draft' => $isPublished ? 0 : 1,
            'click_count' => 0,
        ]);
    }
}
