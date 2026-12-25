<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Models\Admin;
use App\Services\New\Analytics\WithdrawRequestAnalyticsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class DisbursementSearchTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const CREATED_AT = '2031-06-10 10:00:00';

    private array $ids = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        foreach ([9340012, 9341200, 9312345] as $id) {
            DB::table('withdraw_requests')->insert(['id' => $id, 'seller_id' => 9340001, 'amount' => 10, 'approved' => 0, 'created_at' => self::CREATED_AT, 'updated_at' => self::CREATED_AT]);
            $this->ids[] = $id;
        }
    }

    #[Test]
    public function a_number_matches_part_of_the_request_number_and_the_bare_prefix_matches_nothing(): void
    {
        $this->assertEqualsCanonicalizing([9340012, 9341200], $this->searchedIds(search: '934'));
        $this->assertEqualsCanonicalizing([9340012, 9341200, 9312345], $this->searchedIds(search: '12'));
        $this->assertSame([9340012], $this->searchedIds(search: 'WD-09340012'));
        $this->assertSame([9340012], $this->searchedIds(search: '#WR-9340012'));
        $this->assertSame([], $this->searchedIds(search: 'WD-'));
        $this->assertSame([], $this->searchedIds(search: 'Taylor'));
    }

    #[Test]
    public function the_top_recipient_tile_shows_the_no_payouts_empty_state_when_nothing_was_requested(): void
    {
        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');

        $this->withSession(['local' => 'en'])
            ->get(route('admin.analytics.disbursement-overview', ['period' => AnalyticsPeriod::CUSTOM, 'from' => '2031-07-01', 'to' => '2031-07-01']))
            ->assertOk()
            ->assertDontSee('bo-disb-top__type', false)
            ->assertSee('No payouts in this period');
    }

    private function searchedIds(string $search): array
    {
        $list = app(WithdrawRequestAnalyticsService::class)->getPeriodList(
            from: Carbon::parse(self::CREATED_AT)->startOfDay(),
            to: Carbon::parse(self::CREATED_AT)->endOfDay(),
            recipient: null,
            searchValue: $search,
            dataLimit: 50,
        );

        return array_values(array_intersect(array_map(fn ($request): int => (int) $request->id, $list->items()), $this->ids));
    }
}
