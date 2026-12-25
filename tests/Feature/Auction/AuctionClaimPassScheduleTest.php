<?php

namespace Tests\Feature\Auction;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Modules\Auction\app\Console\Commands\ProcessExpiredAuctionClaimsCommand;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\ContractTestCase;

class AuctionClaimPassScheduleTest extends ContractTestCase
{
    use RequiresAuctionAddon;

    private const PASS_OUTPUT_MARKERS = ['Skipping claim rollover', 'expired auction claim job(s)'];

    protected function tearDown(): void
    {
        Cache::forget('illuminate:schedule:interrupt');

        parent::tearDown();
    }

    #[Test]
    public function the_scheduler_starts_one_claim_process_a_minute_instead_of_one_every_ten_seconds(): void
    {
        $claimEvent = $this->claimEvent();

        $this->assertNotNull($claimEvent);
        $this->assertSame('* * * * *', $claimEvent->expression);
        $this->assertFalse($claimEvent->isRepeatable());
        $this->assertStringContainsString('--for='.ProcessExpiredAuctionClaimsCommand::SCHEDULED_REPEAT_SECONDS, $claimEvent->command);
        $this->assertStringContainsString('--every='.ProcessExpiredAuctionClaimsCommand::SCHEDULED_INTERVAL_SECONDS, $claimEvent->command);
        $this->assertTrue($claimEvent->withoutOverlapping);
        $this->assertTrue($claimEvent->runInBackground);
    }

    #[Test]
    public function a_scheduled_claim_process_keeps_the_ten_second_cadence_for_the_whole_minute(): void
    {
        Queue::fake();
        Sleep::fake(syncWithCarbon: true);

        Artisan::call('auction:process-expired-claims', [
            '--for' => ProcessExpiredAuctionClaimsCommand::SCHEDULED_REPEAT_SECONDS,
            '--every' => ProcessExpiredAuctionClaimsCommand::SCHEDULED_INTERVAL_SECONDS,
        ]);

        $this->assertSame(6, $this->passCount(output: Artisan::output()));
        Sleep::assertSleptTimes(5);
    }

    #[Test]
    public function a_manual_run_still_makes_a_single_pass(): void
    {
        Queue::fake();
        Sleep::fake();

        Artisan::call('auction:process-expired-claims');

        $this->assertSame(1, $this->passCount(output: Artisan::output()));
        Sleep::assertNeverSlept();
    }

    #[Test]
    public function a_schedule_interrupt_stops_the_repeating_passes_after_the_current_one(): void
    {
        Queue::fake();
        Sleep::fake();
        Cache::put('illuminate:schedule:interrupt', true, 60);

        Artisan::call('auction:process-expired-claims', ['--for' => 50, '--every' => 10]);

        $this->assertSame(1, $this->passCount(output: Artisan::output()));
        Sleep::assertNeverSlept();
    }

    private function passCount(string $output): int
    {
        return collect(self::PASS_OUTPUT_MARKERS)->sum(fn (string $marker): int => substr_count($output, $marker));
    }

    private function claimEvent(): ?Event
    {
        return collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => Str::contains((string) $event->command, 'auction:process-expired-claims'));
    }
}
