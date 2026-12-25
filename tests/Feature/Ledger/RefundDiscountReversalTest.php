<?php

namespace Tests\Feature\Ledger;

use Alimrun\Ledger\Support\Amount;
use App\Enums\LedgerAccount;
use App\Observers\Ledger\RefundRequestLedgerObserver;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\RefundRequestService;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RefundDiscountReversalTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ORDER_ID = 990181;

    private const COUPON = 40;

    private array $lineIds = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! Schema::hasTable('ledger_journals') || ! Schema::hasColumn('refund_requests', 'admin_commission_share')) {
            $this->markTestSkipped('The test database has no ledger tables yet.');
        }

        config(['ledger.live_posting' => false, 'ledger.enabled' => true]);
        $this->createInhouseCouponOrder();
    }

    public function test_refunding_every_line_leaves_no_sales_and_no_coupon_cost(): void
    {
        $this->postDelivered();
        $this->approveRefund(lineIndex: 0, amount: 90);
        $this->approveRefund(lineIndex: 1, amount: 270);

        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(account: LedgerAccount::INHOUSE_SALES)));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(account: LedgerAccount::PLATFORM_COUPON_DISCOUNTS)));
        $this->assertSame(0, Amount::of('360')->compareTo($this->accountNet(account: LedgerAccount::REFUNDS_PAYABLE)));
    }

    public function test_refunding_one_line_reverses_only_that_lines_coupon_share(): void
    {
        $this->postDelivered();
        $this->approveRefund(lineIndex: 0, amount: 90);

        $this->assertSame(0, Amount::of('300')->compareTo($this->accountNet(account: LedgerAccount::INHOUSE_SALES)));
        $this->assertSame(0, Amount::of('-30')->compareTo($this->accountNet(account: LedgerAccount::PLATFORM_COUPON_DISCOUNTS)));
    }

    public function test_a_reduced_refund_amount_reverses_the_same_part_of_the_coupon_share(): void
    {
        $this->postDelivered();
        $this->approveRefund(lineIndex: 0, amount: 45);

        $this->assertSame(0, Amount::of('350')->compareTo($this->accountNet(account: LedgerAccount::INHOUSE_SALES)));
        $this->assertSame(0, Amount::of('-35')->compareTo($this->accountNet(account: LedgerAccount::PLATFORM_COUPON_DISCOUNTS)));
    }

    public function test_a_full_order_return_still_mirrors_the_delivered_journal(): void
    {
        $this->postDelivered();

        $result = app(LedgerPostingService::class)->postOrderReturned(order: ['id' => self::ORDER_ID, 'customer_party' => $this->customerParty(), 'business_module' => 'retail', 'payment_method' => 'cash_on_delivery', 'status_changed_at' => now()->toDateTimeString()]);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $result);
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(account: LedgerAccount::INHOUSE_SALES)));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(account: LedgerAccount::PLATFORM_COUPON_DISCOUNTS)));
        $this->assertSame(0, Amount::of('360')->compareTo($this->accountNet(account: LedgerAccount::REFUNDS_PAYABLE)));
    }

    public function test_the_correction_command_fixes_an_old_refund_once_and_only_with_apply(): void
    {
        $refundId = $this->approveRefund(lineIndex: 0, amount: 90);
        $this->postDelivered();
        $correctionKey = app(LedgerPostingService::class)->refundDiscountCorrectionKey(refundId: $refundId);

        $this->assertSame(0, Amount::of('310')->compareTo($this->accountNet(account: LedgerAccount::INHOUSE_SALES)));

        $this->artisan('ledger:correct-refund-discounts')->assertSuccessful();
        $this->assertSame(0, $this->journalCount(key: $correctionKey));

        $this->artisan('ledger:correct-refund-discounts', ['--apply' => true]);
        $this->artisan('ledger:correct-refund-discounts', ['--apply' => true]);

        $this->assertSame(1, $this->journalCount(key: $correctionKey));
        $this->assertSame(0, Amount::of('300')->compareTo($this->accountNet(account: LedgerAccount::INHOUSE_SALES)));
        $this->assertSame(0, Amount::of('-30')->compareTo($this->accountNet(account: LedgerAccount::PLATFORM_COUPON_DISCOUNTS)));
    }

    public function test_withdrawing_the_approval_also_reverses_its_discount_correction(): void
    {
        $refundId = $this->approveRefund(lineIndex: 0, amount: 90);
        $this->postDelivered();
        $service = app(LedgerPostingService::class);
        $refund = app(RefundRequestService::class)->findForLedger(id: $refundId);
        app(RefundRequestLedgerObserver::class)->recordRefundDiscountCorrection(refund: $refund, origin: LedgerPostingService::ORIGIN_BACKFILL);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $service->reverseRefundAccrual(refundId: $refundId));
        $this->assertSame(0, Amount::of('400')->compareTo($this->accountNet(account: LedgerAccount::INHOUSE_SALES)));
        $this->assertSame(0, Amount::of('-40')->compareTo($this->accountNet(account: LedgerAccount::PLATFORM_COUPON_DISCOUNTS)));
    }

    private function createInhouseCouponOrder(): void
    {
        DB::table('orders')->insert([
            'id' => self::ORDER_ID, 'customer_id' => 1, 'is_guest' => 0, 'seller_id' => 1, 'seller_is' => 'admin', 'order_amount' => 360,
            'discount_amount' => self::COUPON, 'discount_type' => 'coupon_discount', 'coupon_code' => 'QA40', 'coupon_discount_bearer' => 'inhouse',
            'refer_and_earn_discount' => 0, 'business_module' => 'retail', 'order_status' => 'delivered', 'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery', 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([[1, 100], [2, 300]] as [$productId, $price]) {
            $this->lineIds[] = (int) DB::table('order_details')->insertGetId(['order_id' => self::ORDER_ID, 'product_id' => $productId, 'seller_id' => 1, 'qty' => 1, 'price' => $price, 'tax' => 0, 'discount' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function postDelivered(): void
    {
        $result = app(LedgerPostingService::class)->postOrderDelivered(order: [
            'id' => self::ORDER_ID, 'seller_is' => 'admin', 'seller_id' => 1, 'business_module' => 'retail', 'payment_method' => 'cash_on_delivery',
            'order_amount' => '360', 'delivered_at' => now()->toDateTimeString(),
            'goods_lines' => [['amount' => '100', 'reference' => ['order_detail', $this->lineIds[0]]], ['amount' => '300', 'reference' => ['order_detail', $this->lineIds[1]]]],
            'coupon_amount' => (string) self::COUPON, 'coupon_bearer' => 'inhouse', 'coupon_is_free_delivery' => false, 'referral_bearer' => 'admin',
            'commission' => '0', 'tax' => '0', 'owner_discount' => '0', 'shipping_cost' => '0', 'is_shipping_free' => false, 'extra_discount' => '0',
            'free_delivery_bearer' => 'admin', 'shipping_responsibility' => 'inhouse_shipping', 'referral_discount' => '0',
            'collector_account' => LedgerAccount::BANK, 'collector_party' => null,
        ]);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $result);
    }

    private function approveRefund(int $lineIndex, float $amount): int
    {
        $refundId = (int) DB::table('refund_requests')->insertGetId([
            'order_details_id' => $this->lineIds[$lineIndex], 'customer_id' => 1, 'status' => RefundRequestService::STATUS_APPROVED, 'amount' => $amount,
            'product_id' => $lineIndex + 1, 'order_id' => self::ORDER_ID, 'refund_reason' => 'Damaged', 'payment_method' => 'cash',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $refund = app(RefundRequestService::class)->findForLedger(id: $refundId);
        $entries = app(RefundRequestLedgerObserver::class)->recordRefundApproval(refund: $refund, origin: LedgerPostingService::ORIGIN_LIVE);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $entries[0]['result'] ?? null, json_encode($entries));

        return $refundId;
    }

    private function accountNet(string $account): BigDecimal
    {
        $row = DB::table('ledger_entries')
            ->join('ledger_journals', 'ledger_journals.id', '=', 'ledger_entries.journal_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->where('ledger_accounts.code', $account)
            ->where(fn ($journals) => $journals
                ->where(fn ($order) => $order->where('ledger_journals.source_type', 'order')->where('ledger_journals.source_id', (string) self::ORDER_ID))
                ->orWhere(fn ($refund) => $refund->where('ledger_journals.source_type', 'refund')->whereIn('ledger_journals.source_id', DB::table('refund_requests')->where('order_id', self::ORDER_ID)->pluck('id')->map(fn ($id): string => (string) $id)->all())))
            ->selectRaw('COALESCE(SUM(ledger_entries.credit), 0) AS credit, COALESCE(SUM(ledger_entries.debit), 0) AS debit')
            ->first();

        return Amount::of($row->credit)->minus(Amount::of($row->debit));
    }

    private function journalCount(string $key): int
    {
        return DB::table('ledger_journals')->where('idempotency_key', $key)->count();
    }

    private function customerParty(): array
    {
        return [LedgerAccount::PARTY_CUSTOMER, '1'];
    }
}
