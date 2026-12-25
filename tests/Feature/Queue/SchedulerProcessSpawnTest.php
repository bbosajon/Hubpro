<?php

namespace Tests\Feature\Queue;

use App\Observers\Ledger\LoyaltyPointTransactionLedgerObserver;
use App\Providers\AppServiceProvider;
use App\Services\New\Ledger\LedgerOutboxService;
use App\Services\New\ProductPortfolioCountService;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class SchedulerProcessSpawnTest extends TestCase
{
    use DatabaseTransactions;

    private const IN_PROCESS_TASKS = ['products:refresh-clearance-prices', 'queue:monitor '];

    public function test_no_task_repeats_inside_the_minute_so_schedule_run_exits_instead_of_polling_for_sixty_seconds(): void
    {
        $subMinuteEvents = $this->scheduledEvents()
            ->filter(fn (Event $event): bool => $event->isRepeatable())
            ->map(fn (Event $event): string => $event->command ?? $event->description)
            ->values()
            ->all();

        $this->assertSame([], $subMinuteEvents);
    }

    public function test_a_scheduled_worker_is_not_started_while_its_queues_are_empty(): void
    {
        DB::table('jobs')->delete();

        foreach ($this->workerEvents() as $workerName => $event) {
            $this->assertFalse($event->filtersPass(app()), $workerName.' worker would boot only to find its queues empty.');
        }
    }

    public function test_a_scheduled_worker_starts_once_one_of_its_queues_holds_a_job(): void
    {
        DB::table('jobs')->delete();
        $this->queueJob(queue: 'low');

        $workerEvents = $this->workerEvents();

        $this->assertTrue($workerEvents['default']->filtersPass(app()));
        $this->assertFalse($workerEvents['high']->filtersPass(app()));
        $this->assertFalse($workerEvents['exports']->filtersPass(app()));
    }

    public function test_the_ledger_outbox_retry_starts_only_when_an_entry_is_due(): void
    {
        DB::table('ledger_outbox')->whereNull('posted_at')->delete();
        $event = $this->commandEvent(command: 'ledger:post-outbox');

        $this->assertFalse($event->filtersPass(app()));

        $entry = app(LedgerOutboxService::class)->enqueue(
            observer: LoyaltyPointTransactionLedgerObserver::class,
            event: LoyaltyPointTransactionLedgerObserver::OUTBOX_EVENT_LOYALTY,
            sourceId: 'scheduler-spawn-test',
        );
        DB::table('ledger_outbox')->where('id', $entry['id'])->update(['next_attempt_at' => now()->subMinute()]);

        $this->assertTrue($event->filtersPass(app()));
    }

    public function test_the_portfolio_count_refresh_starts_only_when_the_counts_are_stale_or_missing(): void
    {
        $event = $this->commandEvent(command: 'products:refresh-portfolio-counts');

        app(ProductPortfolioCountService::class)->rebuild();

        $this->assertFalse($event->filtersPass(app()));

        DB::table('product_portfolio_counts')->delete();

        $this->assertTrue($event->filtersPass(app()));
    }

    public function test_quick_tasks_run_inside_the_scheduler_process_instead_of_booting_their_own(): void
    {
        foreach (self::IN_PROCESS_TASKS as $task) {
            $this->assertNull($this->scheduledEvents()->first(fn (Event $event): bool => Str::contains((string) $event->command, $task)), $task.' still starts a process of its own.');
            $this->assertNotNull($this->scheduledEvents()->first(fn (Event $event): bool => $event instanceof CallbackEvent && Str::startsWith((string) $event->description, $task)), $task.' is no longer scheduled.');
        }
    }

    public function test_a_check_that_cannot_answer_still_starts_the_task(): void
    {
        $provider = app()->getProvider(AppServiceProvider::class);

        $hasWork = (fn (): bool => $this->hasWorkOrUnknown(hasWork: fn (): bool => throw new RuntimeException('ledger_outbox is missing')))->call($provider);

        $this->assertTrue($hasWork);
    }

    private function workerEvents(): array
    {
        return collect(['high', 'default', 'exports'])
            ->mapWithKeys(fn (string $workerName): array => [$workerName => $this->scheduledEvents()->first(
                fn (Event $event): bool => Str::contains((string) $event->command, ' queue:work '.config('queue.workers.'.$workerName.'.connection').' --queue='.implode(',', config('queue.workers.'.$workerName.'.queues')).' ')
            )])
            ->all();
    }

    private function commandEvent(string $command): Event
    {
        return $this->scheduledEvents()->first(fn (Event $event): bool => Str::contains((string) $event->command, $command));
    }

    private function queueJob(string $queue): void
    {
        DB::table('jobs')->insert([
            'queue' => $queue,
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->getTimestamp(),
            'created_at' => now()->getTimestamp(),
        ]);
    }

    private function scheduledEvents(): Collection
    {
        return collect(app(Schedule::class)->events());
    }
}
