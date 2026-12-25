<?php

namespace Tests\Feature\AI;

use App\Models\Admin;
use App\Models\Product;
use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AI\Concerns\PinsDefaultContentLanguage;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class ProductAiDefaultLanguageViewTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsDefaultContentLanguage;

    private const DEFAULT_LANGUAGE = 'bn';

    private const SECOND_LANGUAGE = 'ar';

    private const PRODUCT_SECTION_BUTTONS = [
        'general_setup_auto_fill',
        'price_others_auto_fill',
        'variation_setup_auto_fill',
        'seo_section_auto_fill',
        'analyzeImageBtn',
        'generateTitleBtn',
    ];

    private const BLOG_SECTION_BUTTONS = [
        'blog_seo_section_auto_fill',
        'analyzeBlogImageBtn',
        'generateBlogTitleBtn',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->applyHttpViewSettings();
        $this->pinContentLanguages(defaultCode: self::DEFAULT_LANGUAGE, otherCodes: [self::SECOND_LANGUAGE]);
        $this->activateClaudeProvider();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_admin_product_add_form_points_every_ai_section_at_the_default_language(): void
    {
        $response = $this->asAdmin()->get(route('admin.retail.products.add'));

        $this->assertProductFormUsesDefaultLanguage(response: $response);
    }

    public function test_admin_product_edit_form_points_every_ai_section_at_the_default_language(): void
    {
        $product = Product::query()->where('added_by', 'admin')->orderBy('id')->first() ?? $this->markTestSkipped('No admin product in the snapshot database.');

        $response = $this->asAdmin()->get(route('admin.retail.products.update', ['id' => $product->id]));

        $this->assertProductFormUsesDefaultLanguage(response: $response);
    }

    public function test_vendor_product_add_form_points_every_ai_section_at_the_default_language(): void
    {
        $seller = Seller::query()->where('status', 'approved')->orderBy('id')->firstOrFail();

        $response = $this->actingAs($seller, 'seller')->withSession(['local' => self::DEFAULT_LANGUAGE])->get(route('vendor.retail.products.add'));

        $this->assertProductFormUsesDefaultLanguage(response: $response);
    }

    public function test_vendor_product_edit_form_points_every_ai_section_at_the_default_language(): void
    {
        $product = Product::query()->where('added_by', 'seller')
            ->whereIn('user_id', Seller::query()->where('status', 'approved')->select('id'))
            ->orderBy('id')
            ->first() ?? $this->markTestSkipped('No vendor product in the snapshot database.');

        $response = $this->actingAs(Seller::query()->findOrFail($product->user_id), 'seller')
            ->withSession(['local' => self::DEFAULT_LANGUAGE])
            ->get(route('vendor.retail.products.update', ['id' => $product->id]));

        $this->assertProductFormUsesDefaultLanguage(response: $response);
    }

    public function test_blog_add_form_points_every_ai_section_at_the_default_language(): void
    {
        $response = $this->asAdmin()->get(route('admin.settings.content.blog.add'));

        $this->assertBlogFormUsesDefaultLanguage(response: $response);
    }

    public function test_blog_edit_form_points_every_ai_section_at_the_default_language(): void
    {
        $blogId = DB::table('blogs')->orderBy('id')->value('id') ?? $this->markTestSkipped('No blog in the snapshot database.');

        $response = $this->asAdmin()->get(route('admin.settings.content.blog.edit', ['id' => $blogId]));

        $this->assertBlogFormUsesDefaultLanguage(response: $response);
    }

    private function asAdmin(): self
    {
        return $this->actingAs(Admin::query()->where('admin_role_id', 1)->orderBy('id')->firstOrFail(), 'admin')
            ->withSession(['local' => self::DEFAULT_LANGUAGE]);
    }

    private function assertProductFormUsesDefaultLanguage(TestResponse $response): void
    {
        $html = $response->assertOk()->getContent();

        $this->assertFormHasNoEnglishAssumption(html: $html);
        $this->assertButtonsUseDefaultLanguage(html: $html, buttons: self::PRODUCT_SECTION_BUTTONS);
        $this->assertStringContainsString('id="'.self::DEFAULT_LANGUAGE.'_name"', $html);
        $this->assertStringContainsString('id="title-'.self::SECOND_LANGUAGE.'-action-btn"', $html);
    }

    private function assertBlogFormUsesDefaultLanguage(TestResponse $response): void
    {
        $html = $response->assertOk()->getContent();

        $this->assertFormHasNoEnglishAssumption(html: $html);
        $this->assertButtonsUseDefaultLanguage(html: $html, buttons: self::BLOG_SECTION_BUTTONS);
        $this->assertStringContainsString('id="'.self::DEFAULT_LANGUAGE.'_title"', $html);
    }

    private function assertFormHasNoEnglishAssumption(string $html): void
    {
        $this->assertStringNotContainsString('data-lang="en"', $html);
        $this->assertStringNotContainsString('id="en_name"', $html);
        $this->assertStringNotContainsString('id="en_title"', $html);

        preg_match_all('/data-lang="([^"]*)"/', $html, $matches);

        $this->assertNotEmpty($matches[1], 'the form rendered no AI buttons');
        $this->assertSame([], array_values(array_diff(array_unique($matches[1]), [self::DEFAULT_LANGUAGE, self::SECOND_LANGUAGE])));
    }

    private function assertButtonsUseDefaultLanguage(string $html, array $buttons): void
    {
        foreach ($buttons as $button) {
            preg_match_all('/<button\b[^>]*\b'.preg_quote($button, '/').'\b[^>]*>/s', $html, $tags);

            $this->assertNotEmpty($tags[0], "the {$button} AI button is missing");

            foreach ($tags[0] as $tag) {
                $this->assertStringContainsString('data-lang="'.self::DEFAULT_LANGUAGE.'"', $tag, "the {$button} AI button does not target the default language");
            }
        }
    }
}
