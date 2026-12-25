<?php

namespace Tests\Feature\Ledger;

use Alimrun\Ledger\Models\Journal;
use App\Models\User;
use App\Observers\Ledger\LoyaltyPointTransactionLedgerObserver;
use App\Services\New\Ledger\LedgerOutboxService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\LoyaltyPointTransactionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class LedgerOutboxTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const POINTS = 40;

    private const EXCHANGE_RATE = 10;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        config(['ledger.live_posting' => true]);
    }

    public function test_a_failed_post_keeps_the_business_write_and_leaves_an_outbox_row(): void
    {
        $this->pinBusinessSetting(type: 'loyalty_point_exchange_rate', value: 0);

        $pointRow = $this->createPointRow();
        $entry = $this->outboxEntry(pointRow: $pointRow);

        $this->assertDatabaseHas('loyalty_point_transactions', ['id' => $pointRow->id]);
        $this->assertNull($entry->posted_at);
        $this->assertSame(1, $entry->attempts);
        $this->assertStringContainsString('loyalty_exchange_rate_missing', (string) $entry->last_error);
        $this->assertTrue($entry->next_attempt_at->isFuture());
        $this->assertSame(0, $this->journalCount(pointRow: $pointRow));
    }

    public function test_a_thrown_post_keeps_the_business_write_and_leaves_an_outbox_row(): void
    {
        $this->pinBusinessSetting(type: 'loyalty_point_exchange_rate', value: self::EXCHANGE_RATE);
        $postingService = Mockery::mock(app(LedgerPostingService::class));
        $postingService->shouldReceive('postLoyaltyPointTransaction')->andThrow(new RuntimeException('ledger offline'));
        $this->app->instance(LedgerPostingService::class, $postingService);

        $pointRow = $this->createPointRow();
        $entry = $this->outboxEntry(pointRow: $pointRow);

        $this->assertDatabaseHas('loyalty_point_transactions', ['id' => $pointRow->id]);
        $this->assertNull($entry->posted_at);
        $this->assertStringContainsString('ledger offline', (string) $entry->last_error);
    }

    public function test_the_worker_posts_a_failed_entry_once(): void
    {
        $this->pinBusinessSetting(type: 'loyalty_point_exchange_rate', value: 0);
        $pointRow = $this->createPointRow();
        $this->pinBusinessSetting(type: 'loyalty_point_exchange_rate', value: self::EXCHANGE_RATE);
        $this->travel(2)->hours();

        $this->artisan('ledger:post-outbox')->assertSuccessful();
        $this->artisan('ledger:post-outbox')->assertSuccessful();

        $this->assertNotNull($this->outboxEntry(pointRow: $pointRow)->posted_at);
        $this->assertSame(1, $this->journalCount(pointRow: $pointRow));
    }

    public function test_a_retry_after_posting_stays_idempotent(): void
    {
        $this->pinBusinessSetting(type: 'loyalty_point_exchange_rate', value: self::EXCHANGE_RATE);
        $pointRow = $this->createPointRow();
        $outboxService = app(LedgerOutboxService::class);
        $observer = app(LoyaltyPointTransactionLedgerObserver::class);

        $replayed = $outboxService->enqueue(observer: LoyaltyPointTransactionLedgerObserver::class, event: LoyaltyPointTransactionLedgerObserver::OUTBOX_EVENT_LOYALTY, sourceId: (string) $pointRow->id);

        $this->assertNull($outboxService->find(id: $replayed['id'])->posted_at);
        $this->assertTrue($observer->postOutboxEntry(entryId: $replayed['id']));
        $this->assertTrue($observer->postOutboxEntry(entryId: $replayed['id']));
        $this->assertNotNull($outboxService->find(id: $replayed['id'])->posted_at);
        $this->assertSame(1, $this->journalCount(pointRow: $pointRow));
    }

    public function test_an_immediate_success_is_not_posted_again_by_the_worker(): void
    {
        $this->pinBusinessSetting(type: 'loyalty_point_exchange_rate', value: self::EXCHANGE_RATE);

        $pointRow = $this->createPointRow();
        $entry = $this->outboxEntry(pointRow: $pointRow);

        $this->assertNotNull($entry->posted_at);
        $this->assertSame(0, $entry->attempts);
        $this->assertSame([], array_values(array_filter(app(LedgerOutboxService::class)->getDueEntries(limit: 1000), fn (array $due): bool => $due['id'] === (int) $entry->id)));

        $this->travel(2)->hours();
        $this->artisan('ledger:post-outbox')->assertSuccessful();

        $this->assertSame(1, $this->journalCount(pointRow: $pointRow));
    }

    public function test_a_rolled_back_business_write_leaves_no_outbox_row(): void
    {
        $this->pinBusinessSetting(type: 'loyalty_point_exchange_rate', value: self::EXCHANGE_RATE);
        $customer = $this->createCustomer();
        $pointRowId = null;

        try {
            DB::transaction(function () use ($customer, &$pointRowId): void {
                $pointRowId = $this->createPointRow(customer: $customer)->id;

                throw new RuntimeException('business write refused');
            });
        } catch (RuntimeException) {
        }

        $this->assertNotNull($pointRowId);
        $this->assertDatabaseMissing('ledger_outbox', ['idempotency_key' => LoyaltyPointTransactionLedgerObserver::OUTBOX_EVENT_LOYALTY.':'.$pointRowId]);
        $this->assertDatabaseMissing('loyalty_point_transactions', ['id' => $pointRowId]);
    }

    public function test_the_backoff_doubles_and_is_capped(): void
    {
        $service = app(LedgerOutboxService::class);

        $this->assertSame(1, $service->getBackoffMinutes(attempts: 1));
        $this->assertSame(2, $service->getBackoffMinutes(attempts: 2));
        $this->assertSame(16, $service->getBackoffMinutes(attempts: 5));
        $this->assertSame(LedgerOutboxService::MAX_BACKOFF_MINUTES, $service->getBackoffMinutes(attempts: 20));
    }

    private function createPointRow(?User $customer = null): Model
    {
        $customer ??= $this->createCustomer();

        return DB::transaction(fn (): Model => app(LoyaltyPointTransactionService::class)->createPointEntry(
            customerId: $customer->id,
            currentPoint: 0,
            amount: self::POINTS,
            transactionType: LoyaltyPointTransactionService::TRANSACTION_TYPE_ORDER_PLACE,
            reference: 'outbox test',
        ));
    }

    private function outboxEntry(Model $pointRow): Model
    {
        return app(LedgerOutboxService::class)->find(id: DB::table('ledger_outbox')
            ->where('idempotency_key', LoyaltyPointTransactionLedgerObserver::OUTBOX_EVENT_LOYALTY.':'.$pointRow->id)
            ->value('id'));
    }

    private function journalCount(Model $pointRow): int
    {
        return Journal::query()->where('idempotency_key', 'loyalty:'.$pointRow->id)->count();
    }

    private function createCustomer(): User
    {
        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'f_name' => 'Outbox', 'l_name' => 'Customer', 'email' => 'ledger-outbox-'.uniqid().'@example.test', 'phone' => '+88015'.random_int(10000000, 99999999),
            'password' => bcrypt('unused'),
            'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}
