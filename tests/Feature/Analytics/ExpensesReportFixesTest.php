<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\LedgerEvent;
use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class ExpensesReportFixesTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const OCCURRED_AT = '2099-05-10 10:00:00';

    private const ORDER_SOURCE_ID = '9330001';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        $this->withSession(['local' => 'en']);
        $this->journal(sourceType: 'order', sourceId: self::ORDER_SOURCE_ID, segment: 'retail', debitCode: '5000', amount: 12);
        $this->journal(sourceType: 'wallet_transaction', sourceId: (string) Str::uuid(), segment: null, debitCode: '5100', amount: 8);
    }

    #[Test]
    public function the_auction_module_is_not_offered_and_is_refused(): void
    {
        $response = $this->get(route('admin.analytics.expenses-overview', $this->period()));

        $response->assertOk();
        $response->assertDontSee('<option value="auction"', false);
        $this->get(route('admin.analytics.expenses-overview', $this->period() + ['business_module' => 'auction']))->assertSessionHasErrors('business_module');
    }

    #[Test]
    public function the_search_finds_a_source_typed_as_it_is_shown(): void
    {
        foreach (['Order #'.self::ORDER_SOURCE_ID, '#'.self::ORDER_SOURCE_ID, self::ORDER_SOURCE_ID] as $search) {
            $this->get(route('admin.analytics.expenses-overview', $this->period() + ['search' => $search]))
                ->assertOk()
                ->assertSee('1–1 of 1 entry', false);
        }
    }

    #[Test]
    public function a_cost_not_tied_to_a_module_reads_common_and_labels_keep_their_case(): void
    {
        $response = $this->get(route('admin.analytics.expenses-overview', $this->period()));

        $response->assertSee('<td>Common</td>', false);
        $response->assertDontSee('bo-bar__name text-capitalize', false);
    }

    private function period(): array
    {
        return ['period' => AnalyticsPeriod::CUSTOM, 'from' => '2099-05-10', 'to' => '2099-05-10'];
    }

    private function journal(string $sourceType, string $sourceId, ?string $segment, string $debitCode, float $amount): void
    {
        $key = 'test-'.Str::uuid();
        $journalId = DB::table('ledger_journals')->insertGetId([
            'number' => 'JV-TEST-'.Str::upper(Str::random(12)),
            'event' => LedgerEvent::ORDER_DELIVERED,
            'idempotency_key' => $key,
            'payload_hash' => hash('sha256', $key),
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'occurred_at' => self::OCCURRED_AT,
            'period' => '2099-05',
            'segment' => $segment,
            'currency' => 'USD',
            'origin' => 'live',
            'created_at' => now(),
        ]);

        foreach ([[$debitCode, $amount, 0], ['1100', 0, $amount]] as $lineNumber => [$code, $debit, $credit]) {
            DB::table('ledger_entries')->insert([
                'journal_id' => $journalId,
                'line_no' => $lineNumber + 1,
                'account_id' => DB::table('ledger_accounts')->where('code', $code)->value('id'),
                'debit' => $debit,
                'credit' => $credit,
                'segment' => $segment,
                'occurred_at' => self::OCCURRED_AT,
                'period' => '2099-05',
                'origin' => 'live',
            ]);
        }
    }
}
