<?php

namespace Tests\Feature\Analytics;

use App\Services\New\Analytics\DeliveryManAnalyticsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DeliverymanTotalCountTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_total_deliverymen_counts_an_account_without_a_join_date_like_the_active_split(): void
    {
        DB::table('delivery_men')->where('id', DB::table('delivery_men')->min('id'))->update(['created_at' => null]);
        $service = app(DeliveryManAnalyticsService::class);

        $this->assertSame($service->count(), $service->countJoinedBetween(from: null, to: Carbon::now()));
    }

    public function test_a_period_signup_count_still_needs_a_join_date_inside_the_period(): void
    {
        DB::table('delivery_men')->where('id', DB::table('delivery_men')->min('id'))->update(['created_at' => null]);
        $service = app(DeliveryManAnalyticsService::class);

        $this->assertSame(0, $service->countJoinedBetween(from: Carbon::create(2001), to: Carbon::create(2001, 12, 31)));
    }
}
