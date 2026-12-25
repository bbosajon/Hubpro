<?php

namespace Tests\Feature\Analytics;

use App\Contracts\AuctionCommissionDueSettler;
use App\Http\Controllers\Admin\Analytics\DisbursementOverviewController;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Models\Admin;
use App\Services\New\Analytics\DeliverymanWalletAnalyticsService;
use App\Services\New\Analytics\VendorWalletAnalyticsService;
use App\Services\New\DeliveryManTransactionService;
use App\Services\New\DeliverymanWalletService;
use App\Services\New\VendorCommissionDuePaymentService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class DisbursementReceivableTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PERIOD_QUERY = ['period' => 'custom_date', 'from' => '2031-05-10', 'to' => '2031-05-10'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        session(['local' => 'en']);
    }

    public function test_vendor_received_counts_only_the_order_part_of_paid_commission_due_payments(): void
    {
        $service = app(VendorCommissionDuePaymentService::class);
        $before = $service->sumPaidOrderCommission();

        $this->commissionDuePayment(orderCommission: 30, auctionCommission: 50, status: VendorCommissionDuePaymentService::STATUS_PAID);
        $this->commissionDuePayment(orderCommission: 99, auctionCommission: 0, status: VendorCommissionDuePaymentService::STATUS_PENDING);
        $this->commissionDuePayment(orderCommission: 77, auctionCommission: 0, status: VendorCommissionDuePaymentService::STATUS_REJECTED);

        $this->assertEqualsWithDelta($before + 30, $service->sumPaidOrderCommission(), 0.001);
    }

    public function test_vendor_remaining_counts_only_what_vendors_still_owe(): void
    {
        $service = app(VendorWalletAnalyticsService::class);
        $before = $service->getTotalCommissionDue();

        $this->vendorWallet(sellerId: 990002, commissionDue: 40);
        $this->vendorWallet(sellerId: 990003, commissionDue: -5);

        $this->assertEqualsWithDelta($before + 40, $service->getTotalCommissionDue(), 0.001);
    }

    public function test_vendor_receivable_is_paid_plus_owed_commission_on_orders_and_auctions(): void
    {
        $this->commissionDuePayment(orderCommission: 30, auctionCommission: 0, status: VendorCommissionDuePaymentService::STATUS_PAID);
        $this->vendorWallet(sellerId: 990002, commissionDue: 40);

        $auction = app(AuctionCommissionDueSettler::class)->getVendorCommissionTotals();
        $expected = app(VendorCommissionDuePaymentService::class)->sumPaidOrderCommission()
            + app(VendorWalletAnalyticsService::class)->getTotalCommissionDue()
            + $auction['paid'] + $auction['due'];

        [$vendor] = $this->panelViewData()['strip'];

        $this->assertEqualsWithDelta($expected, $vendor['receivable']['amount'], 0.001);
    }

    public function test_deliveryman_receivable_is_admin_collections_plus_in_house_cash_in_hand(): void
    {
        $before = $this->receivableFigures();
        $inHouse = $this->deliveryManWithCash(sellerId: 0, cashInHand: 300);
        $vendorOwned = $this->deliveryManWithCash(sellerId: 990002, cashInHand: 200);

        $this->collectCash(deliveryManId: $inHouse, collectorId: 0, collectorType: DeliveryManTransactionService::USER_TYPE_ADMIN, amount: 120);
        $this->collectCash(deliveryManId: $vendorOwned, collectorId: 990002, collectorType: DeliveryManTransactionService::USER_TYPE_SELLER, amount: 50);

        $after = $this->receivableFigures();

        $this->assertEqualsWithDelta($before['received'] + 120, $after['received'], 0.001);
        $this->assertEqualsWithDelta($before['remaining'] + 180, $after['remaining'], 0.001);
        $this->assertEqualsWithDelta($before['received'] + $before['remaining'] + 300, $after['received'] + $after['remaining'], 0.001);
    }

    public function test_each_balance_card_carries_its_receivable_split_into_received_and_remaining(): void
    {
        $data = $this->panelViewData();

        [$vendor, $deliveryman] = $data['strip'];

        $this->assertSame('Total receivable from vendor', $vendor['receivable']['label']);
        $this->assertArrayHasKey('received', $vendor['receivable']);
        $this->assertArrayHasKey('remaining', $vendor['receivable']);
        $this->assertSame('Total receivable from deliveryman', $deliveryman['receivable']['label']);
        $this->assertArrayHasKey('received', $deliveryman['receivable']);
        $this->assertArrayHasKey('remaining', $deliveryman['receivable']);

        $figures = $this->receivableFigures();
        $this->assertEqualsWithDelta($figures['received'] + $figures['remaining'], $deliveryman['receivable']['amount'], 0.001);
    }

    public function test_the_overview_and_each_recipient_tab_render_their_own_receivable_cards(): void
    {
        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin'), 'admin');
        $session = ['local' => 'en'];

        $this->withSession($session)->get(route('admin.analytics.disbursement-overview', self::PERIOD_QUERY))
            ->assertOk()
            ->assertSee('Total receivable from vendor')
            ->assertSee('Total receivable from deliveryman')
            ->assertSee('bo-disb-receivable__split', false);

        $this->withSession($session)->get(route('admin.analytics.vendor-disbursement', self::PERIOD_QUERY))
            ->assertOk()
            ->assertSee('Total receivable from vendor')
            ->assertDontSee('Total receivable from deliveryman')
            ->assertSee('bo-disb-receivable__split', false);

        $this->withSession($session)->get(route('admin.analytics.deliveryman-disbursement', self::PERIOD_QUERY))
            ->assertOk()
            ->assertSee('Total receivable from deliveryman')
            ->assertDontSee('Total receivable from vendor');
    }

    private function receivableFigures(): array
    {
        return [
            'received' => app(DeliveryManTransactionService::class)->sumCredit(filters: ['user_type' => DeliveryManTransactionService::USER_TYPE_ADMIN]),
            'remaining' => app(DeliverymanWalletAnalyticsService::class)->getInHouseCashInHand(),
        ];
    }

    private function collectCash(int $deliveryManId, int $collectorId, string $collectorType, float $amount): void
    {
        $this->assertTrue(app(DeliverymanWalletService::class)->deductCashInHand(deliverymanId: $deliveryManId, amount: $amount));

        app(DeliveryManTransactionService::class)->recordCashCollection(deliveryManId: $deliveryManId, collectorId: $collectorId, collectorType: $collectorType, amount: $amount);
    }

    private function deliveryManWithCash(int $sellerId, float $cashInHand): int
    {
        $deliveryManId = DB::table('delivery_men')->insertGetId([
            'seller_id' => $sellerId,
            'f_name' => 'Receivable',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'receivable-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => 'x',
            'is_active' => 1,
        ]);

        DB::table('deliveryman_wallets')->insert(['delivery_man_id' => $deliveryManId, 'current_balance' => 0, 'cash_in_hand' => $cashInHand, 'pending_withdraw' => 0, 'total_withdraw' => 0]);

        return $deliveryManId;
    }

    private function commissionDuePayment(float $orderCommission, float $auctionCommission, string $status): void
    {
        DB::table('vendor_commission_due_payments')->insert([
            'seller_id' => 990002,
            'amount' => $orderCommission + $auctionCommission,
            'order_commission_amount' => $orderCommission,
            'auction_commission_amount' => $auctionCommission,
            'credited_amount' => 0,
            'payment_method' => 'offline_payment',
            'payment_status' => $status,
            'reference' => 'receivable-test-'.Str::lower(Str::random(12)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function vendorWallet(int $sellerId, float $commissionDue): void
    {
        DB::table('seller_wallets')->insert([
            'seller_id' => $sellerId, 'total_earning' => 0, 'withdrawn' => 0, 'commission_given' => 0, 'commission_due' => $commissionDue,
            'pending_withdraw' => 0, 'delivery_charge_earned' => 0, 'collected_cash' => 0, 'total_tax_collected' => 0,
        ]);
    }

    private function panelViewData(): array
    {
        $this->actingAs($this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin'), 'admin');
        $request = FilterRequest::create('/admin/analytics/disbursement', 'GET', self::PERIOD_QUERY);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();
        app()->instance('request', $request);

        return app(DisbursementOverviewController::class)->index($request)->getData();
    }
}
