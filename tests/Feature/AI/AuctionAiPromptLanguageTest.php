<?php

namespace Tests\Feature\AI;

use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\Language\LanguageService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Modules\AI\app\PromptTemplates\Auction\AuctionGeneralSetupTemplate;
use Modules\AI\app\PromptTemplates\Auction\AuctionInfoTemplate;
use Modules\AI\app\PromptTemplates\Auction\AuctionSeoSectionTemplate;
use Modules\AI\app\PromptTemplates\Auction\AuctionSetupTemplate;
use Modules\AI\app\PromptTemplates\Auction\AuctionShippingPolicyTemplate;
use Modules\AI\app\Services\New\AISettingService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\AI\Concerns\PinsDefaultContentLanguage;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\TestCase;

class AuctionAiPromptLanguageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsDefaultContentLanguage;
    use RequiresAuctionAddon;

    private const DEFAULT_LANGUAGE = 'bn';

    private const OTHER_LANGUAGE = 'en';

    private const INACTIVE_LANGUAGE = 'zz';

    private const ITEM_NAME = 'vintage brass pocket watch';

    private const ITEM_DESCRIPTION = '<p>A working brass pocket watch from the 1950s</p>';

    private const V6_CUSTOMER_PREFIX = 'api/v6/auction/product/';

    private const V6_SELLER_PREFIX = 'api/v6/auction/seller/product/';

    private array $prompts = [];

    private bool $validatedKeyPermissions = true;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->validatedKeyPermissions = Passport::$validateKeyPermissions;
        Passport::$validateKeyPermissions = false;
        $this->rememberLanguageFiles();
        $this->pinContentLanguages(defaultCode: self::DEFAULT_LANGUAGE, otherCodes: [self::OTHER_LANGUAGE]);
        $this->activateClaudeProvider();
        app(AISettingService::class)->updateWhere(params: [['status', '=', 1]], data: ['customer_generate_limit' => 100, 'customer_image_upload_limit' => 100]);
        $this->fakeClaude();
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();
        Passport::$validateKeyPermissions = $this->validatedKeyPermissions;

        parent::tearDown();
    }

    public static function panels(): array
    {
        return [
            'admin' => ['admin', 'admin.auction.product.'],
            'vendor' => ['seller', 'vendor.auction.product.'],
            'customer' => ['customer', 'customer.auction.product.'],
        ];
    }

    public static function panelSections(): array
    {
        $cases = [];

        foreach (self::panels() as $panel => [$guard, $routePrefix]) {
            foreach (['shipping-policy-auto-fill', 'auction-info-auto-fill', 'seo-section-auto-fill'] as $section) {
                $cases["{$panel} {$section}"] = [$guard, $routePrefix.$section];
            }
        }

        return $cases;
    }

    public static function v6Prefixes(): array
    {
        return [
            'customer' => ['customer', self::V6_CUSTOMER_PREFIX],
            'seller' => ['seller', self::V6_SELLER_PREFIX],
        ];
    }

    #[DataProvider('panelSections')]
    public function test_a_panel_section_without_a_language_is_written_in_the_default_language(string $guard, string $route): void
    {
        $this->actingAsPanelUser(guard: $guard)->postJson(route($route), $this->sectionInput())->assertOk();

        $this->assertLastPromptLanguage(code: self::DEFAULT_LANGUAGE);
    }

    #[DataProvider('panelSections')]
    public function test_a_panel_section_follows_the_requested_language(string $guard, string $route): void
    {
        $this->actingAsPanelUser(guard: $guard)->postJson(route($route), [...$this->sectionInput(), 'langCode' => self::OTHER_LANGUAGE])->assertOk();

        $this->assertLastPromptLanguage(code: self::OTHER_LANGUAGE);
    }

    #[DataProvider('panelSections')]
    public function test_a_panel_section_rejects_a_language_that_is_not_active(string $guard, string $route): void
    {
        $this->actingAsPanelUser(guard: $guard)
            ->postJson(route($route), [...$this->sectionInput(), 'langCode' => self::INACTIVE_LANGUAGE])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.message', translate('Please choose a valid language'));

        $this->assertSame([], $this->prompts);
    }

    #[DataProvider('panels')]
    public function test_panel_title_and_description_without_a_language_use_the_default_language(string $guard, string $routePrefix): void
    {
        $this->actingAsPanelUser(guard: $guard)->postJson(route($routePrefix.'title-auto-fill'), ['name' => self::ITEM_NAME])->assertOk();
        $this->assertLastPromptLanguage(code: self::DEFAULT_LANGUAGE);

        $this->actingAsPanelUser(guard: $guard)->postJson(route($routePrefix.'description-auto-fill'), ['name' => self::ITEM_NAME])->assertOk();
        $this->assertLastPromptLanguage(code: self::DEFAULT_LANGUAGE);
    }

    #[DataProvider('panels')]
    public function test_panel_title_rejects_a_language_that_is_not_active(string $guard, string $routePrefix): void
    {
        $this->actingAsPanelUser(guard: $guard)
            ->postJson(route($routePrefix.'title-auto-fill'), ['name' => self::ITEM_NAME, 'langCode' => self::INACTIVE_LANGUAGE])
            ->assertStatus(422);

        $this->assertSame([], $this->prompts);
    }

    #[DataProvider('panels')]
    public function test_panel_image_title_follows_the_language_of_the_clicked_button(string $guard, string $routePrefix): void
    {
        $this->actingAsPanelUser(guard: $guard)
            ->post(route($routePrefix.'analyze-image-auto-fill'), ['image' => UploadedFile::fake()->image('watch.jpg')], ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertLastPromptLanguage(code: self::DEFAULT_LANGUAGE);

        $this->actingAsPanelUser(guard: $guard)
            ->post(route($routePrefix.'analyze-image-auto-fill'), ['image' => UploadedFile::fake()->image('watch.jpg'), 'langCode' => self::OTHER_LANGUAGE], ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertLastPromptLanguage(code: self::OTHER_LANGUAGE);
    }

    #[DataProvider('panels')]
    public function test_panel_title_suggestions_follow_the_language_of_the_clicked_button(string $guard, string $routePrefix): void
    {
        $this->actingAsPanelUser(guard: $guard)->postJson(route($routePrefix.'generate-title-suggestions'), ['keywords' => self::ITEM_NAME])->assertOk();
        $this->assertLastPromptLanguage(code: self::DEFAULT_LANGUAGE);

        $this->actingAsPanelUser(guard: $guard)->postJson(route($routePrefix.'generate-title-suggestions'), ['keywords' => self::ITEM_NAME, 'langCode' => self::OTHER_LANGUAGE])->assertOk();
        $this->assertLastPromptLanguage(code: self::OTHER_LANGUAGE);
    }

    #[DataProvider('v6Prefixes')]
    public function test_v6_sections_without_a_language_use_the_default_language(string $actor, string $prefix): void
    {
        $headers = $this->v6Headers(actor: $actor);

        foreach (['shipping-policy-auto-fill', 'auction-info-auto-fill', 'seo-section-auto-fill', 'setup-auto-fill', 'title-auto-fill', 'description-auto-fill'] as $endpoint) {
            $this->postJson($prefix.$endpoint, $this->sectionInput(), $headers)->assertOk();

            $this->assertLastPromptLanguage(code: self::DEFAULT_LANGUAGE);
        }
    }

    #[DataProvider('v6Prefixes')]
    public function test_v6_sections_follow_the_requested_language(string $actor, string $prefix): void
    {
        $headers = $this->v6Headers(actor: $actor);

        foreach (['shipping-policy-auto-fill', 'seo-section-auto-fill', 'title-auto-fill'] as $endpoint) {
            $this->postJson($prefix.$endpoint, [...$this->sectionInput(), 'langCode' => self::OTHER_LANGUAGE], $headers)->assertOk();

            $this->assertLastPromptLanguage(code: self::OTHER_LANGUAGE);
        }
    }

    #[DataProvider('v6Prefixes')]
    public function test_v6_image_title_and_suggestions_follow_the_requested_language(string $actor, string $prefix): void
    {
        $headers = $this->v6Headers(actor: $actor);

        $this->post($prefix.'analyze-image-auto-fill', ['image' => UploadedFile::fake()->image('watch.jpg')], [...$headers, 'Accept' => 'application/json'])->assertOk();
        $this->assertLastPromptLanguage(code: self::DEFAULT_LANGUAGE);

        $this->post($prefix.'analyze-image-auto-fill', ['image' => UploadedFile::fake()->image('watch.jpg'), 'langCode' => self::OTHER_LANGUAGE], [...$headers, 'Accept' => 'application/json'])->assertOk();
        $this->assertLastPromptLanguage(code: self::OTHER_LANGUAGE);

        $this->postJson($prefix.'generate-title-suggestions', ['keywords' => self::ITEM_NAME, 'langCode' => self::OTHER_LANGUAGE], $headers)->assertOk();
        $this->assertLastPromptLanguage(code: self::OTHER_LANGUAGE);
    }

    #[DataProvider('v6Prefixes')]
    public function test_v6_sections_reject_a_language_that_is_not_active(string $actor, string $prefix): void
    {
        $headers = $this->v6Headers(actor: $actor);

        foreach (['shipping-policy-auto-fill', 'auction-info-auto-fill', 'general-setup-auto-fill', 'seo-section-auto-fill', 'setup-auto-fill', 'title-auto-fill', 'description-auto-fill'] as $endpoint) {
            $this->postJson($prefix.$endpoint, [...$this->sectionInput(), 'langCode' => self::INACTIVE_LANGUAGE], $headers)
                ->assertStatus(422)
                ->assertJsonPath('message', translate('Please choose a valid language'));
        }

        $this->assertSame([], $this->prompts);
    }

    public static function sectionTemplates(): array
    {
        return [
            'shipping policy' => [AuctionShippingPolicyTemplate::class],
            'auction info' => [AuctionInfoTemplate::class],
            'seo section' => [AuctionSeoSectionTemplate::class],
            'general setup' => [AuctionGeneralSetupTemplate::class],
            'setup' => [AuctionSetupTemplate::class],
        ];
    }

    #[DataProvider('sectionTemplates')]
    public function test_auction_section_prompts_name_the_requested_language(string $templateClass): void
    {
        $prompt = (new $templateClass)->build(context: self::ITEM_NAME, language: 'Bengali', description: self::ITEM_DESCRIPTION);

        $this->assertStringContainsString('Bengali', $prompt);
    }

    private function sectionInput(): array
    {
        return ['name' => self::ITEM_NAME, 'description' => self::ITEM_DESCRIPTION];
    }

    private function actingAsPanelUser(string $guard): self
    {
        $user = match ($guard) {
            'admin' => Admin::query()->where('admin_role_id', 1)->orderBy('id')->firstOrFail(),
            'seller' => Seller::query()->where('status', 'approved')->orderBy('id')->firstOrFail(),
            default => $this->customer(),
        };

        return $this->actingAs($user, $guard)->withSession(['local' => self::DEFAULT_LANGUAGE]);
    }

    private function v6Headers(string $actor): array
    {
        if ($actor === 'customer') {
            return $this->actingAsCustomer(customer: $this->customer());
        }

        $seller = Seller::query()->where('status', 'approved')->orderBy('id')->firstOrFail();
        $seller->forceFill(['auth_token' => Str::random(50)])->save();

        return $this->sellerHeaders(seller: $seller);
    }

    private function customer(): User
    {
        return $this->requireFixture(User::query()->where('id', '>', 0)->where('is_active', 1)->orderBy('id')->first(), 'active customer');
    }

    private function assertLastPromptLanguage(string $code): void
    {
        $this->assertNotEmpty($this->prompts, 'the AI provider was never called');

        $languageService = app(LanguageService::class);
        $expected = $languageService->getLanguageName(code: $code);
        $unexpected = $languageService->getLanguageName(code: $code === self::DEFAULT_LANGUAGE ? self::OTHER_LANGUAGE : self::DEFAULT_LANGUAGE);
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
        return match (true) {
            str_contains($prompt, '"titles"') => json_encode(['titles' => ['পিতলের পকেট ঘড়ি', 'পুরনো পকেট ঘড়ি', 'ভিনটেজ ঘড়ি', 'সংগ্রহযোগ্য ঘড়ি']]),
            str_contains($prompt, '"return_policy"') && ! str_contains($prompt, '"item_condition"') => json_encode(['shipping_fee' => 5, 'return_policy' => 'সাত দিনের মধ্যে ফেরত']),
            str_contains($prompt, '"entry_fee"') => json_encode([
                'entry_fee' => 1,
                'starting_price' => 50,
                'minimum_increment_amount' => 2,
                'maximum_decrement_amount' => 5,
                'tax_names' => [],
                'start_time' => now()->addHours(2)->format('Y-m-d H:00:00'),
                'end_time' => now()->addDays(4)->format('Y-m-d H:00:00'),
                'tags' => ['পকেট ঘড়ি', 'পিতল'],
            ]),
            str_contains($prompt, 'meta_title') => json_encode([
                'meta_title' => 'পিতলের পকেট ঘড়ি',
                'meta_description' => 'পুরনো পিতলের পকেট ঘড়ি',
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
            ]),
            str_contains($prompt, 'HTML') => '<p>পিতলের পকেট ঘড়ি</p>',
            default => 'পিতলের পকেট ঘড়ি',
        };
    }
}
