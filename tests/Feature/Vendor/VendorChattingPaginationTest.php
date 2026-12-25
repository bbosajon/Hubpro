<?php

namespace Tests\Feature\Vendor;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Chatting;
use App\Models\DeliveryMan;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Nwidart\Modules\Json;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class VendorChattingPaginationTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/vendor-chat-pagination-views';

    private const STUB_LAYOUT = 'layouts/vendor/app';

    protected function setUp(): void
    {
        $this->loadModuleJsonWithoutDeprecationOutput();
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->stubVendorLayout();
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

    public function test_poll_counts_unseen_notifications_and_marks_them_notified(): void
    {
        $seller = $this->seller();
        $customer = $this->customer();

        $this->customerMessage(seller: $seller, customer: $customer, message: 'One', seenBySeller: 0);
        $this->customerMessage(seller: $seller, customer: $customer, message: 'Two', seenBySeller: 0);

        $this->actingAs($seller, 'seller')
            ->getJson(route('vendor.messages.new-notification'))
            ->assertOk()
            ->assertJsonPath('newMessagesExist', 2);

        $this->actingAs($seller, 'seller')
            ->getJson(route('vendor.messages.new-notification'))
            ->assertJsonPath('newMessagesExist', 0);
    }

    public function test_poll_runs_a_single_count_query(): void
    {
        $seller = $this->seller();
        $this->customerMessage(seller: $seller, customer: $this->customer(), message: 'One', seenBySeller: 0);

        $this->actingAs($seller, 'seller');
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson(route('vendor.messages.new-notification'))->assertOk();

        $counts = collect(DB::getQueryLog())->filter(fn (array $entry): bool => str_contains($entry['query'], 'count(*)'));
        $this->assertCount(1, $counts);
    }

    public function test_inbox_renders_one_page_of_threads_and_loads_the_rest_on_demand(): void
    {
        $seller = $this->seller();
        $limit = $this->pageSize();

        foreach (range(1, $limit + 3) as $index) {
            $this->customerMessage(seller: $seller, customer: $this->customer(), message: 'Thread '.$index);
        }

        $sections = collect(
            $this->actingAs($seller, 'seller')
                ->get(route('vendor.messages.index'))
                ->assertOk()
                ->viewData('inboxSections')
        )->keyBy('type');

        $this->assertCount($limit, $sections['customer']['conversations']);
        $this->assertTrue($sections['customer']['hasMore']);

        $this->actingAs($seller, 'seller')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('vendor.messages.index', ['type' => 'customer', 'page' => 2]))
            ->assertOk()
            ->assertJsonPath('hasMore', false)
            ->assertSee('Thread 1', false);
    }

    public function test_thread_unseen_badges_come_from_the_grouped_count(): void
    {
        $seller = $this->seller();
        $customer = $this->customer();

        foreach (range(1, 3) as $index) {
            $this->customerMessage(seller: $seller, customer: $customer, message: 'Unread '.$index, seenBySeller: 0);
        }

        $sections = collect(
            $this->actingAs($seller, 'seller')
                ->get(route('vendor.messages.index'))
                ->viewData('inboxSections')
        )->keyBy('type');

        $this->assertSame(3, $sections['customer']['unreadCount']);
        $this->assertSame(3, $sections['customer']['conversations'][0]['unreadCount']);
    }

    public function test_thread_search_is_applied_by_the_server(): void
    {
        $seller = $this->seller();
        $match = $this->customer();
        $match->update(['f_name' => 'Zebulon']);
        $this->customerMessage(seller: $seller, customer: $match, message: 'Match');
        $this->customerMessage(seller: $seller, customer: $this->customer(), message: 'Other');

        $this->actingAs($seller, 'seller')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('vendor.messages.index', ['type' => 'customer', 'search' => 'Zebulon']))
            ->assertOk()
            ->assertSee('Zebulon', false)
            ->assertDontSee('Other', false);
    }

    public function test_thread_search_matches_full_name_and_phone_like_the_old_client_filter(): void
    {
        $seller = $this->seller();
        $match = $this->customer();
        $match->update(['f_name' => 'Quillon', 'l_name' => 'Marsh', 'phone' => '01755512345']);
        $this->customerMessage(seller: $seller, customer: $match, message: 'Match');
        $this->customerMessage(seller: $seller, customer: $this->customer(), message: 'Other');

        foreach (['Quillon Marsh', '0175551234'] as $search) {
            $this->actingAs($seller, 'seller')
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->getJson(route('vendor.messages.index', ['type' => 'customer', 'search' => $search]))
                ->assertOk()
                ->assertSee('Quillon', false)
                ->assertDontSee('Other', false);
        }
    }

    public function test_delivery_man_search_matches_country_code_with_phone_and_escapes_wildcards(): void
    {
        $seller = $this->seller();
        $match = $this->deliveryMan();
        $match->update(['f_name' => 'Rennick', 'country_code' => '+880', 'phone' => '1766612345']);
        $this->deliveryManMessage(seller: $seller, deliveryMan: $match, message: 'Match');
        $this->deliveryManMessage(seller: $seller, deliveryMan: $this->deliveryMan(), message: 'Other');

        $this->actingAs($seller, 'seller')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('vendor.messages.index', ['type' => 'delivery-man', 'search' => '+8801766612']))
            ->assertOk()
            ->assertSee('Rennick', false);

        $this->actingAs($seller, 'seller')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('vendor.messages.index', ['type' => 'delivery-man', 'search' => '%']))
            ->assertOk()
            ->assertDontSee('Rennick', false);
    }

    public function test_unread_badges_and_threads_skip_deleted_counterparties(): void
    {
        $seller = $this->seller();
        $customer = $this->customer();
        $deletedCustomer = $this->customer();

        $this->customerMessage(seller: $seller, customer: $customer, message: 'Kept', seenBySeller: 0);
        $this->customerMessage(seller: $seller, customer: $deletedCustomer, message: 'Orphan', seenBySeller: 0);
        $this->customerMessage(seller: $seller, customer: $deletedCustomer, message: 'Orphan two', seenBySeller: 0);
        DB::table('users')->where('id', $deletedCustomer->id)->delete();

        $sections = collect(
            $this->actingAs($seller, 'seller')
                ->get(route('vendor.messages.index'))
                ->viewData('inboxSections')
        )->keyBy('type');

        $this->assertSame(1, $sections['customer']['unreadCount']);
        $this->assertCount(1, $sections['customer']['conversations']);
        $this->assertSame($customer->id, $sections['customer']['conversations'][0]['id']);
    }

    public function test_conversation_opens_on_the_latest_page_and_scrolls_back_to_older_messages(): void
    {
        $seller = $this->seller();
        $customer = $this->customer();
        $limit = $this->pageSize();

        foreach (range(1, $limit + 5) as $index) {
            $this->customerMessage(seller: $seller, customer: $customer, message: 'Message '.$index);
        }

        $response = $this->actingAs($seller, 'seller')
            ->get(route('vendor.messages.chat', ['type' => 'customer', 'user_id' => $customer->id]))
            ->assertOk();

        $this->assertCount($limit, $response->viewData('chattingMessages'));
        $this->assertTrue($response->viewData('hasMoreMessages'));
        $this->assertSame('Message '.($limit + 5), $response->viewData('chattingMessages')[0]['text']);

        $older = $this->actingAs($seller, 'seller')
            ->getJson(route('vendor.messages.message', ['user_id' => $customer->id, 'page' => 2]))
            ->assertOk()
            ->assertJsonPath('hasMore', false);

        $this->assertStringContainsString('Message 1<', $older->json('chattingMessages'));
        $this->assertStringNotContainsString('Message '.($limit + 5).'<', $older->json('chattingMessages'));
    }

    public function test_chat_page_redirects_when_the_counterparty_has_no_messages(): void
    {
        $this->actingAs($this->seller(), 'seller')
            ->get(route('vendor.messages.chat', ['type' => 'customer', 'user_id' => $this->customer()->id]))
            ->assertRedirect(route('vendor.messages.index'));
    }

    public function test_another_vendors_delivery_man_is_not_shown_or_messaged(): void
    {
        $seller = $this->seller();
        $otherSeller = $this->seller();
        $deliveryMan = $this->deliveryMan();
        $deliveryMan->forceFill(['seller_id' => $otherSeller->id])->save();

        $this->actingAs($seller, 'seller')
            ->getJson(route('vendor.messages.message', ['delivery_man_id' => $deliveryMan->id]))
            ->assertOk()
            ->assertExactJson([]);

        $this->actingAs($seller, 'seller')
            ->postJson(route('vendor.messages.message'), ['delivery_man_id' => $deliveryMan->id, 'message' => 'Hello there'])
            ->assertOk()
            ->assertExactJson([]);

        $this->assertDatabaseMissing('chattings', ['seller_id' => $seller->id, 'delivery_man_id' => $deliveryMan->id]);
    }

    private function pageSize(): int
    {
        return max(1, (int) getWebConfig(name: 'pagination_limit'));
    }

    private function seller(): Seller
    {
        return Seller::query()->create([
            'f_name' => 'Inbox',
            'l_name' => 'Vendor',
            'phone' => '0190000'.random_int(1000, 9999),
            'email' => 'inbox-vendor-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'status' => 'approved',
        ]);
    }

    private function customer(): User
    {
        return User::query()->create([
            'f_name' => 'Inbox',
            'l_name' => 'Customer',
            'phone' => '0180000'.random_int(1000, 9999),
            'email' => 'inbox-customer-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
        ]);
    }

    private function deliveryMan(): DeliveryMan
    {
        return DeliveryMan::query()->create([
            'f_name' => 'Inbox',
            'l_name' => 'Delivery',
            'phone' => '0170000'.random_int(1000, 9999),
            'email' => 'inbox-delivery-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'identity_number' => (string) random_int(100000, 999999),
            'identity_type' => 'nid',
            'is_active' => 1,
        ]);
    }

    private function customerMessage(Seller $seller, User $customer, string $message, int $seenBySeller = 1): Chatting
    {
        return Chatting::query()->create([
            'user_id' => $customer->id,
            'seller_id' => $seller->id,
            'message' => $message,
            'sent_by_customer' => 1,
            'seen_by_seller' => $seenBySeller,
            'notification_receiver' => 'seller',
        ]);
    }

    private function deliveryManMessage(Seller $seller, DeliveryMan $deliveryMan, string $message): Chatting
    {
        return Chatting::query()->create([
            'delivery_man_id' => $deliveryMan->id,
            'seller_id' => $seller->id,
            'message' => $message,
            'sent_by_delivery_man' => 1,
            'seen_by_seller' => 1,
            'notification_receiver' => 'seller',
        ]);
    }

    private function stubVendorLayout(): void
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
