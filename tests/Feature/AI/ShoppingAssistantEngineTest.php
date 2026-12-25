<?php

namespace Tests\Feature\AI;

use App\Enums\BusinessModule;
use App\Models\Brand;
use App\Models\FlashDeal;
use App\Models\Product;
use App\Services\New\Language\LanguageService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Tools\Request as ToolRequest;
use Modules\AI\AIProviders\AIProviderManager;
use Modules\AI\app\Events\ShoppingAssistantTurnRequestedEvent;
use Modules\AI\app\Models\AiChatSession;
use Modules\AI\app\Models\AISetting;
use Modules\AI\app\Services\ShoppingAssistant\AgentLoopService;
use Modules\AI\app\Services\ShoppingAssistant\CartSelectionContext;
use Modules\AI\app\Services\ShoppingAssistant\QueryGuardService;
use Modules\AI\app\Services\ShoppingAssistant\ShownProductStore;
use Modules\AI\app\Storefronts\RetailShoppingStorefront;
use Modules\AI\app\Tools\AddToCartTool;
use Modules\AI\app\Tools\CheckoutTool;
use Modules\AI\app\Tools\UpdateCartQuantityTool;
use Tests\Feature\Concerns\PinsActiveLanguages;
use Tests\TestCase;

class ShoppingAssistantEngineTest extends TestCase
{
    use DatabaseTransactions;
    use PinsActiveLanguages;

    private const RETAIL_TOOL_NAMES = [
        'search_products',
        'get_similar_products',
        'add_to_cart',
        'update_cart_quantity',
        'go_to_checkout',
        'recall_shown_products',
        'search_offers',
        'list_vendors',
        'list_brands',
    ];

    private array $languageFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        foreach (glob(base_path('resources/lang/*/{new-messages,lang,messages}.php'), GLOB_BRACE) ?: [] as $path) {
            $this->languageFiles[$path] = (string) file_get_contents($path);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->languageFiles as $path => $contents) {
            if (file_get_contents($path) !== $contents) {
                file_put_contents($path, $contents);
            }
        }

        parent::tearDown();
    }

    public function test_retail_system_prompt_is_byte_identical_to_the_captured_copy(): void
    {
        $captured = file_get_contents(__DIR__.'/fixtures/retail-shopping-system-prompt.txt');

        $this->assertSame($captured, app(RetailShoppingStorefront::class)->systemPrompt(language: 'English'));
    }

    public function test_retail_storefront_lists_its_nine_tools_in_order(): void
    {
        $storefront = app(RetailShoppingStorefront::class);

        $this->assertSame(BusinessModule::RETAIL, $storefront->businessModule());
        $this->assertSame(self::RETAIL_TOOL_NAMES, array_map(fn ($tool) => $tool->name(), $storefront->tools()));
    }

    public function test_response_cache_is_keyed_by_business_module(): void
    {
        $this->fakeActiveProvider();
        AnonymousAgent::fake(['retail', 'wholesale']);
        $agentLoop = app(AgentLoopService::class);

        foreach ([BusinessModule::RETAIL, BusinessModule::WHOLESALE, BusinessModule::RETAIL, BusinessModule::WHOLESALE] as $module) {
            $result = $agentLoop->run(history: [], newMessage: 'show me phones', systemPrompt: '', tools: [], businessModule: $module);

            $this->assertSame($module, $result['reply']);
        }
    }

    public function test_a_cached_reply_is_dropped_when_a_product_or_brand_is_saved(): void
    {
        $this->fakeActiveProvider();
        AnonymousAgent::fake(['first answer', 'after product save', 'after brand save']);
        $agentLoop = app(AgentLoopService::class);
        $ask = fn (): string => $agentLoop->run(history: [], newMessage: 'show me phones', systemPrompt: '', tools: [], businessModule: BusinessModule::RETAIL)['reply'];

        $this->assertSame('first answer', $ask());
        $this->assertSame('first answer', $ask());

        $product = Product::query()->withoutGlobalScopes()->findOrFail($this->seedActiveProduct(businessModule: BusinessModule::RETAIL));
        $product->forceFill(['unit_price' => (float) $product->unit_price + 1])->save();

        $this->assertSame('after product save', $ask());
        $this->assertSame('after product save', $ask());

        Brand::query()->create(['name' => 'Assistant engine brand', 'status' => 1]);

        $this->assertSame('after brand save', $ask());
    }

    public function test_a_turn_that_ran_a_cart_tool_is_never_reused_for_another_shopper(): void
    {
        $variantProductId = $this->seedActiveProduct(businessModule: BusinessModule::RETAIL, colors: ['#FF0000', '#000080']);
        $plainProductId = $this->seedActiveProduct(businessModule: BusinessModule::RETAIL);
        $scenarios = [
            'empty_cart' => [CheckoutTool::class, []],
            'not_in_cart' => [UpdateCartQuantityTool::class, ['product_id' => $plainProductId, 'quantity' => 2]],
            'needs_selection' => [AddToCartTool::class, ['product_id' => $variantProductId, 'buy_now' => false]],
        ];

        foreach ($scenarios as $expectedStatus => [$toolClass, $arguments]) {
            $this->fakeActiveProvider();
            $statuses = [];
            $turnFor = function (string $guestId) use ($toolClass, $arguments, &$statuses): string {
                app(CartSelectionContext::class)->set(customer: null, guestId: $guestId, selections: null);
                $statuses[] = json_decode(app($toolClass)->handle(new ToolRequest($arguments)), true)['status'] ?? null;

                return 'reply for '.$guestId;
            };
            AnonymousAgent::fake([fn () => $turnFor('shopper-a-'.$expectedStatus), fn () => $turnFor('shopper-b-'.$expectedStatus)]);
            $agentLoop = app(AgentLoopService::class);
            $ask = fn (): string => $agentLoop->run(history: [], newMessage: 'cart turn '.$expectedStatus, systemPrompt: 'prompt', tools: [], businessModule: BusinessModule::RETAIL)['reply'];

            $this->assertSame('reply for shopper-a-'.$expectedStatus, $ask(), $expectedStatus);
            $this->assertSame('reply for shopper-b-'.$expectedStatus, $ask(), $expectedStatus);
            $this->assertSame([$expectedStatus, $expectedStatus], $statuses, $expectedStatus);
        }
    }

    public function test_a_reply_is_keyed_by_the_system_prompt(): void
    {
        $this->fakeActiveProvider();
        AnonymousAgent::fake(['retail prompt answer', 'other prompt answer']);
        $agentLoop = app(AgentLoopService::class);
        $ask = fn (string $systemPrompt): string => $agentLoop->run(history: [], newMessage: 'show me phones', systemPrompt: $systemPrompt, tools: [], businessModule: BusinessModule::RETAIL)['reply'];

        $this->assertSame('retail prompt answer', $ask('first prompt'));
        $this->assertSame('other prompt answer', $ask('second prompt'));
        $this->assertSame('retail prompt answer', $ask('first prompt'));
    }

    public function test_a_cached_reply_is_dropped_when_a_promotion_is_saved(): void
    {
        $this->fakeActiveProvider();
        AnonymousAgent::fake(['before promotion', 'after promotion']);
        $agentLoop = app(AgentLoopService::class);
        $ask = fn (): string => $agentLoop->run(history: [], newMessage: 'any deals today', systemPrompt: '', tools: [], businessModule: BusinessModule::RETAIL)['reply'];

        $this->assertSame('before promotion', $ask());
        $this->assertSame('before promotion', $ask());

        FlashDeal::query()->create(['title' => 'Assistant engine deal', 'status' => 0, 'deal_type' => 'flash_deal', 'start_date' => now(), 'end_date' => now()->addDay()]);

        $this->assertSame('after promotion', $ask());
    }

    public function test_a_follow_up_reply_is_cached_per_shopper_locale(): void
    {
        $this->fakeActiveProvider();
        AnonymousAgent::fake(['english answer', 'bangla answer']);
        $agentLoop = app(AgentLoopService::class);
        $history = [['role' => 'user', 'content' => 'hi'], ['role' => 'assistant', 'content' => 'hello']];
        $ask = fn (): string => $agentLoop->run(history: $history, newMessage: 'show me phones', systemPrompt: '', tools: [], businessModule: BusinessModule::RETAIL)['reply'];

        app()->setLocale('en');
        $this->assertSame('english answer', $ask());

        app()->setLocale('bn');
        $this->assertSame('bangla answer', $ask());

        app()->setLocale('en');
        $this->assertSame('english answer', $ask());
    }

    public function test_recall_keeps_only_active_retail_products(): void
    {
        $retailId = $this->seedActiveProduct(businessModule: BusinessModule::RETAIL);
        $wholesaleId = $this->seedActiveProduct(businessModule: BusinessModule::WHOLESALE);
        $inactiveId = $this->seedActiveProduct(businessModule: BusinessModule::RETAIL, status: 0);

        $activeIds = app(RetailShoppingStorefront::class)->getActiveProductIds(productIds: [$retailId, $wholesaleId, $inactiveId]);

        $this->assertSame([$retailId], $activeIds);
    }

    public function test_turn_hands_the_storefront_tools_module_and_prompt_to_the_agent(): void
    {
        $storefront = app(RetailShoppingStorefront::class);
        $retailId = $this->seedActiveProduct(businessModule: BusinessModule::RETAIL);
        $wholesaleId = $this->seedActiveProduct(businessModule: BusinessModule::WHOLESALE);
        $session = AiChatSession::query()->create(['guest_id' => 'guest-engine', 'locale' => 'en', 'last_activity_at' => now()]);
        $shownProducts = array_map(fn ($id) => ['id' => $id, 'name' => 'Product '.$id], [$retailId, $wholesaleId]);
        $session->messages()->create(['role' => 'assistant', 'content' => 'Here you go', 'meta' => ['products' => $shownProducts]]);

        $captured = [];
        $this->mock(AgentLoopService::class)
            ->shouldReceive('run')
            ->once()
            ->andReturnUsing(function (array $history, string $newMessage, string $systemPrompt, array $tools, string $businessModule) use (&$captured) {
                $captured = compact('systemPrompt', 'tools', 'businessModule');

                return ['reply' => 'Sure [id: 12]', 'products' => [], 'tools_used' => [], 'actions' => []];
            });

        $turn = new ShoppingAssistantTurnRequestedEvent(sessionId: $session->id, content: 'show me phones', imageUrl: null, storefront: $storefront);
        event($turn);

        $this->assertSame(['reply' => 'Sure', 'intent' => 'smalltalk', 'products' => [], 'actions' => []], $turn->result);
        $this->assertSame(BusinessModule::RETAIL, $captured['businessModule']);
        $this->assertSame(self::RETAIL_TOOL_NAMES, array_map(fn ($tool) => $tool->name(), $captured['tools']));
        $this->assertStringStartsWith($storefront->systemPrompt(language: 'English')."\n\nINTERNAL CONTEXT", $captured['systemPrompt']);
        $this->assertSame([$retailId], array_column(app(ShownProductStore::class)->all(), 'id'));
        $this->assertSame('show me phones', $session->refresh()->title);
    }

    public function test_the_system_prompt_asks_for_replies_in_the_given_language(): void
    {
        app()->setLocale('bn');
        $prompt = app(RetailShoppingStorefront::class)->systemPrompt(language: 'Bengali');

        $this->assertStringContainsString('always reply in Bengali.', $prompt);
        $this->assertStringContainsString('Always reply in Bengali.', $prompt);
        $this->assertStringContainsString(QueryGuardService::offTopicFallback(), $prompt);
        $this->assertStringNotContainsString(QueryGuardService::OFF_TOPIC_FALLBACK_EN, $prompt);
        $this->assertStringNotContainsString('reply in English', $prompt);
    }

    public function test_a_turn_asks_the_agent_to_reply_in_the_shopper_locale(): void
    {
        foreach (['bn', 'ar', 'es', 'hi', 'en'] as $locale) {
            $languageName = (string) app(LanguageService::class)->getLanguageName(code: $locale);
            app()->setLocale($locale);
            $storefront = app(RetailShoppingStorefront::class);
            $session = AiChatSession::query()->create(['guest_id' => 'guest-locale-'.$locale, 'locale' => $locale, 'last_activity_at' => now()]);

            $captured = null;
            $this->mock(AgentLoopService::class)
                ->shouldReceive('run')
                ->once()
                ->andReturnUsing(function (array $history, string $newMessage, string $systemPrompt) use (&$captured) {
                    $captured = $systemPrompt;

                    return ['reply' => 'ok', 'products' => [], 'tools_used' => [], 'actions' => []];
                });

            event(new ShoppingAssistantTurnRequestedEvent(sessionId: $session->id, content: 'show me phones', imageUrl: null, storefront: $storefront));

            $this->assertStringStartsWith($storefront->systemPrompt(language: $languageName), (string) $captured, $locale);
            $this->assertStringContainsString('always reply in '.$languageName.'.', (string) $captured, $locale);
            $this->assertSame($locale === 'en', str_contains((string) $captured, 'reply in English'), $locale);
        }
    }

    public function test_a_storefront_turn_replies_in_the_language_the_shopper_picked(): void
    {
        $this->activateLanguages(codes: ['ar', 'bn']);

        foreach (['ar', 'bn', 'en'] as $locale) {
            $languageName = (string) app(LanguageService::class)->getLanguageName(code: $locale);
            app()->setLocale('en');

            $captured = null;
            $this->mock(AgentLoopService::class)
                ->shouldReceive('run')
                ->once()
                ->andReturnUsing(function (array $history, string $newMessage, string $systemPrompt) use (&$captured) {
                    $captured = $systemPrompt;

                    return ['reply' => 'ok', 'products' => [], 'tools_used' => [], 'actions' => []];
                });

            $this->withSession(['local' => $locale]);
            $started = $this->postJson('ai/assistant/sessions')->assertCreated();
            $session = $started->json('session');
            $this->assertSame($locale, $session['locale']);

            app()->setLocale('en');
            $this->postJson('ai/assistant/sessions/'.$session['id'].'/message', ['message' => 'show me phones', 'guest_id' => $started->json('guest_id')])->assertOk();

            $this->assertStringContainsString('always reply in '.$languageName.'.', (string) $captured, $locale);
        }
    }

    public function test_prune_command_removes_stale_guest_and_empty_sessions_only(): void
    {
        $staleGuest = AiChatSession::query()->create(['guest_id' => 'stale', 'locale' => 'en', 'last_activity_at' => now()->subDays(40)]);
        $staleGuest->messages()->create(['role' => 'user', 'content' => 'hi']);
        $staleCustomer = AiChatSession::query()->create(['customer_id' => 1, 'locale' => 'en', 'last_activity_at' => now()->subDays(40)]);
        $staleCustomer->messages()->create(['role' => 'user', 'content' => 'hi']);
        $emptyOld = AiChatSession::query()->create(['customer_id' => 1, 'locale' => 'en']);
        $emptyOld->forceFill(['created_at' => now()->subDays(2)])->save();
        $activeGuest = AiChatSession::query()->create(['guest_id' => 'active', 'locale' => 'en', 'last_activity_at' => now()]);
        $activeGuest->messages()->create(['role' => 'user', 'content' => 'hi']);

        $this->artisan('ai:prune-chat-sessions')->assertSuccessful();

        $this->assertNull(AiChatSession::query()->find($staleGuest->id));
        $this->assertNull(AiChatSession::query()->find($emptyOld->id));
        $this->assertNotNull(AiChatSession::query()->find($staleCustomer->id));
        $this->assertNotNull(AiChatSession::query()->find($activeGuest->id));
    }

    private function seedActiveProduct(string $businessModule, int $status = 1, array $colors = []): int
    {
        return DB::table('products')->insertGetId([
            'colors' => json_encode($colors),
            'choice_options' => json_encode([]),
            'business_module' => $businessModule,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => 'Assistant engine product',
            'slug' => 'assistant-engine-product-'.uniqid(),
            'product_type' => 'physical',
            'status' => $status,
            'request_status' => 1,
            'brand_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function fakeActiveProvider(): void
    {
        $this->mock(AIProviderManager::class)
            ->shouldReceive('getActiveAIProvider')
            ->andReturn((new AISetting)->forceFill(['ai_name' => 'openai', 'api_key' => 'test-key', 'organization_id' => null]));
    }
}
