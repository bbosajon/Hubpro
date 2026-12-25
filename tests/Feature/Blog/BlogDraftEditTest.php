<?php

namespace Tests\Feature\Blog;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Modules\Blog\app\Models\Blog;
use Modules\Blog\app\Services\New\BlogService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class BlogDraftEditTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
        session(['local' => 'en']);
    }

    public function test_draft_data_reads_as_an_array_whether_it_is_stored_encoded_empty_or_missing(): void
    {
        $service = app(BlogService::class);

        $this->assertSame([], $service->getDraftData(blog: $this->createBlog(draftData: '[]')));
        $this->assertSame([], $service->getDraftData(blog: $this->createBlog(draftData: null)));
        $this->assertSame(['writer' => 'Ann'], $service->getDraftData(blog: $this->createBlog(draftData: '{"writer":"Ann"}')));
    }

    public function test_the_draft_edit_page_opens_for_a_post_without_a_draft(): void
    {
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
        $blog = $this->createBlog(draftData: '[]');

        $this->actingAs($admin, 'admin')
            ->get(route('admin.settings.content.blog.draft-edit', ['id' => $blog->id]))
            ->assertOk();
    }

    private function createBlog(?string $draftData): Blog
    {
        return Blog::create([
            'slug' => 'draft-edit-'.Str::random(8),
            'readable_id' => (string) random_int(900000000, 999999999),
            'title' => 'Draft edit post',
            'description' => 'body',
            'writer' => 'Writer',
            'publish_date' => now(),
            'status' => 1,
            'is_published' => 1,
            'is_draft' => 0,
            'draft_data' => $draftData,
            'click_count' => 0,
        ]);
    }
}
