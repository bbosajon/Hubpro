<?php

namespace Tests\Feature\Ledger;

use Alimrun\Ledger\Support\Amount;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Observers\Ledger\OrderLedgerObserver;
use App\Services\New\Ledger\LedgerPostingService;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class OrderCancelledAfterDeliveryTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ORDER_ID = 990271;

    private const REVERSAL_KEY = 'order:990271:returned';

    private array $lineIds = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! Schema::hasTable('ledger_journals')) {
            $this->markTestSkipped('The test database has no ledger tables yet.');
        }

        config(['ledger.live_posting' => false, 'ledger.enabled' => true]);
        $this->createDeliveredInhouseOrder();
        $this->postDelivered();
    }

    public function test_canceling_a_delivered_order_reverses_its_delivered_journal(): void
    {
        DB::table('orders')->where('id', self::ORDER_ID)->update(['order_status' => 'canceled']);

        $this->replayOrder();

        $this->assertSame(LedgerEvent::ORDER_CANCELLED_AFTER_DELIVERY, DB::table('ledger_journals')->where('idempotency_key', self::REVERSAL_KEY)->value('event'));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(account: LedgerAccount::INHOUSE_SALES)));
        $this->assertSame(0, Amount::of('400')->compareTo($this->accountNet(account: LedgerAccount::REFUNDS_PAYABLE)));
    }

    public function test_a_failed_delivery_after_delivered_is_reversed_too(): void
    {
        DB::table('orders')->where('id', self::ORDER_ID)->update(['order_status' => 'failed']);

        $this->replayOrder();

        $this->assertSame(1, $this->journalCount(key: self::REVERSAL_KEY));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(account: LedgerAccount::INHOUSE_SALES)));
    }

    public function test_the_reversal_is_posted_once_even_when_the_order_later_turns_returned(): void
    {
        DB::table('orders')->where('id', self::ORDER_ID)->update(['order_status' => 'canceled']);
        $this->replayOrder();
        $this->replayOrder();
        DB::table('orders')->where('id', self::ORDER_ID)->update(['order_status' => 'returned']);
        $this->replayOrder();

        $this->assertSame(1, $this->journalCount(key: self::REVERSAL_KEY));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(account: LedgerAccount::INHOUSE_SALES)));
    }

    public function test_an_order_canceled_before_delivery_posts_no_reversal(): void
    {
        DB::table('ledger_journals')->where('idempotency_key', 'order:'.self::ORDER_ID.':delivered')->update(['idempotency_key' => 'order:'.self::ORDER_ID.':delivered:moved']);
        DB::table('orders')->where('id', self::ORDER_ID)->update(['order_status' => 'canceled']);

        $this->replayOrder();

        $this->assertSame(0, $this->journalCount(key: self::REVERSAL_KEY));
    }

    private function replayOrder(): void
    {
        app(OrderLedgerObserver::class)->recordOutboxEvent(event: OrderLedgerObserver::OUTBOX_EVENT_ORDER, sourceId: (string) self::ORDER_ID, payload: []);
    }

    private function createDeliveredInhouseOrder(): void
    {
        DB::table('orders')->insert([
            'id' => self::ORDER_ID, 'customer_id' => 1, 'is_guest' => 0, 'seller_id' => 1, 'seller_is' => 'admin', 'order_amount' => 400,
            'discount_amount' => 0, 'refer_and_earn_discount' => 0, 'business_module' => 'retail', 'order_status' => 'delivered', 'payment_status' => 'paid',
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
            'order_amount' => '400', 'delivered_at' => now()->toDateTimeString(),
            'goods_lines' => [['amount' => '100', 'reference' => ['order_detail', $this->lineIds[0]]], ['amount' => '300', 'reference' => ['order_detail', $this->lineIds[1]]]],
            'coupon_amount' => '0', 'coupon_bearer' => 'inhouse', 'coupon_is_free_delivery' => false, 'referral_bearer' => 'admin',
            'commission' => '0', 'tax' => '0', 'owner_discount' => '0', 'shipping_cost' => '0', 'is_shipping_free' => false, 'extra_discount' => '0',
            'free_delivery_bearer' => 'admin', 'shipping_responsibility' => 'inhouse_shipping', 'referral_discount' => '0',
            'collector_account' => LedgerAccount::BANK, 'collector_party' => null,
        ]);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $result);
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

    private function journalCount(string $key): int
    {
        return DB::table('ledger_journals')->where('idempotency_key', $key)->count();
    }
}
