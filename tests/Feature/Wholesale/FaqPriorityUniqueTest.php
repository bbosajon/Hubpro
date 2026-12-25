<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Modules\Wholesale\app\Models\ProductFaq;
use Modules\Wholesale\app\Services\Product\FaqService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Modules\Wholesale\app\Utils\ProductWizardFormState;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class FaqPriorityUniqueTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresWholesaleAddon;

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
    public function editing_a_faq_onto_a_priority_another_faq_of_the_product_uses_is_rejected(): void
    {
        $product = $this->wholesaleProduct();
        $first = $this->storeFaq(product: $product, priority: 1);
        $this->storeFaq(product: $product, priority: 2);

        $this->updateFaq(faq: $first, priority: 2)
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'priority');

        $this->assertSame(1, (int) $first->refresh()->priority);
    }

    #[Test]
    public function editing_a_faq_onto_a_free_priority_or_keeping_its_own_passes(): void
    {
        $product = $this->wholesaleProduct();
        $first = $this->storeFaq(product: $product, priority: 1);
        $this->storeFaq(product: $product, priority: 2);

        $this->updateFaq(faq: $first, priority: 1)->assertOk()->assertJsonPath('success', 1);
        $this->updateFaq(faq: $first, priority: 3)->assertOk()->assertJsonPath('success', 1);

        $this->assertSame(3, (int) $first->refresh()->priority);
    }

    #[Test]
    public function a_stored_duplicate_priority_can_still_be_kept_when_the_faq_is_edited(): void
    {
        $product = $this->wholesaleProduct();
        $first = $this->storeFaq(product: $product, priority: 1);
        $this->storeFaq(product: $product, priority: 1);

        $this->updateFaq(faq: $first, priority: 1)->assertOk()->assertJsonPath('success', 1);
    }

    #[Test]
    public function the_same_priority_on_another_product_does_not_conflict(): void
    {
        $product = $this->wholesaleProduct();
        $otherProduct = $this->wholesaleProduct(exceptId: $product->id);
        $faq = $this->storeFaq(product: $product, priority: 1);
        $this->storeFaq(product: $otherProduct, priority: 5);

        $this->updateFaq(faq: $faq, priority: 5)->assertOk()->assertJsonPath('success', 1);
    }

    #[Test]
    public function the_wizard_rejects_two_posted_faqs_sharing_a_priority(): void
    {
        $product = $this->wholesaleProduct();
        $flow = $this->openEditWizard(product: $product);
        $payload = [...$flow['payload'], 'faq' => [
            $this->faqRow(defaultLanguage: $flow['defaultLanguage'], question: 'Is the carton sealed?', priority: 1),
            $this->faqRow(defaultLanguage: $flow['defaultLanguage'], question: 'Can I mix sizes?', priority: 1),
        ]];

        $this->actingAsAdmin()
            ->postJson(route('admin.wholesale.products.step-update', $product->id), [
                'step' => ProductWizardFormState::STEP_FAQ_SEO,
                'token' => $flow['token'],
                'form_state' => http_build_query($payload),
            ])
            ->assertStatus(422)
            ->assertJsonFragment(['error_code' => 'faq.1.priority']);
    }

    #[Test]
    public function the_service_flags_only_the_repeated_posted_priorities(): void
    {
        $faqService = $this->app->make(FaqService::class);

        $this->assertSame([1, 3], $faqService->getRepeatedPriorityPositions(faqs: [
            ['priority' => 1],
            ['priority' => 1],
            ['priority' => 2],
            ['priority' => 1],
        ]));
        $this->assertSame([], $faqService->getRepeatedPriorityPositions(faqs: [['priority' => 1], ['priority' => 2], ['priority' => '']]));
    }

    #[Test]
    public function the_service_keeps_a_duplicate_the_product_already_stores(): void
    {
        $product = $this->wholesaleProduct();
        $this->storeFaq(product: $product, priority: 1);
        $this->storeFaq(product: $product, priority: 1);
        $faqService = $this->app->make(FaqService::class);

        $this->assertSame([], $faqService->getRepeatedPriorityPositions(faqs: [['priority' => 1], ['priority' => 1]], productId: $product->id));
        $this->assertSame([2], $faqService->getRepeatedPriorityPositions(faqs: [['priority' => 1], ['priority' => 1], ['priority' => 1]], productId: $product->id));
    }

    private function updateFaq(ProductFaq $faq, int $priority): TestResponse
    {
        return $this->actingAsAdmin()->postJson(route('admin.wholesale.products.faq.update', $faq->id), [
            'lang' => [getSystemDefaultLanguage()],
            'question' => ['Is the carton sealed?'],
            'answer' => ['Yes, every carton ships sealed.'],
            'priority' => $priority,
        ]);
    }

    private function storeFaq(Product $product, int $priority): ProductFaq
    {
        return ProductFaq::query()->create([
            'product_id' => $product->id,
            'question' => 'Question '.$priority,
            'answer' => 'Answer '.$priority,
            'priority' => $priority,
            'status' => 1,
        ]);
    }

    private function faqRow(string $defaultLanguage, string $question, int $priority): array
    {
        return ['lang' => [$defaultLanguage], 'question' => [$question], 'answer' => ['An answer.'], 'priority' => $priority, 'status' => 1];
    }

    private function openEditWizard(Product $product): array
    {
        $response = $this->followingRedirects()->actingAsAdmin()
            ->get(route('admin.wholesale.products.edit', $product->id))
            ->assertOk();

        parse_str((string) $response->viewData('formState'), $payload);

        return [
            'token' => (string) $response->viewData('token'),
            'payload' => [...$payload, 'existing_images' => array_column($response->viewData('galleryImages'), 'name')],
            'defaultLanguage' => (string) $response->viewData('defaultLanguage'),
        ];
    }

    private function wholesaleProduct(?int $exceptId = null): Product
    {
        return $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::WHOLESALE)
                ->where('added_by', ProductWholesaleService::ADDED_BY_ADMIN)
                ->whereHas('wholesaleDetail')
                ->whereNotIn('images', ['', '[]'])
                ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
                ->orderBy('id')
                ->first(),
            'in-house wholesale product',
        );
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
}
