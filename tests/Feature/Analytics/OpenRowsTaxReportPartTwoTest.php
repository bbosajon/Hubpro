<?php

namespace Tests\Feature\Analytics;

use App\Enums\BusinessModule;
use App\Events\AnalyticsAuctionEntryFeeRequestedEvent;
use App\Models\Admin;
use App\Services\BusinessModule\BusinessModuleManager;
use App\Services\New\TaxReportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Services\New\EntryFee\EntryFeeService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\TestCase;

class OpenRowsTaxReportPartTwoTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;

    private const QUERY = [
        'type' => 'admin',
        'generate' => 1,
        'date_range_type' => TaxReportService::DATE_RANGE_CUSTOM,
        'from' => '2026-01-01',
        'to' => '2026-01-31',
        'calculate_tax_on' => TaxReportService::CALCULATE_ON_ALL_SOURCE,
    ];

    #[Test]
    public function view_on_an_admin_tax_row_opens_the_tax_details_page_in_a_new_tab(): void
    {
        $this->signInAdmin();
        $taxId = $this->moduleTaxId(businessModule: BusinessModule::RETAIL);

        $response = $this->get(route('admin.analytics.tax-report', self::QUERY + ['tax_rate' => [$taxId]]))->assertOk();
        $rows = array_values(array_filter($response->viewData('result')['rows'], fn (array $row): bool => str_contains((string) $row['details_url'], 'report/retail/get-tax-details')));

        $this->assertCount(2, $rows);
        foreach ([TaxReportService::SOURCE_ADMIN_COMMISSION, TaxReportService::SOURCE_DELIVERY_CHARGE] as $index => $source) {
            parse_str((string) parse_url($rows[$index]['details_url'], PHP_URL_QUERY), $query);
            $this->assertSame($source, $query['source']);
            $this->assertSame([(string) $taxId], $query['tax_rate']);
            $this->assertSame(TaxReportService::CALCULATE_ON_ALL_SOURCE, $query['calculate_tax_on']);
            $this->assertSame('01/01/2026 - 01/31/2026', $query['dates']);
            $this->assertArrayHasKey('totalTaxAmount', $query);
            $this->get($rows[$index]['details_url'])->assertOk();
        }
        $response->assertSee('target="_blank"', false);
        $response->assertSee('Rates');
    }

    #[Test]
    public function the_entry_fee_picker_lists_auction_tax_rates(): void
    {
        $this->signInAdmin();
        $auctionTaxId = $this->moduleTaxId(businessModule: BusinessModule::AUCTION);
        $retailTaxId = $this->moduleTaxId(businessModule: BusinessModule::RETAIL);

        $response = $this->get(route('admin.analytics.tax-report', self::QUERY))->assertOk();
        $entryFeeOptions = array_keys($response->viewData('entryFeeTaxOptions'));

        $this->assertSame(DB::table('taxes')->where('business_module', BusinessModule::AUCTION)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all(), $entryFeeOptions);
        $this->assertContains($auctionTaxId, $entryFeeOptions);
        $this->assertNotContains($retailTaxId, $entryFeeOptions);
        $this->assertNotContains($auctionTaxId, array_keys($response->viewData('taxOptions')));
        $response->assertSee('name="tax_on_entry_fee[]"', false);
    }

    #[Test]
    public function the_auction_entry_fee_row_is_taxed_with_the_picked_auction_rates(): void
    {
        $this->signInAdmin();
        $auctionTaxId = $this->moduleTaxId(businessModule: BusinessModule::AUCTION);
        $rate = (float) DB::table('taxes')->where('id', $auctionTaxId)->value('tax_rate');
        Event::listen(AnalyticsAuctionEntryFeeRequestedEvent::class, fn (AnalyticsAuctionEntryFeeRequestedEvent $event) => $event->respond(amount: 200.0, detailsUrl: 'https://example.test/details', exportUrl: 'https://example.test/export'));
        $retailOnly = self::QUERY + ['tax_rate' => [$this->moduleTaxId(businessModule: BusinessModule::RETAIL)]];

        $withoutEntryFeeRate = $this->get(route('admin.analytics.tax-report', $retailOnly))->assertOk()->viewData('result');
        $result = $this->get(route('admin.analytics.tax-report', $retailOnly + ['tax_on_entry_fee' => [$auctionTaxId]]))->assertOk()->viewData('result');
        $entryFeeRow = collect($result['rows'])->firstWhere('details_url', 'https://example.test/details');

        $this->assertSame([], collect($withoutEntryFeeRate['rows'])->firstWhere('details_url', 'https://example.test/details')['breakdown']);
        $this->assertNotNull($entryFeeRow);
        $this->assertSame('Auction entry fee', $entryFeeRow['cells'][0]);
        $this->assertSame('https://example.test/export', $entryFeeRow['export_url']);
        $this->assertSame(round(200.0 * $rate / 100, 2), $this->moneyValue(cell: $entryFeeRow['cells'][2]));
        $this->assertContains('Auction entry fee', array_column($result['breakdowns'][0]['lines'], 'label'));
    }

    #[Test]
    public function different_tax_per_source_uses_the_entry_fee_rates(): void
    {
        $this->signInAdmin();
        $retailTaxId = $this->moduleTaxId(businessModule: BusinessModule::RETAIL);
        $auctionTaxId = $this->moduleTaxId(businessModule: BusinessModule::AUCTION);
        Event::listen(AnalyticsAuctionEntryFeeRequestedEvent::class, fn (AnalyticsAuctionEntryFeeRequestedEvent $event) => $event->respond(amount: 100.0, detailsUrl: 'https://example.test/details', exportUrl: 'https://example.test/export'));
        $query = ['calculate_tax_on' => TaxReportService::CALCULATE_ON_INDIVIDUAL_SOURCE] + self::QUERY;

        $withoutRate = $this->get(route('admin.analytics.tax-report', $query + ['tax_on_order_commission' => [$retailTaxId]]))->assertOk()->viewData('result');
        $withRate = $this->get(route('admin.analytics.tax-report', $query + ['tax_on_order_commission' => [$retailTaxId], 'tax_on_entry_fee' => [$auctionTaxId]]))->assertOk()->viewData('result');

        $this->assertSame([], collect($withoutRate['rows'])->firstWhere('details_url', 'https://example.test/details')['breakdown']);
        $this->assertCount(1, collect($withRate['rows'])->firstWhere('details_url', 'https://example.test/details')['breakdown']);
    }

    #[Test]
    public function a_retail_rate_is_rejected_for_the_entry_fee(): void
    {
        $this->signInAdmin();
        $retailTaxId = $this->moduleTaxId(businessModule: BusinessModule::RETAIL);

        $this->get(route('admin.analytics.tax-report', self::QUERY + ['tax_on_entry_fee' => [$retailTaxId]]))
            ->assertRedirect()
            ->assertSessionHasErrors('tax_on_entry_fee.0');
        $this->get(route('admin.report.auction.get-tax-details', ['date_range_type' => TaxReportService::DATE_RANGE_CUSTOM, 'dates' => '01/01/2026 - 01/31/2026', 'calculate_tax_on' => TaxReportService::CALCULATE_ON_ALL_SOURCE, 'source' => 'entry_fee', 'tax_on_entry_fee' => [$retailTaxId]]))
            ->assertRedirect()
            ->assertSessionHasErrors('tax_on_entry_fee.0');
    }

    #[Test]
    public function the_entry_fee_view_page_shows_the_same_tax_as_the_summary(): void
    {
        $this->signInAdmin();
        $auctionTaxId = $this->moduleTaxId(businessModule: BusinessModule::AUCTION);
        $rate = (float) DB::table('taxes')->where('id', $auctionTaxId)->value('tax_rate');
        $this->seedVerifiedEntryFee(amount: 250.0, paidAt: '2035-03-10 12:00:00');
        $period = ['date_range_type' => TaxReportService::DATE_RANGE_CUSTOM, 'from' => '2035-03-01', 'to' => '2035-03-31', 'tax_on_entry_fee' => [$auctionTaxId]];

        foreach ([TaxReportService::CALCULATE_ON_ALL_SOURCE, TaxReportService::CALCULATE_ON_INDIVIDUAL_SOURCE] as $calculateTaxOn) {
            $result = $this->get(route('admin.analytics.tax-report', ['calculate_tax_on' => $calculateTaxOn] + $period + self::QUERY))->assertOk()->viewData('result');
            $entryFeeRow = collect($result['rows'])->first(fn (array $row): bool => str_contains((string) $row['details_url'], 'report/auction/get-tax-details'));
            parse_str((string) parse_url($entryFeeRow['details_url'], PHP_URL_QUERY), $query);
            $summaryTax = $this->moneyValue(cell: $entryFeeRow['cells'][2]);

            $this->assertSame([(string) $auctionTaxId], $query['tax_on_entry_fee']);
            $this->assertSame(round(250.0 * $rate / 100, 2), $summaryTax);

            $details = $this->get($entryFeeRow['details_url'])->assertOk();

            $this->assertSame($summaryTax, round((float) $details->viewData('totalTaxAmount'), 2));
            $this->assertSame([$auctionTaxId], $details->viewData('taxRates')->pluck('id')->map(fn ($id): int => (int) $id)->values()->all());
        }
    }

    #[Test]
    public function the_listener_answers_verified_entry_fees_with_auction_links(): void
    {
        $from = Carbon::parse('2026-01-01')->startOfDay();
        $to = Carbon::parse('2026-01-31')->endOfDay();
        $event = new AnalyticsAuctionEntryFeeRequestedEvent(from: $from, to: $to, reportQuery: ['date_range_type' => TaxReportService::DATE_RANGE_CUSTOM, 'dates' => '01/01/2026 - 01/31/2026', 'calculate_tax_on' => TaxReportService::CALCULATE_ON_ALL_SOURCE]);

        event($event);

        $this->assertSame(app(EntryFeeService::class)->getVerifiedEntryFeeTotal(from: $from, to: $to), $event->entryFee['amount']);
        $this->assertStringContainsString('report/auction/get-tax-details', $event->entryFee['details_url']);
        $this->assertStringContainsString('source=entry_fee', $event->entryFee['details_url']);
        $this->assertStringContainsString('report/auction/tax-details-report-export', $event->entryFee['export_url']);
    }

    #[Test]
    public function the_entry_fee_row_is_left_out_without_auction(): void
    {
        config(['business_modules.modules' => ['retail' => config('business_modules.modules.retail')]]);
        $this->app->forgetInstance(BusinessModuleManager::class);
        $this->signInAdmin();

        $response = $this->get(route('admin.analytics.tax-report', self::QUERY + ['tax_rate' => [$this->moduleTaxId(businessModule: BusinessModule::RETAIL)]]))->assertOk();

        $this->assertNotContains('Auction entry fee', array_map(fn (array $row): string => $row['cells'][0], $response->viewData('result')['rows']));
        $response->assertDontSee('name="tax_on_entry_fee[]"', false);
    }

    private function moduleTaxId(string $businessModule): int
    {
        $taxId = DB::table('taxes')->where('business_module', $businessModule)->where('tax_rate', '>', 0)->orderBy('id')->value('id');

        if ($taxId === null) {
            $taxId = DB::table('taxes')->insertGetId(['name' => 'VAT', 'tax_rate' => 5, 'business_module' => $businessModule, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }

        return (int) $taxId;
    }

    private function seedVerifiedEntryFee(float $amount, string $paidAt): void
    {
        $auctionId = (int) $this->requireFixture(DB::table('auction_products')->orderBy('id')->value('id'), 'auction product');

        DB::table('auction_participants')->insert([
            'auction_product_id' => $auctionId,
            'user_id' => (int) DB::table('users')->max('id') + 1000,
            'entry_fee_paid_status' => 'paid',
            'entry_fee_paid_amount' => $amount,
            'entry_fee_payment_status' => PaymentStatus::VERIFIED,
            'joined_at' => $paidAt,
            'created_at' => $paidAt,
            'updated_at' => $paidAt,
        ]);
    }

    private function moneyValue(string $cell): float
    {
        return round((float) preg_replace('/[^\d.]/', '', $cell), 2);
    }

    private function signInAdmin(): void
    {
        $this->skipWhenApiDatabaseUnavailable();
        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        $this->withSession(['local' => 'en']);
    }
}
