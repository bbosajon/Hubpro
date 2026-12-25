<?php

namespace Tests\Feature\Ledger;

use Alimrun\Ledger\Models\Journal;
use App\Events\LedgerBackfillBatchRequestedEvent;
use App\Models\LedgerJournalFigure;
use App\Services\New\Ledger\LedgerJournalFigureService;
use App\Services\New\Ledger\LedgerPostingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class BackfillBatchSideEffectsTest extends TestCase
{
    use DatabaseTransactions;

    private const DOMAIN = 'test_side_effect_rows';

    private const BROKEN_DOMAIN = 'test_broken_rows';

    private const FIRST_ORDER_ID = 990000001;

    private string $storagePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storagePath = sys_get_temp_dir().'/ledger-backfill-side-effects-'.uniqid();
        File::ensureDirectoryExists($this->storagePath.'/app');
        $this->app->useStoragePath($this->storagePath);

        LedgerBackfillBatchRequestedEvent::registerDomain(domain: self::DOMAIN);
        LedgerBackfillBatchRequestedEvent::registerDomain(domain: self::BROKEN_DOMAIN);

        Event::listen(LedgerBackfillBatchRequestedEvent::class, function (LedgerBackfillBatchRequestedEvent $event): void {
            if (! in_array($event->domain, [self::DOMAIN, self::BROKEN_DOMAIN], true) || $event->afterId > 0) {
                return;
            }

            $entries = [];

            foreach ([self::FIRST_ORDER_ID, self::FIRST_ORDER_ID + 1] as $orderId) {
                $result = app(LedgerPostingService::class)->postOrderPaid(order: $this->orderPayload(orderId: $orderId), paidFrom: LedgerPostingService::PAID_FROM_GATEWAY, origin: $event->origin);
                $entries[] = ['domain' => $event->domain, 'subject' => 'order #'.$orderId, 'result' => $result];
            }

            if ($event->domain === self::BROKEN_DOMAIN) {
                throw new RuntimeException('source row could not be read');
            }

            $event->respond(lastId: 1, processed: 1, entries: $entries);
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storagePath);

        parent::tearDown();
    }

    public function test_backfilled_journals_get_their_figures_once_per_batch(): void
    {
        $figureService = $this->spy(LedgerJournalFigureService::class);

        $this->artisan('ledger:backfill', ['--domain' => [self::DOMAIN], '--chunk' => 5])->assertExitCode(0);

        $journalIds = $this->journalIds();
        $this->assertCount(2, $journalIds);
        $figureService->shouldHaveReceived('syncJournals')->once()->with($journalIds);
    }

    public function test_live_posting_still_refreshes_figures_per_journal(): void
    {
        app(LedgerPostingService::class)->postOrderPaid(order: $this->orderPayload(orderId: self::FIRST_ORDER_ID), paidFrom: LedgerPostingService::PAID_FROM_GATEWAY);

        $this->assertTrue(LedgerJournalFigure::query()->whereIn('journal_id', $this->journalIds())->exists());
        $this->assertFalse(app(LedgerPostingService::class)->isReplayingBackfill());
    }

    public function test_a_failing_batch_leaves_no_half_posted_journals(): void
    {
        try {
            $this->artisan('ledger:backfill', ['--domain' => [self::BROKEN_DOMAIN], '--chunk' => 5]);
        } catch (RuntimeException) {
        }

        $this->assertSame([], $this->journalIds());
        $this->assertFalse(app(LedgerPostingService::class)->isReplayingBackfill());
    }

    private function journalIds(): array
    {
        return Journal::query()
            ->whereIn('idempotency_key', ['payment:order:'.self::FIRST_ORDER_ID, 'payment:order:'.(self::FIRST_ORDER_ID + 1)])
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function orderPayload(int $orderId): array
    {
        return [
            'id' => $orderId,
            'order_amount' => '100.00',
            'customer_party' => ['customer', '1'],
            'placed_at' => '2025-01-15 10:00:00',
            'business_module' => 'retail',
            'payment_method' => 'ssl_commerz',
        ];
    }
}
