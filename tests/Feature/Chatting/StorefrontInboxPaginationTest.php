<?php

namespace Tests\Feature\Chatting;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Chatting;
use App\Models\DeliveryMan;
use App\Models\Seller;
use App\Models\Shop;
use App\Models\User;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class StorefrontInboxPaginationTest extends TestCase
{
    use DatabaseTransactions;

    private const DEFAULT_THEME = 'default';

    private const ASTER_THEME = 'theme_aster';

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/storefront-inbox-pagination-views';

    private const STUB_LAYOUTS = [
        self::DEFAULT_THEME => 'layouts/front-end/profile',
        self::ASTER_THEME => 'theme-views/layouts/profile',
    ];

    private array $languageFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        foreach (self::STUB_LAYOUTS as $layout) {
            if (is_file(self::STUB_VIEW_ROOT.'/'.$layout.'.blade.php')) {
                unlink(self::STUB_VIEW_ROOT.'/'.$layout.'.blade.php');
            }
        }

        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function themes(): array
    {
        return [
            'default' => [self::DEFAULT_THEME],
            'theme aster' => [self::ASTER_THEME],
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('themes')]
    public function test_inbox_renders_one_page_of_threads_newest_first_and_the_latest_messages(string $theme): void
    {
        $this->bootTheme(theme: $theme);

        $limit = $this->pageSize();
        $customer = $this->customer();
        $deliveryMen = [];

        for ($index = 1; $index <= $limit + 1; $index++) {
            $deliveryMen[$index] = $this->deliveryMan(name: 'Courier'.$index.'x');
            $this->deliveryManMessage(customer: $customer, deliveryMan: $deliveryMen[$index], message: 'Thread'.$index.'x');
        }

        $newest = $deliveryMen[$limit + 1];

        for ($index = 1; $index <= $limit + 2; $index++) {
            $this->deliveryManMessage(customer: $customer, deliveryMan: $newest, message: 'Message'.$index.'x');
        }

        $html = $this->actingAs($customer, 'customer')
            ->get(route('chat', ['type' => 'delivery-man']))
            ->assertOk()
            ->getContent();

        $this->assertSame($limit, substr_count($html, 'get-ajax-message-view'));
        $this->assertStringContainsString('Courier'.($limit + 1).'x', $html);
        $this->assertStringNotContainsString('Courier1x', $html);
        $this->assertMatchesRegularExpression('/data-thread-panel[^>]*data-has-more="1"/', $html);

        $this->assertStringContainsString('Message'.($limit + 2).'x', $html);
        $this->assertStringNotContainsString('Message1x', $html);
        $this->assertMatchesRegularExpression('/id="chatting-messages-section"[^>]*data-has-more="1"/', $html);
    }

    #[RunInSeparateProcess]
    #[DataProvider('themes')]
    public function test_thread_list_loads_the_next_page_through_the_inbox_route(string $theme): void
    {
        $this->bootTheme(theme: $theme);

        $limit = $this->pageSize();
        $customer = $this->customer();

        for ($index = 1; $index <= $limit + 1; $index++) {
            $this->deliveryManMessage(customer: $customer, deliveryMan: $this->deliveryMan(name: 'Courier'.$index.'x'), message: 'Thread'.$index.'x');
        }

        $response = $this->actingAs($customer, 'customer')
            ->getJson(route('chat', ['type' => 'delivery-man', 'page' => 2]))
            ->assertOk()
            ->assertJsonPath('hasMore', false);

        $this->assertStringContainsString('Courier1x', $response->json('html'));
        $this->assertSame(1, substr_count($response->json('html'), 'get-ajax-message-view'));
        $this->assertStringNotContainsString(' active ', $response->json('html'));
    }

    #[RunInSeparateProcess]
    #[DataProvider('themes')]
    public function test_thread_search_runs_server_side_beyond_the_loaded_page(string $theme): void
    {
        $this->bootTheme(theme: $theme);

        $limit = $this->pageSize();
        $customer = $this->customer();
        $this->deliveryManMessage(customer: $customer, deliveryMan: $this->deliveryMan(name: 'Zebulonx'), message: 'Oldestx');

        for ($index = 1; $index <= $limit; $index++) {
            $this->deliveryManMessage(customer: $customer, deliveryMan: $this->deliveryMan(name: 'Courier'.$index.'x'), message: 'Thread'.$index.'x');
        }

        $response = $this->actingAs($customer, 'customer')
            ->getJson(route('chat', ['type' => 'delivery-man', 'search' => 'Zebulon']))
            ->assertOk()
            ->assertJsonPath('hasMore', false);

        $this->assertStringContainsString('Zebulonx', $response->json('html'));
        $this->assertSame(1, substr_count($response->json('html'), 'get-ajax-message-view'));
    }

    #[RunInSeparateProcess]
    #[DataProvider('themes')]
    public function test_conversation_scrolls_back_to_older_messages(string $theme): void
    {
        $this->bootTheme(theme: $theme);

        $limit = $this->pageSize();
        $customer = $this->customer();
        $deliveryMan = $this->deliveryMan(name: 'Courierx');

        for ($index = 1; $index <= $limit + 1; $index++) {
            $this->deliveryManMessage(customer: $customer, deliveryMan: $deliveryMan, message: 'Message'.$index.'x');
        }

        $latest = $this->actingAs($customer, 'customer')
            ->getJson(route('messages', ['delivery_man_id' => $deliveryMan->id]))
            ->assertOk()
            ->assertJsonPath('hasMore', true);

        $this->assertStringContainsString('Message'.($limit + 1).'x', $latest->json('chattingMessages'));
        $this->assertStringNotContainsString('Message1x', $latest->json('chattingMessages'));

        $older = $this->actingAs($customer, 'customer')
            ->getJson(route('messages', ['delivery_man_id' => $deliveryMan->id, 'page' => 2]))
            ->assertOk()
            ->assertJsonPath('hasMore', false);

        $this->assertStringContainsString('Message1x', $older->json('chattingMessages'));
        $this->assertStringNotContainsString('Message'.($limit + 1).'x', $older->json('chattingMessages'));
    }

    #[RunInSeparateProcess]
    #[DataProvider('themes')]
    public function test_sending_a_message_returns_the_conversation_with_it_appended(string $theme): void
    {
        if (! Schema::hasColumn('chattings', 'business_module')) {
            $this->markTestSkipped('Test database chattings table lacks the business_module column that sending writes.');
        }

        $this->bootTheme(theme: $theme);

        $customer = $this->customer();
        $deliveryMan = $this->deliveryMan(name: 'Courierx');
        $this->deliveryManMessage(customer: $customer, deliveryMan: $deliveryMan, message: 'Hellox');

        $response = $this->actingAs($customer, 'customer')
            ->postJson(route('messages', ['delivery_man_id' => $deliveryMan->id]), ['message' => 'Freshx'])
            ->assertOk()
            ->assertJsonStructure(['userData', 'chattingMessages', 'hasMore']);

        $this->assertStringContainsString('Freshx', $response->json('chattingMessages'));
        $this->assertDatabaseHas('chattings', ['user_id' => $customer->id, 'delivery_man_id' => $deliveryMan->id, 'message' => 'Freshx', 'sent_by_customer' => 1]);
    }

    #[RunInSeparateProcess]
    #[DataProvider('themes')]
    public function test_vendor_inbox_pages_shop_threads_with_unseen_badges(string $theme): void
    {
        $this->bootTheme(theme: $theme);

        $limit = $this->pageSize();
        $customer = $this->customer();

        for ($index = 1; $index <= $limit + 1; $index++) {
            $shop = $this->shop(name: 'Shop'.$index.'x');
            $this->vendorMessage(customer: $customer, shop: $shop, message: 'Unread'.$index.'x');
            $this->vendorMessage(customer: $customer, shop: $shop, message: 'Unread'.$index.'y');
        }

        $html = $this->actingAs($customer, 'customer')
            ->get(route('chat', ['type' => 'vendor']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Shop'.($limit + 1).'x', $html);
        $this->assertStringNotContainsString('Shop1x', $html);

        $nextPage = $this->actingAs($customer, 'customer')
            ->getJson(route('chat', ['type' => 'vendor', 'page' => 2]))
            ->assertOk();

        $this->assertStringContainsString('Shop1x', $nextPage->json('html'));
        $this->assertMatchesRegularExpression('/id="count-unread-messages-\d+"[^>]*>\s*2\s*</', $nextPage->json('html'));
    }

    private function rememberLanguageFiles(): void
    {
        foreach ([...(glob(base_path('resources/lang/*/{new-messages,lang}.php'), GLOB_BRACE) ?: []), getBaseLanguageMessagesPath()] as $path) {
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

    private function bootTheme(string $theme): void
    {
        config(['app.theme' => $theme]);

        $themePath = base_path('resources/themes/'.$theme);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);
        $this->stubProfileLayout(theme: $theme);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function stubProfileLayout(string $theme): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUTS[$theme].'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }

    private function pageSize(): int
    {
        return max(1, (int) getWebConfig(name: 'pagination_limit'));
    }

    private function customer(): User
    {
        return User::query()->create([
            'f_name' => 'Inbox',
            'l_name' => 'Customer',
            'phone' => '0180000'.random_int(1000, 9999),
            'email' => 'storefront-inbox-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'is_active' => 1,
        ]);
    }

    private function deliveryMan(string $name): DeliveryMan
    {
        return DeliveryMan::query()->create([
            'f_name' => $name,
            'l_name' => 'Delivery',
            'phone' => '0170000'.random_int(1000, 9999),
            'email' => 'storefront-inbox-delivery-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'identity_number' => (string) random_int(100000, 999999),
            'identity_type' => 'nid',
            'is_active' => 1,
        ]);
    }

    private function shop(string $name): Shop
    {
        $seller = Seller::query()->create([
            'f_name' => 'Inbox',
            'l_name' => 'Vendor',
            'phone' => '0190000'.random_int(1000, 9999),
            'email' => 'storefront-inbox-vendor-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'status' => 'approved',
        ]);

        return Shop::query()->create([
            'seller_id' => $seller->id,
            'name' => $name,
            'slug' => 'storefront-inbox-shop-'.random_int(1000, 999999),
            'address' => 'Address',
            'contact' => '0190000'.random_int(1000, 9999),
            'banner' => 'def.png',
        ]);
    }

    private function deliveryManMessage(User $customer, DeliveryMan $deliveryMan, string $message): Chatting
    {
        return Chatting::query()->create([
            'user_id' => $customer->id,
            'delivery_man_id' => $deliveryMan->id,
            'message' => $message,
            'sent_by_delivery_man' => 1,
            'seen_by_customer' => 0,
            'notification_receiver' => 'customer',
        ]);
    }

    private function vendorMessage(User $customer, Shop $shop, string $message): Chatting
    {
        return Chatting::query()->create([
            'user_id' => $customer->id,
            'seller_id' => $shop->seller_id,
            'shop_id' => $shop->id,
            'message' => $message,
            'sent_by_seller' => 1,
            'seen_by_customer' => 0,
            'notification_receiver' => 'customer',
        ]);
    }
}
