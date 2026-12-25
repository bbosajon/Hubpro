<?php

namespace Tests\Feature\Queue;

use App\Jobs\DispatchErpWebhookJob;
use App\Jobs\GenerateReportExportJob;
use App\Jobs\GenerateSiteMapJob;
use App\Jobs\SyncLanguagesWithMasterJob;
use App\Jobs\TranslateLanguageJob;
use App\Providers\AppServiceProvider;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Events\QueueBusy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Auction\app\Jobs\ProcessAuctionClaimJob;
use Modules\Auction\app\Jobs\SendAuctionNotificationChunkJob;
use Modules\Auction\app\Listeners\AuctionNewBidPlacedListener;
use Modules\Auction\app\Traits\QueuedOnAuctionNotificationsQueue;
use ReflectionClass;
use Tests\TestCase;

class SchedulerTopologyTest extends TestCase
{
    private const MUTEX_DAY_MINUTES = 1440;

    private const QUEUED_CLASS_DIRECTORIES = ['app/Listeners', 'app/Jobs', 'Modules/*/app/Listeners', 'Modules/*/app/Jobs'];

    public function test_scheduled_workers_consume_every_queue_a_producer_writes_to_except_exports(): void
    {
        $producerQueues = $this->producerQueues()
            ->reject(fn (string $queue) => $queue === GenerateSiteMapJob::QUEUE)
            ->sort()
            ->values()
            ->all();

        $consumedQueues = collect($this->workerQueues(command: $this->workerEvent(worker: 'high')->command))
            ->merge($this->workerQueues(command: $this->workerEvent(worker: 'default')->command))
            ->merge(config('queue.workers.auctions.queues'))
            ->sort()
            ->values()
            ->all();

        $this->assertSame($producerQueues, $consumedQueues);
    }

    public function test_the_high_queue_has_a_worker_of_its_own_so_slow_default_or_low_jobs_never_hold_it_up(): void
    {
        $this->assertSame(['high'], $this->workerQueues(command: $this->workerEvent(worker: 'high')->command));
        $this->assertSame(['default', 'low'], $this->workerQueues(command: $this->workerEvent(worker: 'default')->command));
    }

    public function test_long_jobs_run_on_the_low_queue(): void
    {
        $this->assertSame('low', TranslateLanguageJob::QUEUE);
        $this->assertSame('low', SyncLanguagesWithMasterJob::QUEUE);
        $this->assertSame('low', (new DispatchErpWebhookJob)->queue);
    }

    public function test_auction_queues_have_their_own_worker_so_they_never_wait_behind_default_or_high(): void
    {
        $auctionEvent = $this->scheduledEvents()->first(
            fn (Event $event) => Str::contains((string) $event->command, ' queue:work database --queue=auctions,auction_bids,auction_notifications ')
        );

        $this->assertNotNull($auctionEvent);
        $this->assertSame(['auctions', 'auction_bids', 'auction_notifications'], $this->workerQueues(command: $auctionEvent->command));
        $this->assertSame(SendAuctionNotificationChunkJob::BID_QUEUE, $this->defaultProperty(class: AuctionNewBidPlacedListener::class, property: 'queue'));
        $this->assertGreaterThan(
            $this->workerOption(command: $auctionEvent->command, option: 'max-time') + $this->workerOption(command: $auctionEvent->command, option: 'timeout'),
            config('queue.workers.auctions.mutex_minutes') * 60
        );
    }

    public function test_export_queue_is_consumed_only_by_the_exports_worker(): void
    {
        foreach (['high', 'default'] as $worker) {
            $this->assertNotContains(GenerateSiteMapJob::QUEUE, $this->workerQueues(command: $this->workerEvent(worker: $worker)->command));
            $this->assertNotContains(GenerateReportExportJob::QUEUE, $this->workerQueues(command: $this->workerEvent(worker: $worker)->command));
        }
        $this->assertSame([GenerateSiteMapJob::QUEUE], $this->workerQueues(command: $this->exportsWorkerEvent()->command));
        $this->assertStringContainsString(' queue:work database_exports ', $this->exportsWorkerEvent()->command);
    }

    public function test_retry_after_outlasts_every_job_timeout_on_its_connection(): void
    {
        $mainRetryAfter = config('queue.connections.database.retry_after');

        foreach ($this->shortJobTimeouts() as $class => $timeout) {
            $this->assertGreaterThan($timeout, $mainRetryAfter, $class.' can be re-reserved while still running');
        }

        foreach (['high', 'default'] as $worker) {
            $this->assertGreaterThan($this->workerOption(command: $this->workerEvent(worker: $worker)->command, option: 'timeout'), $mainRetryAfter);
        }

        $exportsRetryAfter = config('queue.connections.database_exports.retry_after');

        $this->assertGreaterThan($this->defaultProperty(class: GenerateReportExportJob::class, property: 'timeout'), $exportsRetryAfter);
        $this->assertGreaterThan($this->defaultProperty(class: GenerateSiteMapJob::class, property: 'timeout'), $exportsRetryAfter);
        $this->assertGreaterThan($this->workerOption(command: $this->exportsWorkerEvent()->command, option: 'timeout'), $exportsRetryAfter);
    }

    public function test_exports_worker_mutex_outlasts_its_max_time_plus_one_sitemap_build(): void
    {
        $event = $this->exportsWorkerEvent();
        $requiredSeconds = $this->workerOption(command: $event->command, option: 'max-time')
            + $this->defaultProperty(class: GenerateSiteMapJob::class, property: 'timeout');

        $this->assertTrue($event->withoutOverlapping);
        $this->assertGreaterThanOrEqual($requiredSeconds, $event->expiresAt * 60);
    }

    public function test_each_database_worker_mutex_outlasts_its_max_time_plus_its_job_timeout(): void
    {
        foreach (['high', 'default'] as $worker) {
            $event = $this->workerEvent(worker: $worker);
            $requiredSeconds = $this->workerOption(command: $event->command, option: 'max-time')
                + $this->workerOption(command: $event->command, option: 'timeout');

            $this->assertTrue($event->withoutOverlapping);
            $this->assertGreaterThanOrEqual($requiredSeconds, $event->expiresAt * 60);
            $this->assertSame(6, config('queue.workers.'.$worker.'.mutex_minutes'));
        }
    }

    public function test_no_scheduled_mutex_lasts_a_full_day(): void
    {
        $dayLongMutexes = $this->scheduledEvents()
            ->filter(fn (Event $event) => $event->withoutOverlapping && $event->expiresAt >= self::MUTEX_DAY_MINUTES)
            ->map(fn (Event $event) => $event->command ?? $event->description)
            ->values()
            ->all();

        $this->assertSame([], $dayLongMutexes);
    }

    public function test_housekeeping_commands_are_scheduled(): void
    {
        $commands = $this->scheduledEvents()->map(fn (Event $event) => (string) ($event->command ?? $event->description))->implode("\n");

        $this->assertStringContainsString('queue:prune-failed --hours=168', $commands);
        $this->assertStringContainsString('queue:monitor ', $commands);
        $this->assertStringContainsString('product-views:prune', $commands);
    }

    public function test_time_sensitive_queues_are_reported_busy_at_a_lower_backlog_than_the_rest(): void
    {
        $monitors = $this->scheduledEvents()
            ->map(fn (Event $event) => (string) ($event->command ?? $event->description))
            ->filter(fn (string $command) => Str::startsWith($command, 'queue:monitor '))
            ->mapWithKeys(fn (string $command) => [$this->workerOption(command: $command, option: 'max') => $this->workerQueues(command: str_replace('queue:monitor ', '--queue=', $command))]);

        $this->assertSame(['database:high', 'database:auction_bids'], $monitors[50]);
        $this->assertContains('database:default', $monitors[1000]);
        $this->assertContains('database_exports:exports', $monitors[1000]);
    }

    public function test_a_busy_queue_is_logged_as_critical(): void
    {
        Log::spy();

        event(new QueueBusy(connection: 'database', queue: 'high', size: 75));

        Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context = []): bool => $message === 'Queue is backing up'
            && $context === ['connection' => 'database', 'queue' => 'high', 'size' => 75])->once();
    }

    public function test_expired_report_exports_are_pruned_daily(): void
    {
        $pruneEvent = $this->scheduledEvents()->first(fn (Event $event) => Str::contains((string) $event->command, 'exports:prune'));

        $this->assertNotNull($pruneEvent, 'exports:prune is not scheduled, so expired report exports and their files are never removed.');
        $this->assertSame('25 3 * * *', $pruneEvent->expression);
        $this->assertTrue($pruneEvent->withoutOverlapping);
    }

    public function test_documented_long_lived_workers_drain_the_export_queue_only_on_the_export_job_connection(): void
    {
        $documentedWorkers = $this->documentedWorkers();

        $this->assertNotEmpty($documentedWorkers);

        foreach ($documentedWorkers as ['connection' => $connection, 'queues' => $queues]) {
            if (in_array(GenerateReportExportJob::QUEUE, $queues, true)) {
                $this->assertSame(GenerateReportExportJob::CONNECTION, $connection, 'A documented worker drains exports on ['.$connection.'], so a running export can be re-reserved before it finishes.');
            }
        }

        $this->assertContains(
            GenerateReportExportJob::CONNECTION,
            array_column($documentedWorkers, 'connection'),
            'operations.md documents no long-lived worker for the export queue.',
        );
    }

    public function test_a_worker_missing_from_a_stale_queue_config_is_skipped_instead_of_breaking_boot(): void
    {
        config(['queue.workers.high' => null, 'queue.workers.exports' => null]);

        $schedule = new Schedule;
        $provider = app()->getProvider(AppServiceProvider::class);
        (fn () => $this->registerQueueWorkerSchedules(schedule: $schedule))->call($provider);

        $commands = collect($schedule->events())->map(fn (Event $event) => (string) $event->command);

        $this->assertCount(1, $commands);
        $this->assertStringContainsString('--queue='.implode(',', config('queue.workers.default.queues')).' ', $commands->first());
    }

    private function documentedWorkers(): array
    {
        $operations = str_replace("\\\n", ' ', (string) file_get_contents(base_path('.claude/docs/operations.md')));

        preg_match_all('/queue:work\s+(\S+)\s+--queue=([^\s`]+)/', $operations, $matches, PREG_SET_ORDER);

        return array_map(
            fn (array $match): array => ['connection' => $match[1], 'queues' => explode(',', $match[2])],
            $matches,
        );
    }

    private function scheduledEvents(): Collection
    {
        return collect(app(Schedule::class)->events());
    }

    private function workerEvent(string $worker): Event
    {
        return $this->scheduledEvents()->first(
            fn (Event $event) => Str::contains((string) $event->command, ' queue:work '.config('queue.workers.'.$worker.'.connection').' --queue='.implode(',', config('queue.workers.'.$worker.'.queues')).' ')
        );
    }

    private function exportsWorkerEvent(): Event
    {
        return $this->scheduledEvents()->first(
            fn (Event $event) => Str::contains((string) $event->command, ' queue:work '.config('queue.workers.exports.connection').' ')
        );
    }

    private function workerQueues(string $command): array
    {
        preg_match('/--queue=([^\s\'"]+)/', $command, $matches);

        return explode(',', $matches[1]);
    }

    private function workerOption(string $command, string $option): int
    {
        preg_match('/--'.preg_quote($option, '/').'=(\d+)/', $command, $matches);

        return (int) $matches[1];
    }

    private function producerQueues(): Collection
    {
        return $this->queuedClasses()
            ->map(fn (string $class) => $this->defaultProperty(class: $class, property: 'queue')
                ?? (defined($class.'::QUEUE') ? constant($class.'::QUEUE') : config('queue.connections.database.queue')))
            ->push((new ProcessAuctionClaimJob(auctionProductId: 0))->queue)
            ->push($this->defaultProperty(class: QueuedOnAuctionNotificationsQueue::class, property: 'queue'))
            ->unique();
    }

    private function shortJobTimeouts(): array
    {
        return $this->queuedClasses()
            ->push(QueuedOnAuctionNotificationsQueue::class)
            ->reject(fn (string $class) => $this->defaultProperty(class: $class, property: 'queue') === GenerateSiteMapJob::QUEUE
                || defined($class.'::QUEUE') && constant($class.'::QUEUE') === GenerateSiteMapJob::QUEUE)
            ->mapWithKeys(fn (string $class) => [$class => $this->defaultProperty(class: $class, property: 'timeout')])
            ->filter()
            ->all();
    }

    private function queuedClasses(): Collection
    {
        return collect(self::QUEUED_CLASS_DIRECTORIES)
            ->flatMap(fn (string $directory) => glob(base_path($directory.'/*.php')))
            ->map(fn (string $path) => $this->classFromFile(path: $path))
            ->filter(fn (?string $class) => $class !== null && class_exists($class) && is_subclass_of($class, ShouldQueue::class))
            ->values();
    }

    private function classFromFile(string $path): ?string
    {
        $source = file_get_contents($path);

        if (! preg_match('/^namespace\s+([^;]+);/m', $source, $namespace) || ! preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $source, $class)) {
            return null;
        }

        return $namespace[1].'\\'.$class[1];
    }

    private function defaultProperty(string $class, string $property): mixed
    {
        return (new ReflectionClass($class))->getDefaultProperties()[$property] ?? null;
    }
}
