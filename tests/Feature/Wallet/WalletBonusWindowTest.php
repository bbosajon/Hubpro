<?php

namespace Tests\Feature\Wallet;

use App\Services\New\AddFundBonusCategoryService;
use App\Services\New\WalletTransactionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WalletBonusWindowTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const CUSTOMER_ID = 990071;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        DB::table('add_fund_bonus_categories')->update(['is_active' => 0]);
    }

    public function test_a_bonus_that_ended_earlier_today_no_longer_applies(): void
    {
        $this->bonus(startsAt: now()->subDays(3), endsAt: now()->subMinutes(5));

        $this->assertEquals(0, app(AddFundBonusCategoryService::class)->getApplicableBonusAmount(amount: 1000));
    }

    public function test_a_bonus_that_starts_later_today_does_not_apply_yet(): void
    {
        $this->bonus(startsAt: now()->addHour(), endsAt: now()->addDays(3));

        $this->assertEquals(0, app(AddFundBonusCategoryService::class)->getApplicableBonusAmount(amount: 1000));
    }

    public function test_a_running_bonus_applies(): void
    {
        $this->bonus(startsAt: now()->subHour(), endsAt: now()->addHour());

        $this->assertEquals(50, app(AddFundBonusCategoryService::class)->getApplicableBonusAmount(amount: 1000));
    }

    public function test_ended_bonuses_are_turned_off(): void
    {
        $endedId = $this->bonus(startsAt: now()->subDays(3), endsAt: now()->subMinutes(5));

        app(AddFundBonusCategoryService::class)->expireEndedBonuses();

        $this->assertSame(0, (int) DB::table('add_fund_bonus_categories')->where('id', $endedId)->value('is_active'));
    }

    public function test_the_wallet_summary_counts_the_bonus_as_credit(): void
    {
        $walletTransactionService = app(WalletTransactionService::class);
        $walletTransactionService->recordPaymentMethodTopUp(customerId: self::CUSTOMER_ID, paymentId: 'bonus-window-test', currentBalance: 0, amount: 100, bonusAmount: 20);

        $summary = $walletTransactionService->getTransactionSummary(filters: ['user_id' => self::CUSTOMER_ID]);

        $this->assertSame(120.0, $summary['credit']);
    }

    private function bonus(mixed $startsAt, mixed $endsAt): int
    {
        return (int) DB::table('add_fund_bonus_categories')->insertGetId([
            'title' => 'Window test', 'bonus_type' => 'fixed', 'bonus_amount' => 50, 'min_add_money_amount' => 100, 'max_bonus_amount' => 0,
            'start_date_time' => $startsAt, 'end_date_time' => $endsAt, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
