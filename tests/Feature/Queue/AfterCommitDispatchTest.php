<?php

namespace Tests\Feature\Queue;

use App\Events\RestockProductNotificationEvent;
use App\Listeners\RestockProductNotificationListener;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class AfterCommitDispatchTest extends TestCase
{
    private int $lastJobIdBeforeTest = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);

        $this->lastJobIdBeforeTest = (int) DB::table('jobs')->max('id');
    }

    protected function tearDown(): void
    {
        DB::table('jobs')->where('id', '>', $this->lastJobIdBeforeTest)->delete();

        parent::tearDown();
    }

    public function test_every_database_backed_connection_dispatches_after_commit(): void
    {
        foreach (['database', 'database_exports'] as $connection) {
            $this->assertTrue(config("queue.connections.{$connection}.after_commit"), $connection);
        }
    }

    public function test_rolled_back_transaction_leaves_no_queued_job(): void
    {
        try {
            DB::transaction(function (): void {
                event(new RestockProductNotificationEvent(data: $this->payload()));

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, $this->queuedRestockJobs());
    }

    public function test_committed_transaction_leaves_exactly_one_queued_job(): void
    {
        DB::transaction(function (): void {
            event(new RestockProductNotificationEvent(data: $this->payload()));

            $this->assertSame(0, $this->queuedRestockJobs());
        });

        $this->assertSame(1, $this->queuedRestockJobs());
    }

    private function queuedRestockJobs(): int
    {
        return DB::table('jobs')
            ->where('id', '>', $this->lastJobIdBeforeTest)
            ->where('payload', 'like', '%'.class_basename(RestockProductNotificationListener::class).'%')
            ->count();
    }

    private function payload(): array
    {
        return [
            'topic' => 'after-commit-fixture',
            'title' => 'After commit fixture',
            'description' => 'After commit fixture',
        ];
    }
}
