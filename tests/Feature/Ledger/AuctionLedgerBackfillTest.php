<?php

namespace Tests\Feature\Ledger;

use App\Events\LedgerBackfillBatchRequestedEvent;
use App\Services\New\Ledger\LedgerPostingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Auction\app\Listeners\AuctionLedgerBackfillListener;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AuctionLedgerBackfillTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! Schema::hasTable('ledger_journals') || ! Schema::hasTable('auction_transactions')) {
            $this->markTestSkipped('The test database has no ledger or auction tables.');
        }
    }

    public function test_auction_domains_are_registered_for_backfill(): void
    {
        $this->assertContains(AuctionLedgerBackfillListener::DOMAIN_ENTRY_FEES, LedgerBackfillBatchRequestedEvent::domains());
        $this->assertContains(AuctionLedgerBackfillListener::DOMAIN_COMMISSIONS, LedgerBackfillBatchRequestedEvent::domains());
    }

    public function test_a_paid_offline_entry_fee_is_posted_once(): void
    {
        $transactionId = (int) DB::table('auction_transactions')->insertGetId([
            'auction_product_id' => 1, 'user_id' => 1, 'type' => 'entry_fee', 'amount' => 25, 'payment_method' => 'offline_payment',
            'payment_status' => 'paid', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $first = $this->backfill(afterId: $transactionId - 1);
        $second = $this->backfill(afterId: $transactionId - 1);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $first[0]['result'] ?? null);
        $this->assertSame(LedgerPostingService::RESULT_ALREADY_POSTED, $second[0]['result'] ?? null);
    }

    private function backfill(int $afterId): array
    {
        $event = new LedgerBackfillBatchRequestedEvent(domain: AuctionLedgerBackfillListener::DOMAIN_ENTRY_FEES, afterId: $afterId, limit: 1, origin: LedgerPostingService::ORIGIN_BACKFILL);
        event($event);

        return $event->entries;
    }
}
