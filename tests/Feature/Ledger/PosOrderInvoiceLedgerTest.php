<?php

namespace Tests\Feature\Ledger;

use Alimrun\Ledger\Support\Amount;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Observers\Ledger\OrderLedgerObserver;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderService;
use App\Services\New\ShopService;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PosOrderInvoiceLedgerTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ORDER_ID = 990369;

    private const SELLER_ID = 1;

    private const CORRECTION_KEY = 'order:990369:delivery_corrected';

    private int $lineId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! Schema::hasTable('ledger_journals')) {
            $this->markTestSkipped('The test database has no ledger tables yet.');
        }

        config(['ledger.live_posting' => false, 'ledger.enabled' => true]);
        $this->createLegacyVendorPosOrder();
    }

    public function test_the_correction_rebooks_a_legacy_pos_journal_on_the_invoice_total_with_the_vendor_paying_the_coupon(): void
    {
        $this->postLegacyDeliveredJournal();
        $this->assertSame(0, Amount::of('425')->compareTo($this->vendorNet()));

        $result = $this->recordCorrection();

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $result);
        $this->assertSame(LedgerEvent::ORDER_DELIVERY_CORRECTED, DB::table('ledger_journals')->where('idempotency_key', self::CORRECTION_KEY)->value('event'));
        $this->assertSame(0, Amount::of('360')->compareTo($this->vendorNet()));
        $this->assertSame(0, Amount::of('-360')->compareTo($this->accountNet(account: LedgerAccount::CASH_HELD_BY_VENDORS)));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(account: LedgerAccount::PLATFORM_COUPON_DISCOUNTS)));
    }

    public function test_running_the_correction_again_posts_nothing(): void
    {
        $this->postLegacyDeliveredJournal();
        $this->recordCorrection();

        $this->assertSame([], app(OrderLedgerObserver::class)->getDeliveryCorrectionLines(order: $this->findOrder(), shopIds: $this->shopIds()));
        $this->assertSame(LedgerPostingService::RESULT_NOTHING_TO_POST, $this->recordCorrection());
        $this->assertSame(1, DB::table('ledger_journals')->where('idempotency_key', self::CORRECTION_KEY)->count());
    }

    public function test_returning_a_corrected_order_reverses_the_delivery_and_its_correction(): void
    {
        $this->postLegacyDeliveredJournal();
        $this->recordCorrection();
        DB::table('orders')->where('id', self::ORDER_ID)->update(['order_status' => 'returned']);

        app(OrderLedgerObserver::class)->recordOutboxEvent(event: OrderLedgerObserver::OUTBOX_EVENT_ORDER, sourceId: (string) self::ORDER_ID, payload: []);

        $this->assertSame(0, Amount::zero()->compareTo($this->vendorNet()));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(account: LedgerAccount::PLATFORM_COUPON_DISCOUNTS)));
        $this->assertSame(0, Amount::of('360')->compareTo($this->accountNet(account: LedgerAccount::REFUNDS_PAYABLE)));
    }

    public function test_a_delivery_without_history_is_redated_to_the_order_date_together_with_its_correction(): void
    {
        $this->postLegacyDeliveredJournal(deliveredAt: '2026-08-13 10:00:00');
        $this->recordCorrection();
        DB::table('orders')->where('id', self::ORDER_ID)->update(['created_at' => '2022-10-12 13:17:18']);

        $this->assertSame('2022-10-12 13:17:18', app(OrderLedgerObserver::class)->getDeliveryRedateDate(order: $this->findOrder(), shopIds: $this->shopIds()));
        $this->assertSame(LedgerPostingService::RESULT_POSTED, app(OrderLedgerObserver::class)->recordDeliveryRedate(order: $this->findOrder(), shopIds: $this->shopIds())[0]['result']);

        $this->assertSame('2022-10-12 13:17:18', (string) DB::table('ledger_journals')->where('idempotency_key', 'order:990369:delivered:redated')->value('occurred_at'));
        $this->assertSame('2022-10-12 13:17:18', (string) DB::table('ledger_journals')->where('idempotency_key', self::CORRECTION_KEY.':redated')->value('occurred_at'));
        $this->assertSame(0, Amount::of('360')->compareTo($this->vendorNet()));
        $this->assertNull(app(OrderLedgerObserver::class)->getDeliveryRedateDate(order: $this->findOrder(), shopIds: $this->shopIds()));
    }

    public function test_returning_a_redated_and_corrected_order_reverses_it_once(): void
    {
        $this->postLegacyDeliveredJournal(deliveredAt: '2026-08-13 10:00:00');
        $this->recordCorrection();
        DB::table('orders')->where('id', self::ORDER_ID)->update(['created_at' => '2022-10-12 13:17:18']);
        app(OrderLedgerObserver::class)->recordDeliveryRedate(order: $this->findOrder(), shopIds: $this->shopIds());
        DB::table('orders')->where('id', self::ORDER_ID)->update(['order_status' => 'returned']);

        app(OrderLedgerObserver::class)->recordOutboxEvent(event: OrderLedgerObserver::OUTBOX_EVENT_ORDER, sourceId: (string) self::ORDER_ID, payload: []);

        $this->assertSame(0, Amount::zero()->compareTo($this->vendorNet()));
        $this->assertSame(0, Amount::of('360')->compareTo($this->accountNet(account: LedgerAccount::REFUNDS_PAYABLE)));
    }

    public function test_a_pos_order_books_its_invoice_total_on_delivery_and_needs_no_correction(): void
    {
        app(OrderLedgerObserver::class)->recordOutboxEvent(event: OrderLedgerObserver::OUTBOX_EVENT_ORDER, sourceId: (string) self::ORDER_ID, payload: []);

        $this->assertSame(0, Amount::of('360')->compareTo($this->vendorNet()));
        $this->assertSame([], app(OrderLedgerObserver::class)->getDeliveryCorrectionLines(order: $this->findOrder(), shopIds: $this->shopIds()));
    }

    public function test_a_vendor_pos_order_stores_the_vendor_as_coupon_bearer(): void
    {
        $orderId = app(OrderService::class)->createPosOrder(
            cart: ['coupon_code' => 'ADMIN10', 'coupon_discount' => 10, 'coupon_bearer' => 'inhouse'],
            amount: 90,
            totalTaxAmount: 0,
            paidAmount: 90,
            paymentType: 'cash',
            addedBy: 'seller',
            userId: 0,
            sellerId: self::SELLER_ID,
        );

        $this->assertSame('seller', DB::table('orders')->where('id', $orderId)->value('coupon_discount_bearer'));
    }

    public function test_an_admin_pos_order_keeps_the_coupon_bearer(): void
    {
        $orderId = app(OrderService::class)->createPosOrder(
            cart: ['coupon_code' => 'ADMIN10', 'coupon_discount' => 10, 'coupon_bearer' => 'inhouse'],
            amount: 90,
            totalTaxAmount: 0,
            paidAmount: 90,
            paymentType: 'cash',
            addedBy: 'admin',
            userId: 0,
            sellerId: 1,
        );

        $this->assertSame('inhouse', DB::table('orders')->where('id', $orderId)->value('coupon_discount_bearer'));
    }

    private function createLegacyVendorPosOrder(): void
    {
        DB::table('orders')->insert([
            'id' => self::ORDER_ID, 'customer_id' => 0, 'is_guest' => 0, 'seller_id' => self::SELLER_ID, 'seller_is' => 'seller', 'order_type' => 'POS',
            'order_amount' => 375, 'total_tax_amount' => 0, 'discount_amount' => 50, 'coupon_code' => 'asdf', 'coupon_discount_bearer' => 'inhouse',
            'extra_discount' => 10, 'extra_discount_type' => 'percent', 'shipping_cost' => 0, 'refer_and_earn_discount' => 0,
            'business_module' => 'retail', 'order_status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->lineId = (int) DB::table('order_details')->insertGetId([
            'order_id' => self::ORDER_ID, 'product_id' => 1, 'seller_id' => self::SELLER_ID, 'qty' => 1, 'price' => 500, 'tax' => 25, 'tax_model' => 'exclude',
            'discount' => 50, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function postLegacyDeliveredJournal(?string $deliveredAt = null): void
    {
        $result = app(LedgerPostingService::class)->postOrderDelivered(order: [
            'id' => self::ORDER_ID, 'seller_is' => 'seller', 'seller_id' => self::SELLER_ID, 'business_module' => 'retail', 'payment_method' => 'cash',
            'order_amount' => '375', 'delivered_at' => $deliveredAt ?? now()->toDateTimeString(),
            'goods_lines' => [['amount' => '450', 'reference' => ['order_detail', $this->lineId]]],
            'coupon_amount' => '50', 'coupon_bearer' => 'inhouse', 'coupon_is_free_delivery' => false, 'referral_bearer' => 'admin',
            'commission' => '0', 'tax' => '25', 'owner_discount' => '50', 'shipping_cost' => '0', 'is_shipping_free' => false, 'extra_discount' => '10',
            'free_delivery_bearer' => 'admin', 'shipping_responsibility' => 'inhouse_shipping', 'referral_discount' => '0',
            'collector_account' => LedgerAccount::CASH_HELD_BY_VENDORS, 'collector_party' => [LedgerAccount::PARTY_SELLER, self::SELLER_ID],
        ]);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $result);
    }

    private function recordCorrection(): string
    {
        return app(OrderLedgerObserver::class)->recordDeliveryCorrection(order: $this->findOrder(), shopIds: $this->shopIds(), origin: LedgerPostingService::ORIGIN_BACKFILL)[0]['result'];
    }

    private function findOrder()
    {
        return app(OrderService::class)->findForLedger(id: self::ORDER_ID);
    }

    private function shopIds(): array
    {
        return app(ShopService::class)->getShopIdsByOwner();
    }

    private function vendorNet(): BigDecimal
    {
        return $this->accountNet(account: LedgerAccount::PAYABLE_TO_VENDORS);
    }

    private function accountNet(string $account): BigDecimal
    {
        $row = DB::table('ledger_entries')
            ->join('ledger_journals', 'ledger_journals.id', '=', 'ledger_entries.journal_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->where('ledger_accounts.code', $account)
            ->where('ledger_journals.source_type', 'order')
            ->where('ledger_journals.source_id', (string) self::ORDER_ID)
            ->selectRaw('COALESCE(SUM(ledger_entries.credit), 0) AS credit, COALESCE(SUM(ledger_entries.debit), 0) AS debit')
            ->first();

        return Amount::of($row->credit)->minus(Amount::of($row->debit));
    }
}
