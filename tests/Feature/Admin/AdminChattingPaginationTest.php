<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Chatting;
use App\Models\DeliveryMan;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\View;
use Nwidart\Modules\Json;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class AdminChattingPaginationTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/admin-chat-pagination-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    protected function setUp(): void
    {
        $this->loadModuleJsonWithoutDeprecationOutput();
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    private function loadModuleJsonWithoutDeprecationOutput(): void
    {
        @class_exists(Json::class);
    }

    protected function tearDown(): void
    {
        if (is_file(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php')) {
            unlink(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php');
        }

        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_customer_threads_render_one_page_and_load_the_rest_on_demand(): void
    {
        $limit = $this->pageSize();
        $customers = [];

        foreach (range(1, $limit + 3) as $index) {
            $customers[] = $this->customer(firstName: 'Pagedcust'.$index);
            $this->customerMessage(customer: end($customers), message: 'Thread '.$index);
        }

        $response = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.people.messages.index', ['type' => 'customer']))
            ->assertOk();

        $this->assertCount($limit, $response->viewData('conversations'));
        $this->assertTrue($response->viewData('hasMoreConversations'));

        $this->actingAs($this->admin(), 'admin')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('admin.people.messages.index', ['type' => 'customer', 'page' => 2]))
            ->assertOk()
            ->assertJsonStructure(['conversations', 'hasMore']);
    }

    public function test_delivery_man_threads_are_paged_and_searched_by_the_server(): void
    {
        $match = $this->deliveryMan(firstName: 'Zebulondm');
        $this->deliveryManMessage(deliveryMan: $match, message: 'Match');
        $this->deliveryManMessage(deliveryMan: $this->deliveryMan(firstName: 'Otherdm'), message: 'Other');

        $this->actingAs($this->admin(), 'admin')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('admin.people.messages.index', ['type' => 'delivery-man', 'search' => 'Zebulondm']))
            ->assertOk()
            ->assertSee('Zebulondm', false)
            ->assertDontSee('Otherdm', false);
    }

    public function test_customer_thread_search_is_applied_by_the_server(): void
    {
        $this->customerMessage(customer: $this->customer(firstName: 'Zebulonc'), message: 'Match');
        $this->customerMessage(customer: $this->customer(firstName: 'Otherc'), message: 'Other');

        $this->actingAs($this->admin(), 'admin')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('admin.people.messages.index', ['type' => 'customer', 'search' => 'Zebulonc']))
            ->assertOk()
            ->assertSee('Zebulonc', false)
            ->assertDontSee('Otherc', false);
    }

    public function test_unseen_badges_come_from_the_grouped_count(): void
    {
        $customer = $this->customer();

        foreach (range(1, 3) as $index) {
            $this->customerMessage(customer: $customer, message: 'Unread '.$index, seenByAdmin: 0);
        }

        $this->customerMessage(customer: $this->customer(), message: 'Newest');

        $response = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.people.messages.index', ['type' => 'customer']))
            ->assertOk();

        $this->assertGreaterThanOrEqual(3, $response->viewData('unreadTotals')['customer']);
    }

    public function test_conversation_opens_on_the_latest_page_and_scrolls_back_to_older_messages(): void
    {
        $customer = $this->customer();
        $limit = $this->pageSize();

        foreach (range(1, $limit + 5) as $index) {
            $this->customerMessage(customer: $customer, message: 'Message '.$index);
        }

        $response = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.people.messages.index', ['type' => 'customer', 'user_id' => $customer->id]))
            ->assertOk();

        $this->assertCount($limit, $response->viewData('chattingMessages'));
        $this->assertTrue($response->viewData('hasMoreMessages'));
        $this->assertSame('Message '.($limit + 5), $response->viewData('chattingMessages')[0]['text']);

        $older = $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.people.messages.message', ['user_id' => $customer->id, 'page' => 2]))
            ->assertOk()
            ->assertJsonPath('hasMore', false);

        $this->assertStringContainsString('Message 1<', $older->json('chattingMessages'));
        $this->assertStringNotContainsString('Message '.($limit + 5).'<', $older->json('chattingMessages'));
    }

    public function test_delivery_man_conversation_scrolls_back_and_first_page_marks_seen(): void
    {
        $deliveryMan = $this->deliveryMan();
        $limit = $this->pageSize();

        foreach (range(1, $limit + 2) as $index) {
            $this->deliveryManMessage(deliveryMan: $deliveryMan, message: 'Dm '.$index, seenByAdmin: 0);
        }

        $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.people.messages.message', ['delivery_man_id' => $deliveryMan->id, 'page' => 2]))
            ->assertOk()
            ->assertJsonPath('hasMore', false);

        $this->assertSame($limit + 2, Chatting::query()->where('delivery_man_id', $deliveryMan->id)->where('seen_by_admin', 0)->count());

        $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.people.messages.message', ['delivery_man_id' => $deliveryMan->id]))
            ->assertOk()
            ->assertJsonPath('hasMore', true);

        $this->assertSame(0, Chatting::query()->where('delivery_man_id', $deliveryMan->id)->where('seen_by_admin', 0)->count());
    }

    private function pageSize(): int
    {
        return max(1, (int) getWebConfig(name: 'pagination_limit'));
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }

    private function customer(string $firstName = 'Inbox'): User
    {
        return User::query()->create([
            'f_name' => $firstName,
            'l_name' => 'Customer',
            'phone' => '0180000'.random_int(1000, 9999),
            'email' => 'inbox-customer-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
        ]);
    }

    private function deliveryMan(string $firstName = 'Inbox'): DeliveryMan
    {
        return DeliveryMan::query()->create([
            'f_name' => $firstName,
            'l_name' => 'Delivery',
            'phone' => '0170000'.random_int(1000, 9999),
            'email' => 'inbox-delivery-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'identity_number' => (string) random_int(100000, 999999),
            'identity_type' => 'nid',
            'is_active' => 1,
        ]);
    }

    private function customerMessage(User $customer, string $message, int $seenByAdmin = 1): Chatting
    {
        return Chatting::query()->create([
            'user_id' => $customer->id,
            'message' => $message,
            'sent_by_customer' => 1,
            'admin_id' => 0,
            'seen_by_admin' => $seenByAdmin,
            'notification_receiver' => 'admin',
        ]);
    }

    private function deliveryManMessage(DeliveryMan $deliveryMan, string $message, int $seenByAdmin = 1): Chatting
    {
        return Chatting::query()->create([
            'delivery_man_id' => $deliveryMan->id,
            'message' => $message,
            'sent_by_delivery_man' => 1,
            'admin_id' => 0,
            'seen_by_admin' => $seenByAdmin,
            'notification_receiver' => 'admin',
        ]);
    }

    private function stubAdminLayout(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }
}
