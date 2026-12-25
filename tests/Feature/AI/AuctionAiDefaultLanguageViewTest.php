<?php

namespace Tests\Feature\AI;

use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\AI\Concerns\PinsDefaultContentLanguage;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class AuctionAiDefaultLanguageViewTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsDefaultContentLanguage;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const DEFAULT_LANGUAGE = 'bn';

    private const SECOND_LANGUAGE = 'ar';

    private const SECTION_BUTTON_CLASSES = [
        'auction-general-setup-generate',
        'auction-shipping-policy-generate',
        'auction-info-generate',
        'auction-seo-generate',
    ];

    private const SIDEBAR_BUTTON_IDS = [
        'auctionAnalyzeImageBtn',
        'auctionGenerateTitleBtn',
    ];

    private const STOREFRONT_MESSAGE_KEYS = [
        'regenerate', 'title-name-required', 'title-failed', 'title-error', 'description-name-required',
        'description-failed', 'description-error', 'general-setup-name-required', 'general-setup-failed',
        'general-setup-error', 'shipping-policy-name-required', 'shipping-policy-failed', 'shipping-policy-error',
        'auction-info-name-required', 'auction-info-failed', 'auction-info-error', 'seo-name-required',
        'seo-description-required', 'seo-failed', 'seo-error', 'image-required', 'image-analysis-failed',
        'image-analysis-error', 'titles-failed', 'no-titles', 'use', 'assistant', 'upload-analyze-image',
        'generate-product-title', 'generate-product', 'generating', 'generating-title', 'generating-description',
        'generating-general-setup', 'generating-shipping-policy', 'generating-auction-info',
        'generating-seo-section', 'generation-completed', 'keyword-required',
    ];

    private const TRANSLATED_MESSAGE_KEY = 'Failed to generate auction title';

    private const TRANSLATED_MESSAGE = 'নিলামের শিরোনাম তৈরি করা যায়নি';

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

    public function test_admin_auction_add_form_points_every_ai_section_at_the_default_language(): void
    {
        $this->assertSectionButtonsUseDefaultLanguage(sections: self::SECTION_BUTTON_CLASSES, html: $this->formHtml(
            response: $this->asAdmin()->get(route('admin.auction.products.add')),
        ));
    }

    public function test_admin_auction_edit_form_points_every_ai_section_at_the_default_language(): void
    {
        $auctionId = $this->seedAuction()->id;

        $this->assertSectionButtonsUseDefaultLanguage(sections: self::SECTION_BUTTON_CLASSES, html: $this->formHtml(
            response: $this->asAdmin()->get(route('admin.auction.products.edit', ['id' => $auctionId])),
        ));
    }

    public function test_admin_auction_recreate_form_points_the_auction_info_ai_at_the_default_language(): void
    {
        $auctionId = $this->seedAuction($this->endedAuction())->id;

        $this->assertSectionButtonsUseDefaultLanguage(sections: ['auction-info-generate'], html: $this->formHtml(
            response: $this->asAdmin()->get(route('admin.auction.products.recreate', ['id' => $auctionId])),
        ));
    }

    public function test_vendor_auction_add_form_points_every_ai_section_at_the_default_language(): void
    {
        $this->assertSectionButtonsUseDefaultLanguage(sections: self::SECTION_BUTTON_CLASSES, html: $this->formHtml(
            response: $this->asVendor()->get(route('vendor.auction.products.add')),
        ));
    }

    public function test_vendor_auction_edit_form_points_every_ai_section_at_the_default_language(): void
    {
        $auctionId = $this->seedAuction($this->vendorOwned())->id;

        $this->assertSectionButtonsUseDefaultLanguage(sections: self::SECTION_BUTTON_CLASSES, html: $this->formHtml(
            response: $this->asVendor()->get(route('vendor.auction.products.edit', ['id' => $auctionId])),
        ));
    }

    public function test_vendor_auction_recreate_form_points_the_auction_info_ai_at_the_default_language(): void
    {
        $auctionId = $this->seedAuction([...$this->vendorOwned(), ...$this->endedAuction()])->id;

        $this->assertSectionButtonsUseDefaultLanguage(sections: ['auction-info-generate'], html: $this->formHtml(
            response: $this->asVendor()->get(route('vendor.auction.products.recreate', ['id' => $auctionId])),
        ));
    }

    public static function themes(): array
    {
        return [
            'default' => ['default'],
            'theme_aster' => ['theme_aster'],
        ];
    }

    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function test_customer_auction_forms_point_every_ai_section_at_the_default_language(string $theme): void
    {
        $this->bootTheme(theme: $theme);

        foreach ($this->customerFormResponses() as $response) {
            $this->assertSectionButtonsUseDefaultLanguage(sections: self::SECTION_BUTTON_CLASSES, html: $this->formHtml(response: $response));
        }
    }

    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function test_customer_auction_forms_render_every_ai_message_in_the_default_language(string $theme): void
    {
        $this->translateForDefaultLanguage(key: self::TRANSLATED_MESSAGE_KEY, value: self::TRANSLATED_MESSAGE);
        $this->bootTheme(theme: $theme);

        foreach ($this->customerFormResponses() as $response) {
            $html = $response->assertOk()->getContent();

            foreach (self::STOREFRONT_MESSAGE_KEYS as $key) {
                $this->assertMatchesRegularExpression('/<span id="message-auction-ai-'.$key.'" data-text="[^"]+"><\/span>/', $html, "the {$key} AI message is missing");
            }

            $this->assertStringContainsString('<span id="message-auction-ai-title-failed" data-text="'.self::TRANSLATED_MESSAGE.'"></span>', $html);
        }
    }

    private function customerFormResponses(): array
    {
        $customer = $this->customer();
        $customerOwned = ['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $customer->id];

        return [
            $this->asCustomer(customer: $customer)->get(route('auction.acution-create-product')),
            $this->asCustomer(customer: $customer)->get(route('auction.auction-update-product', ['id' => $this->seedAuction($customerOwned)->id])),
            $this->asCustomer(customer: $customer)->get(route('auction.auction-recreate-product', ['id' => $this->seedAuction([...$customerOwned, ...$this->endedAuction()])->id])),
        ];
    }

    private function translateForDefaultLanguage(string $key, string $value): void
    {
        $messagesPath = base_path('resources/lang/'.self::DEFAULT_LANGUAGE.'/messages.php');

        writeLanguageMessagesFile(path: $messagesPath, messages: [...loadLanguageMessagesFile(path: $messagesPath), $key => $value]);
        RequestMemo::flush();
    }

    private function formHtml(TestResponse $response): string
    {
        $html = $response->assertOk()->getContent();

        $this->assertFormHasNoEnglishAssumption(html: $html);
        $this->assertSidebarButtonsUseDefaultLanguage(html: $html);

        return $html;
    }

    private function bootTheme(string $theme): void
    {
        $themePath = base_path('resources/themes/'.$theme);

        config(['app.theme' => $theme]);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function endedAuction(): array
    {
        return [
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::UNSOLD,
        ];
    }

    private function vendorOwned(): array
    {
        return [
            'owner_type' => OwnerType::SELLER,
            'owner_id' => $this->vendor()->id,
            'approval_status' => ApprovalStatus::APPROVED,
        ];
    }

    private function asAdmin(): self
    {
        return $this->actingAs(Admin::query()->where('admin_role_id', 1)->orderBy('id')->firstOrFail(), 'admin')
            ->withSession(['local' => self::DEFAULT_LANGUAGE]);
    }

    private function asVendor(): self
    {
        return $this->actingAs($this->vendor(), 'seller')->withSession(['local' => self::DEFAULT_LANGUAGE]);
    }

    private function asCustomer(User $customer): self
    {
        return $this->actingAs($customer, 'customer')->withSession(['local' => self::DEFAULT_LANGUAGE]);
    }

    private function vendor(): Seller
    {
        return Seller::query()->where('status', 'approved')->orderBy('id')->firstOrFail();
    }

    private function customer(): User
    {
        return $this->requireFixture(User::query()->where('id', '>', 0)->where('is_active', 1)->orderBy('id')->first(), 'active customer');
    }

    private function assertFormHasNoEnglishAssumption(string $html): void
    {
        $this->assertStringNotContainsString('data-lang="en"', $html);
        $this->assertStringNotContainsString('id="en_name"', $html);
        $this->assertStringContainsString('id="'.self::DEFAULT_LANGUAGE.'_name"', $html);

        preg_match_all('/data-lang="([^"]*)"/', $html, $matches);

        $this->assertNotEmpty($matches[1], 'the form rendered no AI buttons');
        $this->assertSame([], array_values(array_diff(array_unique($matches[1]), [self::DEFAULT_LANGUAGE, self::SECOND_LANGUAGE])));
    }

    private function assertSidebarButtonsUseDefaultLanguage(string $html): void
    {
        foreach (self::SIDEBAR_BUTTON_IDS as $buttonId) {
            $this->assertButtonTargetsDefaultLanguage(html: $html, pattern: '/<button\b[^>]*\bid="'.$buttonId.'"[^>]*>/s', button: $buttonId);
        }
    }

    private function assertSectionButtonsUseDefaultLanguage(array $sections, string $html): void
    {
        foreach ($sections as $section) {
            $this->assertButtonTargetsDefaultLanguage(html: $html, pattern: '/<button\b[^>]*\b'.preg_quote($section, '/').'\b[^>]*>/s', button: $section);
        }
    }

    private function assertButtonTargetsDefaultLanguage(string $html, string $pattern, string $button): void
    {
        preg_match_all($pattern, $html, $tags);

        $this->assertNotEmpty($tags[0], "the {$button} AI button is missing");

        foreach ($tags[0] as $tag) {
            $this->assertStringContainsString('data-lang="'.self::DEFAULT_LANGUAGE.'"', $tag, "the {$button} AI button does not target the default language");
        }
    }
}
