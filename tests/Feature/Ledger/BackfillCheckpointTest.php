<?php

namespace Tests\Feature\Ledger;

use App\Console\Commands\BackfillLedger;
use App\Events\LedgerBackfillBatchRequestedEvent;
use App\Observers\Ledger\LedgerObserver;
use App\Services\New\Ledger\LedgerPostingService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class BackfillCheckpointTest extends TestCase
{
    private const DOMAIN = 'test_checkpoint_rows';

    private const OTHER_DATABASE = 'another_backfill_database';

    private string $storagePath;

    private array $requestedStartIds = [];

    private array $batchResponses = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->storagePath = sys_get_temp_dir().'/ledger-backfill-checkpoint-test-'.uniqid();
        File::ensureDirectoryExists($this->storagePath.'/app');
        $this->app->useStoragePath($this->storagePath);

        LedgerBackfillBatchRequestedEvent::registerDomain(domain: self::DOMAIN);

        Event::listen(LedgerBackfillBatchRequestedEvent::class, function (LedgerBackfillBatchRequestedEvent $event): void {
            if ($event->domain !== self::DOMAIN) {
                return;
            }

            $this->requestedStartIds[] = $event->afterId;
            $response = array_shift($this->batchResponses);

            if ($response !== null) {
                $event->respond(lastId: $response['last_id'], processed: $response['processed'], entries: $response['entries'] ?? []);
            }
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storagePath);

        parent::tearDown();
    }

    public function test_a_run_without_options_starts_at_zero_even_with_a_saved_checkpoint(): void
    {
        $this->saveCheckpoints(checkpoints: [$this->databaseName() => [self::DOMAIN => 70]]);

        $this->runBackfill(options: []);

        $this->assertSame([0], $this->requestedStartIds);
    }

    public function test_after_id_without_resume_ignores_a_later_saved_checkpoint(): void
    {
        $this->saveCheckpoints(checkpoints: [$this->databaseName() => [self::DOMAIN => 70]]);

        $this->runBackfill(options: ['--after-id' => 40]);

        $this->assertSame([40], $this->requestedStartIds);
    }

    public function test_resume_starts_after_the_saved_checkpoint(): void
    {
        $this->saveCheckpoints(checkpoints: [$this->databaseName() => [self::DOMAIN => 70]]);

        $this->runBackfill(options: ['--resume' => true]);

        $this->assertSame([70], $this->requestedStartIds);
    }

    public function test_resume_with_an_earlier_after_id_keeps_the_saved_checkpoint(): void
    {
        $this->saveCheckpoints(checkpoints: [$this->databaseName() => [self::DOMAIN => 70]]);

        $this->runBackfill(options: ['--resume' => true, '--after-id' => 40]);

        $this->assertSame([70], $this->requestedStartIds);
    }

    public function test_resume_with_a_later_after_id_starts_after_the_after_id(): void
    {
        $this->saveCheckpoints(checkpoints: [$this->databaseName() => [self::DOMAIN => 70]]);

        $this->runBackfill(options: ['--resume' => true, '--after-id' => 90]);

        $this->assertSame([90], $this->requestedStartIds);
    }

    public function test_resume_without_a_saved_checkpoint_starts_at_zero(): void
    {
        $this->runBackfill(options: ['--resume' => true]);

        $this->assertSame([0], $this->requestedStartIds);
    }

    public function test_resume_ignores_a_checkpoint_saved_for_another_database(): void
    {
        $this->saveCheckpoints(checkpoints: [self::OTHER_DATABASE => [self::DOMAIN => 500]]);

        $this->runBackfill(options: ['--resume' => true]);

        $this->assertSame([0], $this->requestedStartIds);
    }

    public function test_a_negative_after_id_starts_at_zero(): void
    {
        $this->runBackfill(options: ['--after-id' => -15]);

        $this->assertSame([0], $this->requestedStartIds);
    }

    public function test_a_run_saves_the_last_finished_id_and_keeps_other_databases_checkpoints(): void
    {
        $this->saveCheckpoints(checkpoints: [self::OTHER_DATABASE => [self::DOMAIN => 500]]);
        $this->batchResponses = [['last_id' => 123, 'processed' => 5], ['last_id' => 140, 'processed' => 2]];

        $this->runBackfill(options: ['--chunk' => 5]);

        $this->assertSame([0, 123], $this->requestedStartIds);
        $this->assertSame([self::OTHER_DATABASE => [self::DOMAIN => 500], $this->databaseName() => [self::DOMAIN => ['last_id' => 140, 'after_id' => 0]]], $this->readCheckpoints());
        $this->assertSame([], glob($this->checkpointPath().'.*.tmp'));
    }

    public function test_a_failed_row_holds_the_checkpoint_before_it_for_the_rest_of_the_run(): void
    {
        $this->batchResponses = [
            ['last_id' => 120, 'processed' => 5, 'entries' => [$this->entry(sourceId: 110, result: LedgerPostingService::RESULT_POSTED), $this->entry(sourceId: 117, result: LedgerObserver::RESULT_FAILED)]],
            ['last_id' => 140, 'processed' => 2],
        ];

        $this->runBackfill(options: ['--chunk' => 5, '--after-id' => 100], exitCode: 1);

        $this->assertSame([100, 120], $this->requestedStartIds);
        $this->assertSame([self::DOMAIN => ['last_id' => 116, 'after_id' => 100]], $this->readCheckpoints()[$this->databaseName()]);
    }

    public function test_a_refused_row_without_a_source_id_keeps_the_checkpoint_at_the_batch_start(): void
    {
        $this->batchResponses = [
            ['last_id' => 123, 'processed' => 5],
            ['last_id' => 140, 'processed' => 2, 'entries' => [['domain' => self::DOMAIN, 'subject' => 'row', 'result' => LedgerObserver::RESULT_REFUSED]]],
        ];

        $this->runBackfill(options: ['--chunk' => 5]);

        $this->assertSame([self::DOMAIN => ['last_id' => 123, 'after_id' => 0]], $this->readCheckpoints()[$this->databaseName()]);
    }

    public function test_a_rerun_after_a_failed_row_retries_from_that_row(): void
    {
        $this->batchResponses = [['last_id' => 120, 'processed' => 2, 'entries' => [$this->entry(sourceId: 117, result: LedgerObserver::RESULT_FAILED)]]];
        $this->runBackfill(options: ['--chunk' => 5, '--after-id' => 100], exitCode: 1);

        $this->requestedStartIds = [];
        $this->runBackfill(options: ['--resume' => true, '--after-id' => 100]);

        $this->assertSame([116], $this->requestedStartIds);
    }

    public function test_resume_ignores_a_checkpoint_saved_with_another_after_id(): void
    {
        $this->saveCheckpoints(checkpoints: [$this->databaseName() => [self::DOMAIN => ['last_id' => 900, 'after_id' => 500]]]);

        $this->runBackfill(options: ['--resume' => true, '--after-id' => 40]);

        $this->assertSame([40], $this->requestedStartIds);
    }

    public function test_resume_continues_a_checkpoint_saved_with_the_same_after_id(): void
    {
        $this->saveCheckpoints(checkpoints: [$this->databaseName() => [self::DOMAIN => ['last_id' => 900, 'after_id' => 40]]]);

        $this->runBackfill(options: ['--resume' => true, '--after-id' => 40]);

        $this->assertSame([900], $this->requestedStartIds);
    }

    public function test_forgetting_a_databases_checkpoints_keeps_the_other_databases(): void
    {
        $this->saveCheckpoints(checkpoints: [$this->databaseName() => [self::DOMAIN => 70], self::OTHER_DATABASE => [self::DOMAIN => 500]]);

        BackfillLedger::forgetCheckpointsOf(databaseName: $this->databaseName());

        $this->assertSame([self::OTHER_DATABASE => [self::DOMAIN => 500]], $this->readCheckpoints());
    }

    public function test_forgetting_a_database_without_checkpoints_leaves_the_file_unchanged(): void
    {
        $this->saveCheckpoints(checkpoints: [self::OTHER_DATABASE => [self::DOMAIN => 500]]);
        $before = File::get($this->checkpointPath());

        BackfillLedger::forgetCheckpointsOf(databaseName: $this->databaseName());

        $this->assertSame($before, File::get($this->checkpointPath()));
    }

    public function test_forgetting_checkpoints_without_a_checkpoint_file_creates_none(): void
    {
        BackfillLedger::forgetCheckpointsOf(databaseName: $this->databaseName());

        $this->assertFileDoesNotExist($this->checkpointPath());
    }

    public function test_after_forgetting_a_databases_checkpoints_resume_starts_at_zero(): void
    {
        $this->saveCheckpoints(checkpoints: [$this->databaseName() => [self::DOMAIN => 70]]);

        BackfillLedger::forgetCheckpointsOf(databaseName: $this->databaseName());
        $this->runBackfill(options: ['--resume' => true]);

        $this->assertSame([0], $this->requestedStartIds);
    }

    private function runBackfill(array $options, int $exitCode = 0): void
    {
        $this->artisan('ledger:backfill', ['--domain' => [self::DOMAIN], ...$options])->assertExitCode($exitCode);
    }

    private function entry(int $sourceId, string $result): array
    {
        return ['domain' => self::DOMAIN, 'subject' => 'row #'.$sourceId, 'result' => $result, 'source_id' => $sourceId];
    }

    private function databaseName(): string
    {
        return (string) config('database.connections.'.config('database.default').'.database');
    }

    private function checkpointPath(): string
    {
        return $this->storagePath.'/app/ledger-backfill-checkpoint.json';
    }

    private function saveCheckpoints(array $checkpoints): void
    {
        File::put($this->checkpointPath(), json_encode($checkpoints, JSON_PRETTY_PRINT));
    }

    private function readCheckpoints(): array
    {
        return json_decode(File::get($this->checkpointPath()), true);
    }
}
