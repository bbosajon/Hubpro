<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\LedgerEvent;
use App\Models\Admin;
use App\Services\New\Ledger\LedgerPostingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class TransactionOverviewLoyaltyTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const POINT_ROW_ID = 9320011;

    private const PERIOD = ['period' => AnalyticsPeriod::CUSTOM, 'from' => '2001-05-01', 'to' => '2001-05-31'];

    #[Test]
    public function earned_and_taken_back_points_never_appear_as_transactions(): void
    {
        $this->signInAdmin();
        $this->postPointRow(id: self::POINT_ROW_ID, type: LedgerPostingService::LOYALTY_ORDER_PLACE, credit: 500, debit: 0);
        $this->postPointRow(id: self::POINT_ROW_ID + 1, type: LedgerPostingService::LOYALTY_REFUND_ORDER, credit: 0, debit: 200);

        $page = $this->get(route('admin.analytics.transaction-overview', self::PERIOD))->assertOk();

        $this->assertSame(0, $page->viewData('transactions')->total());
        $this->assertArrayNotHasKey(LedgerEvent::LOYALTY_EARNED, $page->viewData('typeOptions'));
        $this->assertArrayNotHasKey(LedgerEvent::LOYALTY_REVERSED, $page->viewData('typeOptions'));
        $this->assertSame('0', $page->viewData('summary')[0]['value']);
        $this->assertSame([], $page->viewData('types')['rows']);
    }

    #[Test]
    public function asking_for_earned_points_by_type_still_lists_nothing(): void
    {
        $this->signInAdmin();
        $this->postPointRow(id: self::POINT_ROW_ID, type: LedgerPostingService::LOYALTY_ORDER_PLACE, credit: 500, debit: 0);

        $page = $this->get(route('admin.analytics.transaction-overview', [...self::PERIOD, 'category' => LedgerEvent::CATEGORY_LOYALTY, 'type' => LedgerEvent::LOYALTY_EARNED]))->assertOk();

        $this->assertSame(0, $page->viewData('transactions')->total());
    }

    private function postPointRow(int $id, string $type, int $credit, int $debit): void
    {
        $result = app(LedgerPostingService::class)->postLoyaltyPointTransaction(pointRow: [
            'id' => $id,
            'user_id' => 1,
            'transaction_id' => 'loyalty-test-'.$id,
            'transaction_type' => $type,
            'credit' => $credit,
            'debit' => $debit,
            'exchange_rate' => 100,
            'business_module' => 'retail',
            'created_at' => '2001-05-10 10:00:00',
        ]);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $result);
    }

    private function signInAdmin(): void
    {
        $this->skipWhenApiDatabaseUnavailable();
        Cache::flush();
        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        $this->withSession(['local' => 'en']);
    }
}
