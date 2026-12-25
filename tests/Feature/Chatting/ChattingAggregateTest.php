<?php

namespace Tests\Feature\Chatting;

use App\Services\New\ChattingService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ChattingAggregateTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private int $sellerId;

    private int $customerA;

    private int $customerB;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->sellerId = random_int(900000, 999999);
        $this->customerA = $this->createCustomer();
        $this->customerB = $this->createCustomer();

        $this->insertMessage(customerId: $this->customerA, sentByCustomer: true, seenBySeller: false, at: now()->subMinutes(5));
        $this->insertMessage(customerId: $this->customerA, sentByCustomer: true, seenBySeller: false, at: now()->subMinutes(4));
        $this->insertMessage(customerId: $this->customerA, sentByCustomer: true, seenBySeller: true, at: now()->subMinutes(3));
        $this->insertMessage(customerId: $this->customerA, sentByCustomer: false, seenBySeller: false, at: now()->subMinutes(2));
        $this->insertMessage(customerId: $this->customerB, sentByCustomer: true, seenBySeller: false, at: now()->subMinute());
    }

    public function test_grouped_unseen_counts_equal_per_thread_counts(): void
    {
        $service = app(ChattingService::class);

        $grouped = $service->getUnseenCountsByCounterparty(
            viewerType: ChattingService::TYPE_SELLER,
            viewerId: $this->sellerId,
            counterpartyType: ChattingService::TYPE_CUSTOMER,
        );

        $this->assertSame([$this->customerA => 2, $this->customerB => 1], $grouped);

        foreach ([$this->customerA, $this->customerB] as $customerId) {
            $this->assertSame($service->getUnseenCount(
                viewerType: ChattingService::TYPE_SELLER,
                viewerId: $this->sellerId,
                counterpartyType: ChattingService::TYPE_CUSTOMER,
                counterpartyId: $customerId,
            ), $grouped[$customerId]);
        }
    }

    public function test_count_matches_a_full_load(): void
    {
        $service = app(ChattingService::class);
        $filters = ['seller_id' => $this->sellerId];

        $this->assertSame($service->getList(dataLimit: 'all', filters: $filters)->count(), $service->count(filters: $filters));
        $this->assertSame(5, $service->count(filters: $filters));
        $this->assertSame(5, $service->count(filters: $filters + [ChattingService::FILTER_FROM_CUSTOMER => true]));
        $this->assertSame(0, $service->count(filters: $filters + [ChattingService::FILTER_FROM_DELIVERY_MAN => true]));
    }

    public function test_unseen_counts_by_source_equal_the_three_separate_counts(): void
    {
        $service = app(ChattingService::class);
        $unseen = ['seen_by_seller' => 0, 'seller_id' => $this->sellerId];

        $this->assertSame([
            'total' => $service->count(filters: $unseen),
            'customer' => $service->count(filters: $unseen + [ChattingService::FILTER_FROM_CUSTOMER => true]),
            'delivery_man' => $service->count(filters: $unseen + [ChattingService::FILTER_FROM_DELIVERY_MAN => true]),
        ], $service->getUnseenCountsBySource(sellerId: $this->sellerId));
        $this->assertSame(4, $service->getUnseenCountsBySource(sellerId: $this->sellerId)['total']);
        $this->assertSame(['total' => 0, 'customer' => 0, 'delivery_man' => 0], $service->getUnseenCountsBySource(sellerId: $this->sellerId + 1));
    }

    public function test_message_list_is_newest_first_and_scroll_back_pages_without_overlap(): void
    {
        $service = app(ChattingService::class);
        $arguments = [
            'viewerType' => ChattingService::TYPE_SELLER,
            'viewerId' => $this->sellerId,
            'counterpartyType' => ChattingService::TYPE_CUSTOMER,
            'counterpartyId' => $this->customerA,
        ];

        $all = $service->getMessageList(...$arguments, dataLimit: 'all');
        $this->assertSame($all->sortByDesc('created_at')->pluck('id')->all(), $all->pluck('id')->all());
        $this->assertCount(4, $all);

        $first = $service->getMessagePage(...$arguments, dataLimit: 3, page: 1);
        $second = $service->getMessagePage(...$arguments, dataLimit: 3, page: 2);

        $this->assertNotInstanceOf(LengthAwarePaginator::class, $first);
        $this->assertTrue($first->hasMorePages());
        $this->assertFalse($second->hasMorePages());
        $this->assertSame($all->pluck('id')->all(), array_merge(collect($first->items())->pluck('id')->all(), collect($second->items())->pluck('id')->all()));

        $this->assertInstanceOf(LengthAwarePaginator::class, $service->getMessageList(...$arguments, dataLimit: 3, page: 1));
    }

    public function test_thread_list_returns_latest_message_per_thread_newest_first(): void
    {
        $service = app(ChattingService::class);
        $arguments = [
            'viewerType' => ChattingService::TYPE_SELLER,
            'viewerId' => $this->sellerId,
            'counterpartyType' => ChattingService::TYPE_CUSTOMER,
        ];

        $all = $service->getThreadList(...$arguments, dataLimit: 'all');

        $this->assertSame([$this->customerB, $this->customerA], $all->pluck('user_id')->all());
        $this->assertSame($all->sortByDesc('created_at')->pluck('id')->all(), $all->pluck('id')->all());

        $first = $service->getThreadPage(...$arguments, dataLimit: 1, page: 1);
        $second = $service->getThreadPage(...$arguments, dataLimit: 1, page: 2);

        $this->assertTrue($first->hasMorePages());
        $this->assertFalse($second->hasMorePages());
        $this->assertSame($all->pluck('id')->all(), array_merge(collect($first->items())->pluck('id')->all(), collect($second->items())->pluck('id')->all()));
    }

    private function createCustomer(): int
    {
        $token = bin2hex(random_bytes(6));

        return DB::table('users')->insertGetId([
            'f_name' => 'Aggregate',
            'l_name' => $token,
            'email' => "aggregate-{$token}@example.test",
            'phone' => '01'.random_int(100000000, 999999999),
            'password' => bcrypt('secret'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertMessage(int $customerId, bool $sentByCustomer, bool $seenBySeller, $at): void
    {
        DB::table('chattings')->insert([
            'user_id' => $customerId,
            'seller_id' => $this->sellerId,
            'message' => 'hello',
            'sent_by_customer' => $sentByCustomer,
            'sent_by_seller' => ! $sentByCustomer,
            'seen_by_customer' => true,
            'seen_by_seller' => $seenBySeller,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }
}
