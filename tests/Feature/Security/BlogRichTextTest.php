<?php

namespace Tests\Feature\Security;

use App\Utils\RichText;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Blog\app\Services\New\BlogService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class BlogRichTextTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    private const ATTACK = '<h2>Title</h2><p><strong>Bold</strong> text</p><script>alert(1)</script><img src="https://x.test/a.png" onerror="alert(2)">';

    #[Test]
    public function sanitiser_strips_scripts_and_keeps_formatting(): void
    {
        $html = RichText::clean(self::ATTACK);

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onerror', $html);
        $this->assertStringContainsString('<strong>Bold</strong>', $html);
        $this->assertStringContainsString('<h2>Title</h2>', $html);
    }

    #[Test]
    public function service_stores_a_clean_description_and_translations_when_publishing(): void
    {
        $blog = app(BlogService::class)->create(data: $this->blogInput(['is_draft' => 0]));

        $this->assertCleanFormatted(DB::table('blogs')->where('id', $blog->id)->value('description'));
        $this->assertCleanFormatted(DB::table('blog_translations')->where('translation_id', $blog->id)->where('key', 'description')->where('locale', 'en')->value('value'));
        $this->assertCleanFormatted(DB::table('blog_translations')->where('translation_id', $blog->id)->where('key', 'description')->where('locale', 'bd')->value('value'));
    }

    #[Test]
    public function service_stores_a_clean_description_in_the_draft_data(): void
    {
        $blog = app(BlogService::class)->create(data: $this->blogInput(['is_draft' => 1]));

        $draft = json_decode(DB::table('blogs')->where('id', $blog->id)->value('draft_data'), true);
        $draft = is_string($draft) ? json_decode($draft, true) : $draft;

        $this->assertCleanFormatted($draft['description']);
        $this->assertCleanFormatted(DB::table('blog_translations')->where('translation_id', $blog->id)->where('key', 'description')->where('is_draft', 1)->where('locale', 'en')->value('value'));
    }

    #[Test]
    public function service_cleans_the_description_when_updating_a_blog(): void
    {
        $service = app(BlogService::class);
        $blog = $service->create(data: $this->blogInput(['is_draft' => 0, 'description' => ['<p>Old</p>', '<p>Old</p>']]));

        $service->update(id: $blog->id, data: $this->blogInput(['is_draft' => 0]));

        $this->assertCleanFormatted(DB::table('blogs')->where('id', $blog->id)->value('description'));
        $this->assertCleanFormatted(DB::table('blog_translations')->where('translation_id', $blog->id)->where('key', 'description')->where('locale', 'en')->value('value'));
    }

    private function blogInput(array $overrides = []): array
    {
        return array_merge([
            'lang' => ['en', 'bd'],
            'title' => ['Rich text '.Str::random(6), 'Rich text bd'],
            'description' => [self::ATTACK, self::ATTACK],
            'status' => 1,
        ], $overrides);
    }

    private function assertCleanFormatted(?string $value): void
    {
        $this->assertNotNull($value);
        $this->assertStringNotContainsString('<script', $value);
        $this->assertStringNotContainsString('onerror', $value);
        $this->assertStringContainsString('<strong>Bold</strong>', $value);
        $this->assertStringContainsString('<h2>Title</h2>', $value);
    }

    public static function adminViews(): array
    {
        return [
            'edit' => ['Modules/Blog/resources/views/admin-views/blog/edit.blade.php'],
            'draft edit' => ['Modules/Blog/resources/views/admin-views/blog/draft-edit.blade.php'],
        ];
    }

    #[Test]
    #[DataProvider('adminViews')]
    public function admin_textarea_prints_the_value_escaped(string $view): void
    {
        $source = file_get_contents(base_path($view));

        $this->assertDoesNotMatchRegularExpression('/<textarea[^>]*>\s*\{!!/', $source);
        $this->assertMatchesRegularExpression('/<textarea[^>]*>\{\{ \$blogValues\[\'description\'\]\[\$lang\] \?\? \'\' \}\}<\/textarea>/', $source);
    }

    #[Test]
    public function escaped_textarea_cannot_be_broken_out_of(): void
    {
        $output = Blade::render('<textarea>{{ $value }}</textarea>', ['value' => '</textarea><script>alert(1)</script>']);

        $this->assertStringNotContainsString('<script', $output);
        $this->assertSame(1, substr_count($output, '</textarea>'));
    }
}
