<?php

namespace Tests\Feature\Auction;

use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\VatReportService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class VatReportPaginationTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    private const SETTLED_COUNT = 13;

    private const ORDER_AMOUNT = 100.0;

    private const SNAPSHOT_TAX = 10.0;

    #[Test]
    public function the_api_pages_the_rows_and_totals_the_whole_range(): void
    {
        $seller = $this->seedV6Seller();
        $this->seedSettledAuctions(sellerId: $seller['id']);

        $firstPage = $this->apiGet('auction/seller/vat-report?limit=5&offset=1', $this->bearer($seller['token']));
        $lastPage = $this->apiGet('auction/seller/vat-report?limit=5&offset=3', $this->bearer($seller['token']));

        $firstPage->assertOk();
        $this->assertCount(5, $firstPage->json('content.data'));
        $this->assertCount(3, $lastPage->json('content.data'));
        $this->assertSame(self::SETTLED_COUNT, $firstPage->json('content.pagination.total'));
        $this->assertSame(3, $firstPage->json('content.pagination.last_page'));

        $summary = $firstPage->json('content.summary');
        $this->assertSame(self::SETTLED_COUNT, $summary['total_auctions']);
        $this->assertEqualsWithDelta(self::SETTLED_COUNT * self::ORDER_AMOUNT, $summary['total_auction_amount'], 0.001);
        $this->assertEqualsWithDelta(self::SETTLED_COUNT * self::SNAPSHOT_TAX, $summary['total_tax'], 0.001);
        $this->assertEquals($summary, $lastPage->json('content.summary'));
    }

    #[Test]
    public function the_api_lists_every_row_once_across_pages(): void
    {
        $seller = $this->seedV6Seller();
        $this->seedSettledAuctions(sellerId: $seller['id']);

        $ids = collect([1, 2, 3])->flatMap(
            fn (int $page): array => collect($this->apiGet("auction/seller/vat-report?limit=5&offset={$page}", $this->bearer($seller['token']))->json('content.data'))->pluck('id')->all()
        );

        $this->assertCount(self::SETTLED_COUNT, $ids->unique());
    }

    #[Test]
    public function type_wise_taxes_group_the_tax_rows_and_the_snapshot_fallback(): void
    {
        $seller = $this->seedV6Seller();
        $this->seedSettledAuctions(sellerId: $seller['id']);

        $typeWise = collect($this->apiGet('auction/seller/vat-report', $this->bearer($seller['token']))->json('content.summary.type_wise_taxes'))->keyBy('name');

        $auctionTax = collect($typeWise['Auction Tax']['data'])->keyBy('name');
        $this->assertEqualsWithDelta(6 * 4.0, $auctionTax['Service Tax']['total_amount'], 0.001);
        $this->assertEqualsWithDelta(5.0, $auctionTax['Service Tax']['tax_rate'], 0.001);
        $this->assertEqualsWithDelta(7 * self::SNAPSHOT_TAX, $auctionTax['VAT']['total_amount'], 0.001);
        $this->assertEqualsWithDelta(6 * 1.5, $typeWise['Delivery Charge']['data'][0]['total_amount'], 0.001);
    }

    #[Test]
    public function the_service_pages_in_sql_and_matches_the_totals(): void
    {
        $seller = $this->seedV6Seller();
        $this->seedSettledAuctions(sellerId: $seller['id']);
        $service = app(VatReportService::class);

        $page = $service->getTransactionPage(ownerType: OwnerType::SELLER, ownerId: $seller['id'], page: 2, perPage: 10);
        $totals = $service->getListTotals(ownerType: OwnerType::SELLER, ownerId: $seller['id']);

        $this->assertSame(self::SETTLED_COUNT, $page['total']);
        $this->assertCount(3, $page['items']);
        $this->assertSame(self::SETTLED_COUNT, $totals['orders']);
        $this->assertEqualsWithDelta(self::SETTLED_COUNT * self::SNAPSHOT_TAX, $totals['tax'], 0.001);
    }

    #[Test]
    public function other_sellers_rows_stay_out_of_the_report(): void
    {
        $seller = $this->seedV6Seller();
        $this->seedSettledAuctions(sellerId: $seller['id']);
        $other = $this->seedV6Seller();
        $this->seedSettledAuctions(sellerId: $other['id'], count: 2);

        $response = $this->apiGet('auction/seller/vat-report?limit=50', $this->bearer($seller['token']));

        $this->assertSame(self::SETTLED_COUNT, $response->json('content.pagination.total'));
    }

    #[Test]
    public function the_totals_count_only_claims_that_carried_tax(): void
    {
        $seller = $this->seedV6Seller();
        $this->seedSettledAuctions(sellerId: $seller['id']);
        DB::table('auction_products')->where('owner_id', $seller['id'])->orderByDesc('id')->limit(2)->update(['total_tax_amount' => 0]);

        $totals = app(VatReportService::class)->getCachedReportTotals(ownerType: OwnerType::SELLER, ownerId: $seller['id']);

        $this->assertSame(self::SETTLED_COUNT, $totals['orders']);
        $this->assertSame(self::SETTLED_COUNT - 2, $totals['taxed_orders']);
    }

    private function seedSettledAuctions(int $sellerId, int $count = self::SETTLED_COUNT): void
    {
        $winnerId = 1;

        for ($index = 1; $index <= $count; $index++) {
            $hasTaxRows = $index <= 6;
            $auction = $this->seedAuction([
                'owner_type' => OwnerType::SELLER,
                'owner_id' => $sellerId,
                'winner_user_id' => $winnerId,
                'total_tax_amount' => self::SNAPSHOT_TAX,
                'delivery_status' => 'delivered',
            ]);

            DB::table('auction_transactions')->insert([
                'transaction_id' => (string) str()->uuid(),
                'auction_product_id' => $auction->id,
                'user_id' => $winnerId,
                'type' => TransactionType::AUCTION_PAYMENT,
                'amount' => self::ORDER_AMOUNT,
                'payment_status' => PaymentStatus::PAID,
                'transaction_ref' => 'vat-ref-'.$auction->id,
                'created_at' => now()->subMinutes($index),
                'updated_at' => now()->subMinutes($index),
            ]);

            if ($hasTaxRows) {
                $this->seedTaxRows(transactionId: (int) DB::table('auction_transactions')->where('auction_product_id', $auction->id)->value('id'));
            }
        }
    }

    private function seedTaxRows(int $transactionId): void
    {
        $base = [
            'tax_type' => 'order_wise',
            'before_tax_amount' => 0,
            'after_tax_amount' => 0,
            'tax_id' => 0,
            'system_tax_setup_id' => 0,
            'taxable_id' => $transactionId,
            'taxable_type' => AuctionTransaction::class,
            'tax_for' => 'tax_for_auctions',
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('order_taxes')->insert([
            [...$base, 'tax_name' => 'service tax', 'tax_on' => VatReportService::TAX_ON_AUCTION_BASIC, 'tax_rate' => 5, 'tax_amount' => 4],
            [...$base, 'tax_name' => 'sales tax', 'tax_on' => 'delivery_charge', 'tax_rate' => 3, 'tax_amount' => 1.5],
        ]);
    }
}
