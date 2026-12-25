<?php

namespace Tests\Feature\Builder;

use App\Builder\InboxProvider;
use App\Enums\BusinessModule;
use App\Models\Chatting;
use App\Models\Seller;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InboxProviderHasMoreTest extends TestCase
{
    use DatabaseTransactions;

    private const LIMIT = 3;

    public static function boundaries(): array
    {
        return [
            'exactly one page' => [self::LIMIT, 1, self::LIMIT, false],
            'one row over the page' => [self::LIMIT + 1, 1, self::LIMIT, true],
            'one row on the second page' => [self::LIMIT + 1, 2, 1, false],
            'exactly two pages, first' => [self::LIMIT * 2, 1, self::LIMIT, true],
            'exactly two pages, second' => [self::LIMIT * 2, 2, self::LIMIT, false],
            'beyond the last page' => [self::LIMIT, 2, 0, false],
        ];
    }

    #[DataProvider('boundaries')]
    public function test_has_more_follows_the_page_boundary(int $messageCount, int $page, int $expectedMessages, bool $expectedHasMore): void
    {
        if (! Schema::hasColumn('chattings', 'business_module')) {
            $this->markTestSkipped('Test database chattings table lacks the business_module column.');
        }

        $customer = $this->customer();
        $shop = $this->shop();

        for ($index = 1; $index <= $messageCount; $index++) {
            $this->message(customer: $customer, shop: $shop, text: 'Message'.$index.'x');
        }

        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            if (stripos($query->sql, 'count(') !== false && stripos($query->sql, 'seen_by_customer') === false) {
                $queries++;
            }
        });

        $result = app(InboxProvider::class)->conversation(
            customerId: $customer->id,
            storeId: null,
            conversationId: (int) $shop->seller_id,
            limit: self::LIMIT,
            offset: $page,
        );

        $this->assertNotNull($result);
        $this->assertCount($expectedMessages, $result['messages']);
        $this->assertSame($expectedHasMore, $result['pagination']['hasMore']);
        $this->assertSame($page, $result['pagination']['page']);
        $this->assertSame(self::LIMIT, $result['pagination']['perPage']);
        $this->assertSame(0, $queries);
    }

    public function test_oldest_messages_are_on_the_last_page(): void
    {
        if (! Schema::hasColumn('chattings', 'business_module')) {
            $this->markTestSkipped('Test database chattings table lacks the business_module column.');
        }

        $customer = $this->customer();
        $shop = $this->shop();

        for ($index = 1; $index <= self::LIMIT + 1; $index++) {
            $this->message(customer: $customer, shop: $shop, text: 'Message'.$index.'x');
        }

        $second = app(InboxProvider::class)->conversation(customerId: $customer->id, storeId: null, conversationId: (int) $shop->seller_id, limit: self::LIMIT, offset: 2);

        $this->assertSame(['Message1x'], array_column($second['messages'], 'text'));
    }

    private function customer(): User
    {
        return User::query()->create([
            'f_name' => 'Inbox',
            'l_name' => 'Customer',
            'phone' => '0180000'.random_int(1000, 9999),
            'email' => 'inbox-hasmore-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'is_active' => 1,
        ]);
    }

    private function shop(): Shop
    {
        $seller = Seller::query()->create([
            'f_name' => 'Inbox',
            'l_name' => 'Vendor',
            'phone' => '0190000'.random_int(1000, 9999),
            'email' => 'inbox-hasmore-vendor-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'status' => 'approved',
        ]);

        return Shop::query()->create([
            'seller_id' => $seller->id,
            'name' => 'Inbox shop',
            'slug' => 'inbox-hasmore-shop-'.random_int(1000, 999999),
            'address' => 'Address',
            'contact' => '0190000'.random_int(1000, 9999),
            'banner' => 'def.png',
        ]);
    }

    private function message(User $customer, Shop $shop, string $text): Chatting
    {
        return Chatting::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'user_id' => $customer->id,
            'seller_id' => $shop->seller_id,
            'shop_id' => $shop->id,
            'message' => $text,
            'sent_by_seller' => 1,
            'seen_by_customer' => 0,
            'notification_receiver' => 'customer',
        ]);
    }
}
