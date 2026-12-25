<?php

namespace Tests\Feature\Tax;

use App\Enums\BusinessModule;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\TaxModule\app\Traits\AdminTaxReportManagement;
use Modules\TaxModule\app\Traits\VatTaxManagement;
use stdClass;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\SnapshotRecorder;
use Tests\TestCase;

class FrozenTaxApiSnapshotTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use VatTaxManagement;

    private const TAX_LIST_URI = 'api/v1/vat-tax/get-taxVat-list';

    private const VENDOR_REPORT_URI = 'api/v3/seller/get-vat-tax-report-list';

    private const SELLER_TOKEN = 'xct40snapshottokenxct40snapshottokenxct40snapshot01';

    private const REPORT_WINDOW = ['start_date' => '2001-04-01', 'end_date' => '2001-04-30'];

    private const TAXABLE_ID = 990000402;

    private SnapshotRecorder $snapshots;

    private int $systemTaxSetupId = 0;

    private array $tokens = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->snapshots = new SnapshotRecorder('tax-module');
    }

    public function test_v1_tax_list_response_is_unchanged(): void
    {
        $this->createTaxListFixture();

        $this->assertMatchesSnapshot('v1-tax-list', $this->getJson(self::TAX_LIST_URI.'?limit=2&offset=1'), 'tax');
    }

    public function test_v1_tax_list_validation_error_is_unchanged(): void
    {
        $this->assertMatchesSnapshot('v1-tax-list-invalid-limit', $this->getJson(self::TAX_LIST_URI.'?limit=abc&offset=x'), 'tax');
    }

    public function test_v3_vendor_tax_report_first_page_is_unchanged(): void
    {
        $this->createVendorReportFixture();

        $this->assertMatchesSnapshot('v3-vendor-tax-report-page-1', $this->vendorReport(['limit' => 2, 'offset' => 1]), 'report');
    }

    public function test_v3_vendor_tax_report_second_page_and_search_are_unchanged(): void
    {
        $this->createVendorReportFixture();

        $this->assertMatchesSnapshot('v3-vendor-tax-report-page-2', $this->vendorReport(['limit' => 2, 'offset' => 2]), 'report');
        $this->assertMatchesSnapshot('v3-vendor-tax-report-search-miss', $this->vendorReport(['limit' => 2, 'offset' => 1, 'search' => 'no-shop-matches-xct40']), 'report');
        $this->assertMatchesSnapshot('v3-vendor-tax-report-negative-limit', $this->vendorReport(['limit' => -1, 'offset' => 1]), 'report');
        $this->vendorReport(['limit' => 0, 'offset' => 1])->assertStatus(500);
    }

    public function test_v3_vendor_tax_report_rejects_an_unknown_token_unchanged(): void
    {
        $response = $this->getJson(self::VENDOR_REPORT_URI.'?'.http_build_query(self::REPORT_WINDOW), ['Authorization' => 'Bearer unknown-token-unknown-token-unknown-token-xct40']);

        $this->assertMatchesSnapshot('v3-vendor-tax-report-unauthorized', $response, 'report');
    }

    public function test_inactive_system_vat_tax_placeholder_is_unchanged(): void
    {
        $placeholder = self::getInactiveSystemVatTax(businessModule: BusinessModule::WHOLESALE);

        $this->assertFalse($placeholder->exists);
        $this->assertSame([], $placeholder->additionalData->all());
        $this->assertSame([
            'tax_type' => 'order_wise',
            'country_code' => null,
            'tax_payer' => 'vendor',
            'business_module' => BusinessModule::WHOLESALE,
            'is_default' => 1,
            'is_active' => 0,
            'is_included' => 0,
            'tax_ids' => [],
        ], array_intersect_key($placeholder->toArray(), array_flip(['tax_type', 'country_code', 'tax_payer', 'business_module', 'is_default', 'is_active', 'is_included', 'tax_ids'])));
    }

    public function test_adding_and_updating_tax_data_writes_the_same_taxable_rows(): void
    {
        DB::table('system_tax_setups')->where('business_module', BusinessModule::AUCTION)->update(['is_default' => 0]);
        $this->systemTaxSetupId = DB::table('system_tax_setups')->insertGetId([
            'tax_type' => 'product_wise',
            'tax_payer' => 'vendor',
            'business_module' => BusinessModule::AUCTION,
            'is_default' => 1,
            'is_active' => 1,
            'is_included' => 0,
        ]);
        $published = getCheckAddonPublishedStatus(moduleName: 'TaxModule');

        self::getAddTaxData(taxableType: Product::class, taxableId: self::TAXABLE_ID, taxIds: ['3', '1'], businessModule: BusinessModule::AUCTION);

        $this->assertSame($published ? [[3, 'tax_for_orders'], [1, 'tax_for_orders']] : [], $this->taxableRows());

        self::getUpdateTaxData(taxableType: Product::class, taxableId: self::TAXABLE_ID, taxIds: ['1', '3'], oldTaxIds: [1, 3], businessModule: BusinessModule::AUCTION);

        $this->assertSame($published ? [[3, 'tax_for_orders'], [1, 'tax_for_orders']] : [], $this->taxableRows());

        self::getUpdateTaxData(taxableType: Product::class, taxableId: self::TAXABLE_ID, taxIds: ['5'], oldTaxIds: [1, 3], businessModule: BusinessModule::AUCTION);

        $this->assertSame($published ? [[5, 'tax_for_orders']] : [], $this->taxableRows());

        DB::table('system_tax_setups')->where('id', $this->systemTaxSetupId)->update(['is_active' => 0]);

        self::getUpdateTaxData(taxableType: Product::class, taxableId: self::TAXABLE_ID, taxIds: ['7'], oldTaxIds: [5], businessModule: BusinessModule::AUCTION);
        self::getAddTaxData(taxableType: Product::class, taxableId: self::TAXABLE_ID, taxIds: ['8'], businessModule: BusinessModule::AUCTION);

        $this->assertSame([], $this->taxableRows());
    }

    public function test_admin_tax_rates_are_keyed_by_id_per_source(): void
    {
        $first = $this->insertTax(name: 'XC T40 Rate A', rate: 5, createdAt: '2001-01-02 00:00:00', active: 1);
        $second = $this->insertTax(name: 'XC T40 Rate B', rate: 7, createdAt: '2001-01-01 00:00:00', active: 1);

        $request = Request::create('/', 'GET', [
            'tax_rate' => [$second, $first],
            'tax_on_delivery_charge_commission' => [$first],
            'tax_on_order_commission' => [$second],
            'calculate_tax_on' => 'separate_source',
        ]);

        $adminTaxReport = new class
        {
            use AdminTaxReportManagement;
        };

        $rates = $adminTaxReport::getTaxRates($request);

        $this->assertSame([$first, $second], $rates['tax_on_all_source']->pluck('id')->all());
        $this->assertSame([0, 1], $rates['tax_on_all_source']->keys()->all());
        $this->assertSame([$first], $rates['tax_on_delivery_charge_commission']->pluck('id')->all());
        $this->assertSame([$second], $rates['tax_on_order_commission']->pluck('id')->all());
        $this->assertSame('XC T40 Rate B', $rates['tax_on_order_commission']->first()->name);

        $request->merge(['calculate_tax_on' => 'all_source']);
        $allSource = $adminTaxReport::getTaxRates($request);

        $this->assertSame([$first, $second], $allSource['tax_on_delivery_charge_commission']->pluck('id')->all());
        $this->assertSame([$first, $second], $allSource['tax_on_order_commission']->pluck('id')->all());
    }

    private function assertMatchesSnapshot(string $name, TestResponse $response, string $rootCategory): void
    {
        $decoded = json_decode($response->getContent());

        $actual = SnapshotRecorder::encode([
            'status' => $response->getStatusCode(),
            'body' => $this->normalize(value: $decoded, parent: $rootCategory),
        ]);

        if (SnapshotRecorder::updatesAllowed()) {
            $this->snapshots->write($name, $actual);
        }

        $this->assertTrue($this->snapshots->exists($name), 'Snapshot '.$this->snapshots->relativePath($name).' is missing; record it with SNAPSHOT_UPDATE=1');

        $this->assertSame($this->snapshots->read($name), $actual, 'Response drifted from '.$this->snapshots->relativePath($name));
    }

    private function normalize(mixed $value, ?string $parent): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->normalize(value: $item, parent: $this->listItemCategory($parent)), $value);
        }

        if (! $value instanceof stdClass) {
            return $value;
        }

        $normalized = new stdClass;

        foreach (get_object_vars($value) as $key => $item) {
            if ($key === 'auth_token' && $item === null) {
                $normalized->{$key} = self::SELLER_TOKEN;

                continue;
            }

            $category = match (true) {
                $key === 'id' => $parent,
                $key === 'seller_id' => 'seller',
                $key === 'shop_id' => 'shop',
                $key === 'order_id' => 'order',
                $key === 'tax_id' => 'tax',
                default => null,
            };

            $normalized->{$key} = $category !== null && is_scalar($item) && isset($this->tokens[$category][(string) $item])
                ? $this->tokens[$category][(string) $item]
                : $this->normalize(value: $item, parent: $key);
        }

        return $normalized;
    }

    private function listItemCategory(?string $parent): ?string
    {
        return match ($parent) {
            'order_transactions' => 'transaction',
            'order_taxes' => 'order_tax',
            default => $parent,
        };
    }

    private function remember(string $category, int $id): int
    {
        $this->tokens[$category][(string) $id] = '<'.$category.'-'.(count($this->tokens[$category] ?? []) + 1).'>';

        return $id;
    }

    private function createTaxListFixture(): void
    {
        $this->remember('tax', $this->insertTax(name: 'XC T40 Newest Inactive', rate: 9, createdAt: '2037-12-31 00:00:00', active: 0));
        $this->remember('tax', $this->insertTax(name: 'XC T40 Newer Active', rate: 7.5, createdAt: '2037-12-30 00:00:00', active: 1));
        $this->remember('tax', $this->insertTax(name: 'XC T40 Older Active', rate: 2.25, createdAt: '2037-12-29 00:00:00', active: 1));
    }

    private function insertTax(string $name, float $rate, string $createdAt, int $active): int
    {
        return DB::table('taxes')->insertGetId([
            'name' => $name,
            'tax_rate' => $rate,
            'business_module' => BusinessModule::RETAIL,
            'is_default' => 1,
            'is_active' => $active,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    private function createVendorReportFixture(): void
    {
        $timestamp = '2001-04-01 08:00:00';

        $sellerId = $this->remember('seller', DB::table('sellers')->insertGetId([
            'f_name' => 'Snapshot',
            'l_name' => 'Vendor',
            'email' => 'xc-t40-snapshot@example.test',
            'phone' => '0100000040',
            'status' => 'approved',
            'auth_token' => hash('sha256', self::SELLER_TOKEN),
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]));

        $shopId = $this->remember('shop', DB::table('shops')->insertGetId([
            'seller_id' => $sellerId,
            'author_type' => 'vendor',
            'name' => 'XC T40 Snapshot Shop',
            'slug' => 'xc-t40-snapshot-shop',
            'address' => 'Snapshot street',
            'contact' => '0100000040',
            'image' => 'def.png',
            'banner' => 'def.png',
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]));

        $basicTaxId = $this->remember('tax', $this->insertTax(name: 'XC T40 Order VAT', rate: 5, createdAt: $timestamp, active: 1));
        $deliveryTaxId = $this->remember('tax', $this->insertTax(name: 'XC T40 Delivery VAT', rate: 2, createdAt: $timestamp, active: 1));

        $rows = [
            ['amount' => 100, 'tax' => 5, 'status' => 'disburse', 'day' => '02', 'delivery_tax' => 1.5],
            ['amount' => 200.5, 'tax' => 10.25, 'status' => 'disburse', 'day' => '03', 'delivery_tax' => null],
            ['amount' => 300, 'tax' => 15, 'status' => 'disburse', 'day' => '04', 'delivery_tax' => 2],
            ['amount' => 400, 'tax' => 20, 'status' => 'hold', 'day' => '05', 'delivery_tax' => null],
        ];

        foreach ($rows as $row) {
            $at = '2001-04-'.$row['day'].' 10:00:00';

            $orderId = $this->remember('order', DB::table('orders')->insertGetId([
                'seller_id' => $sellerId,
                'seller_is' => 'seller',
                'order_status' => 'delivered',
                'order_type' => 'default_type',
                'order_amount' => $row['amount'],
                'total_tax_amount' => $row['tax'],
                'created_at' => $at,
                'updated_at' => $at,
            ]));

            $this->remember('transaction', DB::table('order_transactions')->insertGetId([
                'seller_id' => $sellerId,
                'shop_id' => $shopId,
                'order_id' => $orderId,
                'order_amount' => $row['amount'],
                'tax' => $row['tax'],
                'seller_is' => 'seller',
                'received_by' => 'admin',
                'status' => $row['status'],
                'created_at' => $at,
                'updated_at' => $at,
            ]));

            $this->insertOrderTax(orderId: $orderId, sellerId: $sellerId, taxId: $basicTaxId, name: 'XC T40 Order VAT', on: 'basic', rate: 5, amount: $row['tax'], at: $at);

            if ($row['delivery_tax'] !== null) {
                $this->insertOrderTax(orderId: $orderId, sellerId: $sellerId, taxId: $deliveryTaxId, name: 'XC T40 Delivery VAT', on: 'tax_on_delivery_charge', rate: 2, amount: $row['delivery_tax'], at: $at);
            }
        }
    }

    private function insertOrderTax(int $orderId, int $sellerId, int $taxId, string $name, string $on, float $rate, float $amount, string $at): void
    {
        $this->remember('order_tax', DB::table('order_taxes')->insertGetId([
            'tax_name' => $name,
            'tax_type' => 'order_wise',
            'tax_on' => $on,
            'tax_rate' => $rate,
            'tax_amount' => $amount,
            'order_id' => $orderId,
            'order_type' => 'App\\Models\\Order',
            'tax_id' => $taxId,
            'seller_id' => $sellerId,
            'seller_type' => 'seller',
            'system_tax_setup_id' => 1,
            'tax_for' => 'tax_for_orders',
            'created_at' => $at,
            'updated_at' => $at,
        ]));
    }

    private function vendorReport(array $parameters): TestResponse
    {
        return $this->getJson(
            self::VENDOR_REPORT_URI.'?'.http_build_query(array_merge(self::REPORT_WINDOW, $parameters)),
            ['Authorization' => 'Bearer '.self::SELLER_TOKEN]
        );
    }

    private function taxableRows(): array
    {
        return DB::table('taxables')
            ->where('taxable_type', Product::class)
            ->where('taxable_id', self::TAXABLE_ID)
            ->where('system_tax_setup_id', $this->systemTaxSetupId)
            ->orderBy('id')
            ->get(['tax_id', 'tax_for'])
            ->map(fn (object $row): array => [(int) $row->tax_id, $row->tax_for])
            ->all();
    }
}
