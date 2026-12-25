<?php

namespace Tests\Feature\Tax;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorTaxReportV3Test extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const REPORT_URI = 'api/v3/seller/get-vat-tax-report-list';

    private const WINDOW_START = '2001-03-01';

    private const WINDOW_END = '2001-03-31';

    private const ROW_TAXES = [4.5, 12.25, 0.75, 9.0, 3.5];

    private object $shop;

    private string $token;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $shop = DB::table('shops')->where('author_type', 'vendor')->orderBy('id')->first();

        if ($shop === null) {
            $this->markTestSkipped('No vendor shop in the test database.');
        }

        $this->shop = $shop;
        $this->token = Str::random(50);

        DB::table('sellers')->where('id', $shop->seller_id)->update(['auth_token' => hash('sha256', $this->token)]);
    }

    public function test_each_row_reports_its_own_tax_as_total_vat_amount(): void
    {
        $transactionIds = $this->createDeliveredTransactions();

        $rows = $this->report(['limit' => 10, 'offset' => 1])->json('order_transactions');

        $this->assertCount(count(self::ROW_TAXES), $rows);

        foreach ($rows as $row) {
            $this->assertIsString($row['vat_amount_formats']['total_vat_amount']);
            $this->assertEqualsWithDelta($row['tax'], (float) $row['vat_amount_formats']['total_vat_amount'], 0.0001);
            $this->assertContains($row['id'], $transactionIds);
        }

        $this->assertEqualsCanonicalizing(self::ROW_TAXES, array_column($rows, 'tax'));
    }

    public function test_response_keeps_its_keys_and_summary_over_every_matching_row(): void
    {
        $this->createDeliveredTransactions();

        $response = $this->report(['limit' => 2, 'offset' => 1]);

        $response->assertOk()->assertJsonStructure([
            'total_tax', 'total_orders', 'total_order_amount', 'total_size', 'limit', 'offset',
            'type_wise_taxes_list', 'order_transactions' => [['id', 'tax', 'vat_amount_formats' => ['total_vat_amount', 'all_vat_groups'], 'seller', 'shop', 'order_taxes', 'order']],
        ]);

        $this->assertEqualsWithDelta(array_sum(self::ROW_TAXES), $response->json('total_tax'), 0.0001);
        $this->assertSame(count(self::ROW_TAXES), $response->json('total_orders'));
        $this->assertSame(count(self::ROW_TAXES), $response->json('total_size'));
        $this->assertCount(2, $response->json('order_transactions'));
    }

    public function test_pages_are_sliced_by_limit_and_offset_without_overlap(): void
    {
        $this->createDeliveredTransactions();

        $first = $this->report(['limit' => 2, 'offset' => 1])->json('order_transactions');
        $second = $this->report(['limit' => 2, 'offset' => 2])->json('order_transactions');
        $last = $this->report(['limit' => 2, 'offset' => 3])->json('order_transactions');
        $beyond = $this->report(['limit' => 2, 'offset' => 4])->json('order_transactions');

        $this->assertCount(2, $first);
        $this->assertCount(2, $second);
        $this->assertCount(1, $last);
        $this->assertSame([], $beyond);

        $ids = array_merge(array_column($first, 'id'), array_column($second, 'id'), array_column($last, 'id'));
        $this->assertCount(count(self::ROW_TAXES), array_unique($ids));
    }

    public function test_page_query_is_limited_in_sql_and_runs_no_aggregate_over_all_transactions(): void
    {
        $this->createDeliveredTransactions();

        DB::enableQueryLog();
        $this->report(['limit' => 2, 'offset' => 1])->assertOk();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $limited = array_filter($queries, fn (string $query): bool => str_contains($query, 'from `order_transactions`') && str_contains($query, 'limit 2'));
        $sums = array_filter($queries, fn (string $query): bool => stripos($query, 'sum(') !== false);

        $this->assertCount(1, $limited);
        $this->assertCount(0, $sums);
    }

    public function test_non_positive_limit_answers_without_server_error(): void
    {
        $this->createDeliveredTransactions();

        $this->report(['limit' => -5, 'offset' => 1])->assertOk();
        $this->report(['limit' => 5, 'offset' => 0])->assertOk();
    }

    private function report(array $parameters)
    {
        return $this->getJson(
            self::REPORT_URI.'?'.http_build_query(array_merge(['start_date' => self::WINDOW_START, 'end_date' => self::WINDOW_END], $parameters)),
            ['Authorization' => 'Bearer '.$this->token]
        );
    }

    private function createDeliveredTransactions(): array
    {
        $ids = [];

        foreach (self::ROW_TAXES as $index => $tax) {
            $orderId = DB::table('orders')->insertGetId([
                'order_status' => 'delivered',
                'order_type' => 'default_type',
                'created_at' => self::WINDOW_START.' 10:0'.$index.':00',
                'updated_at' => self::WINDOW_START.' 10:0'.$index.':00',
            ]);

            $ids[] = DB::table('order_transactions')->insertGetId([
                'seller_id' => $this->shop->seller_id,
                'shop_id' => $this->shop->id,
                'order_id' => $orderId,
                'order_amount' => 100 + $index,
                'tax' => $tax,
                'received_by' => 'admin',
                'status' => 'disburse',
                'created_at' => self::WINDOW_START.' 10:0'.$index.':00',
                'updated_at' => self::WINDOW_START.' 10:0'.$index.':00',
            ]);
        }

        return $ids;
    }
}
