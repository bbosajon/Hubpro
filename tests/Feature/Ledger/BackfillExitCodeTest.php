<?php

namespace Tests\Feature\Ledger;

use App\Events\LedgerBackfillBatchRequestedEvent;
use App\Observers\Ledger\LedgerObserver;
use App\Services\New\Ledger\LedgerPostingService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class BackfillExitCodeTest extends TestCase
{
    private const FAILING_DOMAIN = 'test_failing_rows';

    private const POSTING_DOMAIN = 'test_posted_rows';

    private string $storagePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storagePath = sys_get_temp_dir().'/ledger-backfill-test-'.uniqid();
        File::ensureDirectoryExists($this->storagePath.'/app');
        $this->app->useStoragePath($this->storagePath);

        LedgerBackfillBatchRequestedEvent::registerDomain(domain: self::FAILING_DOMAIN);
        LedgerBackfillBatchRequestedEvent::registerDomain(domain: self::POSTING_DOMAIN);

        Event::listen(LedgerBackfillBatchRequestedEvent::class, function (LedgerBackfillBatchRequestedEvent $event): void {
            $result = match ($event->domain) {
                self::FAILING_DOMAIN => LedgerObserver::RESULT_FAILED,
                self::POSTING_DOMAIN => LedgerPostingService::RESULT_POSTED,
                default => null,
            };

            if ($result !== null) {
                $event->respond(lastId: 1, processed: 1, entries: [['domain' => $event->domain, 'subject' => 'row #1', 'result' => $result]]);
            }
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storagePath);

        parent::tearDown();
    }

    public function test_backfill_fails_when_a_row_could_not_be_posted(): void
    {
        $this->artisan('ledger:backfill', ['--domain' => [self::FAILING_DOMAIN], '--chunk' => 5])->assertExitCode(1);
    }

    public function test_backfill_succeeds_when_every_row_posted(): void
    {
        $this->artisan('ledger:backfill', ['--domain' => [self::POSTING_DOMAIN], '--chunk' => 5])->assertExitCode(0);
    }

    public function test_module_domains_are_part_of_the_backfill(): void
    {
        $this->assertContains(self::FAILING_DOMAIN, LedgerBackfillBatchRequestedEvent::domains());
        $this->assertContains('orders', LedgerBackfillBatchRequestedEvent::domains());
    }
}
