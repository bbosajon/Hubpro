<?php

namespace Tests\Feature\Auction;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Services\New\TaxReportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Services\New\EntryFee\EntryFeeService;
use Modules\Auction\app\Services\New\VatReportService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\TestCase;

class TaxDetailsTransactionColumnTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;

    private const PAID_AT = '2035-04-10 12:00:00';

    #[Test]
    public function an_entry_fee_without_a_gateway_reference_shows_its_payment_method(): void
    {
        $this->signInAdmin();
        $this->seedVerifiedEntryFee(paymentMethod: 'wallet', transactionRef: null, userOffset: 1);
        $this->seedVerifiedEntryFee(paymentMethod: 'ssl_commerz', transactionRef: 'gwRef123abc', userOffset: 2);

        $response = $this->get(route('admin.report.auction.get-tax-details', [
            'date_range_type' => TaxReportService::DATE_RANGE_CUSTOM,
            'dates' => '04/01/2035 - 04/30/2035',
            'calculate_tax_on' => TaxReportService::CALCULATE_ON_ALL_SOURCE,
            'tax_on_entry_fee' => [$this->auctionTaxId()],
            'source' => VatReportService::SOURCE_ENTRY_FEE,
        ]))->assertOk();

        $rows = collect($response->viewData('transactions')->items());

        $transactionIdsByMethod = $rows->pluck('transaction_id', 'payment_method')->all();

        $this->assertNull($transactionIdsByMethod['wallet']);
        $this->assertSame('gwRef123abc', $transactionIdsByMethod['ssl_commerz']);
        $response->assertSee('Wallet');
        $response->assertSee('GWREF123ABC');
    }

    private function seedVerifiedEntryFee(string $paymentMethod, ?string $transactionRef, int $userOffset): void
    {
        $auctionId = (int) $this->requireFixture(DB::table('auction_products')->orderBy('id')->value('id'), 'auction product');
        $userId = (int) DB::table('users')->max('id') + 1000 + $userOffset;

        $transactionId = DB::table('auction_transactions')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'type' => EntryFeeService::TRANSACTION_TYPE_ENTRY_FEE,
            'amount' => 50,
            'payment_method' => $paymentMethod,
            'payment_status' => PaymentStatus::PAID,
            'transaction_ref' => $transactionRef,
            'created_at' => self::PAID_AT,
            'updated_at' => self::PAID_AT,
        ]);

        DB::table('auction_participants')->insert([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'transaction_id' => $transactionId,
            'entry_fee_paid_status' => PaymentStatus::PAID,
            'entry_fee_paid_amount' => 50,
            'entry_fee_payment_method' => $paymentMethod,
            'entry_fee_payment_status' => PaymentStatus::VERIFIED,
            'joined_at' => self::PAID_AT,
            'created_at' => self::PAID_AT,
            'updated_at' => self::PAID_AT,
        ]);
    }

    private function auctionTaxId(): int
    {
        $taxId = DB::table('taxes')->where('business_module', BusinessModule::AUCTION)->where('tax_rate', '>', 0)->orderBy('id')->value('id');

        return (int) ($taxId ?? DB::table('taxes')->insertGetId(['name' => 'VAT', 'tax_rate' => 5, 'business_module' => BusinessModule::AUCTION, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]));
    }

    private function signInAdmin(): void
    {
        $this->skipWhenApiDatabaseUnavailable();
        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        $this->withSession(['local' => 'en']);
    }
}
