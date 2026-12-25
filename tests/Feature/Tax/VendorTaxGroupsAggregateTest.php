<?php

namespace Tests\Feature\Tax;

use App\Services\New\OrderTaxService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\TaxModule\app\Models\OrderTax;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorTaxGroupsAggregateTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private OrderTaxService $orderTaxService;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->orderTaxService = app(OrderTaxService::class);
    }

    public function test_aggregate_matches_the_hydrated_breakdown(): void
    {
        $orderIds = $this->seedTaxRows();

        $expected = $this->orderTaxService->getTaxBreakdown(
            orderTaxes: $this->orderTaxService->getList(dataLimit: 'all', filters: ['order_id' => $orderIds]),
        );

        $actual = $this->orderTaxService->getTaxBreakdownForOrders(orderIds: $orderIds);

        $this->assertNotEmpty($actual);
        $this->assertEquals($expected, $actual);
    }

    public function test_aggregate_accepts_an_order_id_subquery_and_hydrates_no_rows(): void
    {
        $orderIds = $this->seedTaxRows();
        $hydrated = 0;
        OrderTax::retrieved(function () use (&$hydrated): void {
            $hydrated++;
        });

        $subquery = DB::table('order_taxes')->whereIn('order_id', $orderIds)->select('order_id');

        $actual = $this->orderTaxService->getTaxBreakdownForOrders(orderIds: $subquery);

        $this->assertSame(0, $hydrated);
        $this->assertEquals($this->orderTaxService->getTaxBreakdownForOrders(orderIds: $orderIds), $actual);
    }

    public function test_aggregate_is_empty_without_orders(): void
    {
        $this->assertSame([], $this->orderTaxService->getTaxBreakdownForOrders(orderIds: []));
    }

    public function test_tax_names_differing_only_by_case_stay_separate_groups(): void
    {
        $orderIds = $this->seedTaxRows(rows: fn (int $base): array => [
            [$base, 'basic', 'VAT', 5, 1.0],
            [$base, 'basic', 'Vat', 5, 2.0],
            [$base + 1, 'basic', 'VAT', 5, 3.0],
        ]);

        $expected = $this->orderTaxService->getTaxBreakdown(
            orderTaxes: $this->orderTaxService->getList(dataLimit: 'all', filters: ['order_id' => $orderIds]),
        );
        $actual = $this->orderTaxService->getTaxBreakdownForOrders(orderIds: $orderIds);

        $this->assertCount(2, $actual[0]['rows']);
        $this->assertEquals($expected, $actual);
    }

    private function seedTaxRows(?callable $rows = null): array
    {
        $base = random_int(900000000, 990000000);
        $orderIds = [$base, $base + 1];

        $rows = $rows !== null ? $rows($base) : [
            [$base, 'basic', 'vat', 5, 10.5],
            [$base + 1, 'basic', 'vat', 5, 4.25],
            [$base + 1, 'basic', 'service tax', 2, 1.1],
            [$base, 'shipping_cost', 'vat', 5, 0.75],
        ];

        foreach ($rows as [$orderId, $taxOn, $taxName, $rate, $amount]) {
            DB::table('order_taxes')->insert([
                'tax_name' => $taxName,
                'tax_type' => 'order_wise',
                'tax_on' => $taxOn,
                'tax_rate' => $rate,
                'tax_amount' => $amount,
                'order_id' => $orderId,
                'tax_id' => 1,
                'system_tax_setup_id' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $orderIds;
    }
}
