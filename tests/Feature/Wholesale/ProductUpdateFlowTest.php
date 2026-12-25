<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Product;
use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Wholesale\app\Models\ProductFaq;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Modules\Wholesale\app\Utils\ProductWizardFormState;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class ProductUpdateFlowTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresWholesaleAddon;

    private const PANEL_ADMIN = 'admin';

    private const PANEL_VENDOR = 'vendor';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function faqs_saved_through_the_update_wizard_are_listed_on_the_product_view(): void
    {
        $product = $this->wholesaleProduct(addedBy: ProductWholesaleService::ADDED_BY_SELLER);
        $flow = $this->openEditWizard(product: $product);
        $payload = [...$flow['payload'], 'faq' => $this->faqRows(defaultLanguage: $flow['defaultLanguage'])];

        $this->actingAsAdmin()
            ->post(route('admin.wholesale.products.step-update', $product->id), [
                'step' => ProductWizardFormState::STEP_FAQ_SEO,
                'token' => $flow['token'],
                'form_state' => http_build_query($payload),
            ])
            ->assertOk();

        $this->actingAsAdmin()
            ->post(route('admin.wholesale.products.update', $product->id), [...$payload, 'token' => $flow['token']])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.wholesale.products.view.overview', $product->id));

        $this->assertSame(
            ['Is the carton sealed?', 'Can I mix sizes?'],
            ProductFaq::query()->where('product_id', $product->id)->orderBy('priority')->pluck('question')->all(),
        );

        $review = $this->actingAsAdmin()
            ->get(route('admin.wholesale.products.view.faq-review', $product->id))
            ->assertOk();

        $this->assertSame(2, $review->viewData('faqs')->total());
        $review->assertSee('Is the carton sealed?')->assertSee('Can I mix sizes?');
    }

    #[Test]
    public function an_faq_added_on_the_admin_edit_of_a_product_without_faqs_is_saved(): void
    {
        $this->assertFaqAddedOnEditIsSaved(panel: self::PANEL_ADMIN, addedBy: ProductWholesaleService::ADDED_BY_ADMIN);
    }

    #[Test]
    public function an_faq_added_on_the_vendor_edit_of_a_product_without_faqs_is_saved(): void
    {
        $this->assertFaqAddedOnEditIsSaved(panel: self::PANEL_VENDOR, addedBy: ProductWholesaleService::ADDED_BY_SELLER);
    }

    #[Test]
    public function a_vendor_update_returns_to_the_product_view_and_offers_no_gallery_copy(): void
    {
        $product = $this->wholesaleProduct(addedBy: ProductWholesaleService::ADDED_BY_SELLER);
        $flow = $this->openEditWizard(product: $product, panel: self::PANEL_VENDOR);

        $this->assertStringNotContainsString('Add information from gallery', $flow['html']);

        $this->actingAsPanel(panel: self::PANEL_VENDOR, product: $product)
            ->post(route('vendor.wholesale.products.update', $product->id), [...$flow['payload'], 'token' => $flow['token']])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('vendor.wholesale.products.view.overview', $product->id));
    }

    #[Test]
    public function returning_to_the_update_wizard_lists_the_draft_faqs_instead_of_the_stored_ones(): void
    {
        $product = $this->wholesaleProduct(addedBy: ProductWholesaleService::ADDED_BY_ADMIN);
        ProductFaq::query()->create(['product_id' => $product->id, 'question' => 'Stored question?', 'answer' => 'Stored answer.', 'priority' => 1, 'status' => 1]);
        $flow = $this->openEditWizard(product: $product);
        $draftFaqs = [['lang' => [$flow['defaultLanguage']], 'question' => ['Draft question?'], 'answer' => ['Draft answer.'], 'priority' => 4, 'status' => 0]];

        $this->actingAsAdmin()
            ->post(route('admin.wholesale.products.step-update', $product->id), [
                'step' => ProductWizardFormState::STEP_FAQ_SEO,
                'token' => $flow['token'],
                'form_state' => http_build_query([...$flow['payload'], 'faq' => $draftFaqs]),
            ])
            ->assertOk();

        $faqs = $this->actingAsAdmin()
            ->get(route('admin.wholesale.products.edit', ['id' => $product->id, 'step' => 4, 'token' => $flow['token']]))
            ->assertOk()
            ->viewData('faqs');

        $this->assertCount(1, $faqs);
        $this->assertSame(4, $faqs[0]['priority']);
        $this->assertFalse($faqs[0]['status']);
        $this->assertSame(['question' => 'Draft question?', 'answer' => 'Draft answer.'], $faqs[0]['locales'][$flow['defaultLanguage']]);
    }

    #[Test]
    public function the_update_wizard_offers_no_gallery_copy_while_the_add_wizard_does(): void
    {
        $product = $this->wholesaleProduct(addedBy: ProductWholesaleService::ADDED_BY_ADMIN);
        $galleryButton = 'Add information from gallery';

        $this->followingRedirects()->actingAsAdmin()
            ->get(route('admin.wholesale.products.edit', $product->id))
            ->assertOk()
            ->assertDontSee($galleryButton);

        $this->followingRedirects()->actingAsAdmin()
            ->get(route('admin.wholesale.products.add'))
            ->assertOk()
            ->assertSee($galleryButton);
    }

    private function assertFaqAddedOnEditIsSaved(string $panel, string $addedBy): void
    {
        $product = $this->wholesaleProduct(addedBy: $addedBy, withoutFaqs: true);
        $flow = $this->openEditWizard(product: $product, panel: $panel);
        $payload = [...$flow['payload'], 'faq' => [$this->faqRowInEveryLanguage(languages: $flow['languages'], defaultLanguage: $flow['defaultLanguage'])]];

        $this->assertSame([], $this->actingAsPanel(panel: $panel, product: $product)
            ->get(route($panel.'.wholesale.products.edit', ['id' => $product->id, 'step' => 4, 'token' => $flow['token']]))
            ->viewData('faqs'));

        $this->actingAsPanel(panel: $panel, product: $product)
            ->post(route($panel.'.wholesale.products.step-update', $product->id), [
                'step' => ProductWizardFormState::STEP_FAQ_SEO,
                'token' => $flow['token'],
                'form_state' => http_build_query($payload),
            ])
            ->assertOk();

        $this->actingAsPanel(panel: $panel, product: $product)
            ->post(route($panel.'.wholesale.products.update', $product->id), [...$payload, 'token' => $flow['token']])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route($panel.'.wholesale.products.view.overview', $product->id));

        $faq = ProductFaq::query()->where('product_id', $product->id)->sole();

        $this->assertSame('Is the carton sealed?', $faq->getRawOriginal('question'));
        $this->assertSame(1, (int) $faq->priority);
        $this->assertTrue((bool) $faq->status);

        $review = $this->actingAsPanel(panel: $panel, product: $product)
            ->get(route($panel.'.wholesale.products.view.faq-review', $product->id))
            ->assertOk();

        $this->assertSame(1, $review->viewData('faqs')->total());
        $review->assertSee('Is the carton sealed?');
    }

    private function faqRowInEveryLanguage(array $languages, string $defaultLanguage): array
    {
        $row = ['lang' => [], 'question' => [], 'answer' => [], 'priority' => '1', 'status' => '1'];

        foreach ($languages as $language) {
            $row['lang'][] = $language;
            $row['question'][] = $language === $defaultLanguage ? 'Is the carton sealed?' : '';
            $row['answer'][] = $language === $defaultLanguage ? 'Yes, every carton ships sealed.' : '';
        }

        return $row;
    }

    private function openEditWizard(Product $product, string $panel = self::PANEL_ADMIN): array
    {
        $response = $this->followingRedirects()->actingAsPanel(panel: $panel, product: $product)
            ->get(route($panel.'.wholesale.products.edit', $product->id))
            ->assertOk();

        parse_str((string) $response->viewData('formState'), $payload);

        return [
            'token' => (string) $response->viewData('token'),
            'payload' => [...$payload, 'existing_images' => array_column($response->viewData('galleryImages'), 'name')],
            'defaultLanguage' => (string) $response->viewData('defaultLanguage'),
            'languages' => (array) $response->viewData('languages'),
            'html' => (string) $response->getContent(),
        ];
    }

    private function faqRows(string $defaultLanguage): array
    {
        return [
            ['lang' => [$defaultLanguage], 'question' => ['Is the carton sealed?'], 'answer' => ['Yes, every carton ships sealed.'], 'priority' => 1, 'status' => 1],
            ['lang' => [$defaultLanguage], 'question' => ['Can I mix sizes?'], 'answer' => ['Yes, sizes can be mixed in one order.'], 'priority' => 2, 'status' => 1],
        ];
    }

    private function wholesaleProduct(string $addedBy, bool $withoutFaqs = false): Product
    {
        return $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::WHOLESALE)
                ->where('added_by', $addedBy)
                ->whereHas('wholesaleDetail')
                ->whereNotIn('images', ['', '[]'])
                ->when($withoutFaqs, fn ($query) => $query->whereNotIn('id', ProductFaq::query()->select('product_id')))
                ->orderBy('id')
                ->first(),
            'wholesale product added by '.$addedBy,
        );
    }

    private function actingAsPanel(string $panel, Product $product): static
    {
        if ($panel === self::PANEL_ADMIN) {
            return $this->actingAsAdmin();
        }

        $vendor = $this->requireFixture(Seller::query()->find($product->user_id), 'vendor owning product '.$product->id);

        $this->applyHttpViewSettings();

        return $this->actingAs($vendor, 'seller')->withSession(['local' => 'en']);
    }

    private function actingAsAdmin(): static
    {
        $admin = $this->requireFixture(
            Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(),
            'master admin',
        );

        $this->applyHttpViewSettings();

        return $this->actingAs($admin, 'admin')->withSession(['local' => 'en']);
    }

    private function rememberLanguageFiles(): void
    {
        foreach ([...(glob(base_path('resources/lang/*/{messages,new-messages}.php'), GLOB_BRACE) ?: []), getBaseLanguageMessagesPath()] as $path) {
            $this->languageFiles[$path] = (string) file_get_contents($path);
        }
    }

    private function restoreLanguageFiles(): void
    {
        foreach ($this->languageFiles as $path => $contents) {
            if (is_file($path) && file_get_contents($path) !== $contents) {
                file_put_contents($path, $contents);
            }
        }
    }
}
