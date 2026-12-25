<?php

namespace Tests\Feature\AI;

use App\Models\Admin;
use App\Models\Seller;
use App\Services\New\Language\LanguageService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\AI\app\PromptTemplates\Blog\BlogSeoSectionTemplate;
use Modules\AI\app\PromptTemplates\GeneralSetupTemplates;
use Modules\AI\app\PromptTemplates\PricingTemplate;
use Modules\AI\app\PromptTemplates\ProductVariationSetup;
use Modules\AI\app\PromptTemplates\SeoSectionTemplate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\AI\Concerns\PinsDefaultContentLanguage;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ProductAiPromptLanguageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsDefaultContentLanguage;

    private const DEFAULT_LANGUAGE = 'bn';

    private const OTHER_LANGUAGE = 'en';

    private const KEYWORDS = 'cotton shirt';

    private array $prompts = [];

    private bool $incompleteSeoAnswer = false;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->pinContentLanguages(defaultCode: self::DEFAULT_LANGUAGE, otherCodes: [self::OTHER_LANGUAGE]);
        $this->activateClaudeProvider();
        $this->fakeClaude();
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function titleSuggestionRoutes(): array
    {
        return [
            'admin' => ['admin', 'admin.retail.product.generate-title-suggestions'],
            'vendor' => ['seller', 'vendor.retail.product.generate-title-suggestions'],
        ];
    }

    public static function imageTitleRoutes(): array
    {
        return [
            'admin' => ['admin', 'admin.retail.product.analyze-image-auto-fill'],
            'vendor' => ['seller', 'vendor.retail.product.analyze-image-auto-fill'],
        ];
    }

    #[DataProvider('titleSuggestionRoutes')]
    public function test_title_suggestions_without_a_language_are_written_in_the_default_language(string $guard, string $route): void
    {
        $this->actingAsPanelUser(guard: $guard)->postJson(route($route), ['keywords' => self::KEYWORDS])->assertOk();

        $this->assertLastPromptLanguage(code: self::DEFAULT_LANGUAGE);
    }

    #[DataProvider('titleSuggestionRoutes')]
    public function test_title_suggestions_follow_the_requested_language(string $guard, string $route): void
    {
        $this->actingAsPanelUser(guard: $guard)->postJson(route($route), ['keywords' => self::KEYWORDS, 'langCode' => self::OTHER_LANGUAGE])->assertOk();

        $this->assertLastPromptLanguage(code: self::OTHER_LANGUAGE);
    }

    #[DataProvider('titleSuggestionRoutes')]
    public function test_title_suggestions_reject_a_language_that_is_not_active(string $guard, string $route): void
    {
        $this->actingAsPanelUser(guard: $guard)->postJson(route($route), ['keywords' => self::KEYWORDS, 'langCode' => 'zz'])->assertStatus(422);

        $this->assertSame([], $this->prompts);
    }

    #[DataProvider('imageTitleRoutes')]
    public function test_image_title_without_a_language_is_written_in_the_default_language(string $guard, string $route): void
    {
        $this->actingAsPanelUser(guard: $guard)->post(route($route), ['image' => UploadedFile::fake()->image('product.jpg')], ['Accept' => 'application/json'])->assertOk();

        $this->assertLastPromptLanguage(code: self::DEFAULT_LANGUAGE);
    }

    #[DataProvider('imageTitleRoutes')]
    public function test_image_title_follows_the_requested_language(string $guard, string $route): void
    {
        $this->actingAsPanelUser(guard: $guard)->post(route($route), ['image' => UploadedFile::fake()->image('product.jpg'), 'langCode' => self::OTHER_LANGUAGE], ['Accept' => 'application/json'])->assertOk();

        $this->assertLastPromptLanguage(code: self::OTHER_LANGUAGE);
    }

    public function test_a_null_language_on_title_auto_fill_answers_in_the_default_language_instead_of_failing(): void
    {
        $this->actingAsPanelUser(guard: 'admin')
            ->postJson(route('admin.retail.product.title-auto-fill'), ['name' => self::KEYWORDS, 'langCode' => ''])
            ->assertOk();

        $this->assertLastPromptLanguage(code: self::DEFAULT_LANGUAGE);
    }

    public function test_seo_section_follows_the_requested_language(): void
    {
        $this->actingAsPanelUser(guard: 'admin')
            ->postJson(route('admin.retail.product.seo-section-auto-fill'), ['name' => self::KEYWORDS, 'description' => '<p>A soft cotton shirt</p>', 'langCode' => self::DEFAULT_LANGUAGE])
            ->assertOk();

        $this->assertLastPromptLanguage(code: self::DEFAULT_LANGUAGE);
    }

    public function test_an_incomplete_seo_answer_reports_the_missing_fields_instead_of_crashing(): void
    {
        $this->incompleteSeoAnswer = true;

        $this->actingAsPanelUser(guard: 'admin')
            ->postJson(route('admin.retail.product.seo-section-auto-fill'), ['name' => self::KEYWORDS, 'description' => '<p>A soft cotton shirt</p>'])
            ->assertStatus(500)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'meta_description is required.'));
    }

    public function test_v6_vendor_title_auto_fill_without_a_language_uses_the_default_language(): void
    {
        $seller = Seller::query()->where('status', 'approved')->orderBy('id')->firstOrFail();
        $seller->forceFill(['auth_token' => Str::random(50)])->save();

        $this->postJson('api/v6/seller/product/title-auto-fill', ['name' => self::KEYWORDS], $this->sellerHeaders($seller))->assertOk();

        $this->assertLastPromptLanguage(code: self::DEFAULT_LANGUAGE);
    }

    public static function sectionTemplates(): array
    {
        return [
            'seo section' => [SeoSectionTemplate::class],
            'general setup' => [GeneralSetupTemplates::class],
            'pricing' => [PricingTemplate::class],
            'variation setup' => [ProductVariationSetup::class],
            'blog seo section' => [BlogSeoSectionTemplate::class],
        ];
    }

    #[DataProvider('sectionTemplates')]
    public function test_section_prompts_name_the_requested_language(string $templateClass): void
    {
        $prompt = (new $templateClass)->build(context: self::KEYWORDS, language: 'Bengali', description: 'A soft cotton shirt');

        $this->assertStringContainsString('Bengali', $prompt);
    }

    private function actingAsPanelUser(string $guard): self
    {
        $user = $guard === 'admin'
            ? Admin::query()->where('admin_role_id', 1)->orderBy('id')->firstOrFail()
            : Seller::query()->where('status', 'approved')->orderBy('id')->firstOrFail();

        return $this->actingAs($user, $guard)->withSession(['local' => self::DEFAULT_LANGUAGE]);
    }

    private function assertLastPromptLanguage(string $code): void
    {
        $this->assertNotEmpty($this->prompts, 'the AI provider was never called');

        $expected = app(LanguageService::class)->getLanguageName(code: $code);
        $unexpected = app(LanguageService::class)->getLanguageName(code: $code === self::DEFAULT_LANGUAGE ? self::OTHER_LANGUAGE : self::DEFAULT_LANGUAGE);
        $prompt = end($this->prompts);

        $this->assertStringContainsString((string) $expected, $prompt);
        $this->assertStringNotContainsString((string) $unexpected, $prompt);
    }

    private function fakeClaude(): void
    {
        Http::fake(function (Request $request) {
            $prompt = (string) ($request->data()['messages'][0]['content'][0]['text'] ?? '');
            $this->prompts[] = $prompt;

            return Http::response(['content' => [['type' => 'text', 'text' => $this->fakeAnswer(prompt: $prompt)]]], 200);
        });
    }

    private function fakeAnswer(string $prompt): string
    {
        if (str_contains($prompt, '"titles"')) {
            return json_encode(['titles' => ['সুতির শার্ট', 'নরম সুতির শার্ট', 'গ্রীষ্মের শার্ট', 'আরামদায়ক শার্ট']]);
        }

        if (str_contains($prompt, 'meta_title')) {
            return json_encode($this->incompleteSeoAnswer ? ['meta_title' => 'সুতির শার্ট'] : [
                'meta_title' => 'সুতির শার্ট',
                'meta_description' => 'নরম সুতির শার্ট',
                'meta_index' => 'index',
                'meta_no_follow' => 0,
                'meta_no_image_index' => 0,
                'meta_no_archive' => 0,
                'meta_no_snippet' => 0,
                'meta_max_snippet' => 0,
                'meta_max_snippet_value' => -1,
                'meta_max_video_preview' => 0,
                'meta_max_video_preview_value' => -1,
                'meta_max_image_preview' => 0,
                'meta_max_image_preview_value' => 'large',
            ]);
        }

        return 'সুতির শার্ট';
    }
}
