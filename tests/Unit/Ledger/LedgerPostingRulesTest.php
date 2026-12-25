<?php

namespace Tests\Unit\Ledger;

use Alimrun\Ledger\Models\Journal;
use Alimrun\Ledger\Support\Amount;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Observers\Ledger\OrderLedgerObserver;
use App\Services\New\Ledger\LedgerPostingService;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class LedgerPostingRulesTest extends TestCase
{
    public static function walletCases(): array
    {
        return [
            'money added to wallet with bonus' => [['transaction_type' => 'add_fund', 'credit' => '100', 'admin_bonus' => '10'], LedgerEvent::WALLET_TOPUP, [LedgerAccount::PAYMENT_GATEWAY_CLEARING => '-100', LedgerAccount::WALLET_TOPUP_BONUS => '-10', LedgerAccount::CUSTOMER_WALLET => '110']],
            'wallet credit by admin' => [['transaction_type' => 'add_fund_by_admin', 'credit' => '40'], LedgerEvent::WALLET_ADMIN_CREDIT, [LedgerAccount::WALLET_ADJUSTMENTS => '-40', LedgerAccount::CUSTOMER_WALLET => '40']],
            'referral reward' => [['transaction_type' => 'add_fund_by_admin', 'credit' => '25', 'reference' => 'earned_by_referral'], LedgerEvent::REFERRAL_EARNED, [LedgerAccount::REFERRAL_EARNINGS => '-25', LedgerAccount::CUSTOMER_WALLET => '25']],
            'loyalty points converted' => [['transaction_type' => 'loyalty_point', 'credit' => '8'], LedgerEvent::LOYALTY_CONVERTED, [LedgerAccount::LOYALTY_POINTS_OWED => '-8', LedgerAccount::CUSTOMER_WALLET => '8']],
            'order edit due paid from wallet' => [['transaction_type' => 'due_payment_for_order', 'debit' => '30'], LedgerEvent::WALLET_ORDER_DUE_PAID, [LedgerAccount::CUSTOMER_WALLET => '-30', LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS => '30']],
            'order edit amount returned' => [['transaction_type' => 'return_order_amount_by_admin', 'credit' => '12'], LedgerEvent::WALLET_ORDER_AMOUNT_RETURNED, [LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS => '-12', LedgerAccount::CUSTOMER_WALLET => '12']],
            'auction entry fee' => [['transaction_type' => 'auction_entry_fee', 'debit' => '5'], LedgerEvent::AUCTION_ENTRY_FEE, [LedgerAccount::CUSTOMER_WALLET => '-5', LedgerAccount::AUCTION_ENTRY_FEE_REVENUE => '5']],
            'auction claim payment' => [['transaction_type' => 'auction_claim_payment', 'debit' => '300'], LedgerEvent::AUCTION_CLAIM_PAID, [LedgerAccount::CUSTOMER_WALLET => '-300', LedgerAccount::PAYABLE_TO_AUCTION_OWNERS => '300']],
            'auction commission payment' => [['transaction_type' => 'auction_commission_payment', 'debit' => '15'], LedgerEvent::AUCTION_COMMISSION_PAID, [LedgerAccount::CUSTOMER_WALLET => '-15', LedgerAccount::AUCTION_COMMISSION_REVENUE => '15']],
        ];
    }

    #[DataProvider('walletCases')]
    public function test_wallet_activity_maps_to_the_right_accounts(array $row, string $event, array $expectedNets): void
    {
        $mapping = $this->walletMapping(row: $row);

        $this->assertSame($event, $mapping['event']);
        $this->assertSame($expectedNets, $this->nets(lines: $mapping['lines']));
    }

    public function test_converting_points_books_the_expense_for_points_not_yet_expensed(): void
    {
        $mapping = $this->walletMapping(row: ['transaction_type' => 'loyalty_point', 'credit' => '8'], unconvertedLoyaltyValue: '5');

        $this->assertSame(LedgerEvent::LOYALTY_CONVERTED, $mapping['event']);
        $this->assertSame([LedgerAccount::LOYALTY_POINTS_OWED => '-8', LedgerAccount::CUSTOMER_WALLET => '8', LedgerAccount::LOYALTY_POINT_CONVERSIONS => '-5', LedgerAccount::LOYALTY_POINTS_NOT_CONVERTED => '5'], $this->nets(lines: $mapping['lines']));
    }

    public function test_converting_points_never_expenses_more_than_the_converted_amount(): void
    {
        $mapping = $this->walletMapping(row: ['transaction_type' => 'loyalty_point', 'credit' => '8'], unconvertedLoyaltyValue: '20');

        $this->assertSame([LedgerAccount::LOYALTY_POINTS_OWED => '-8', LedgerAccount::CUSTOMER_WALLET => '8', LedgerAccount::LOYALTY_POINT_CONVERSIONS => '-8', LedgerAccount::LOYALTY_POINTS_NOT_CONVERTED => '8'], $this->nets(lines: $mapping['lines']));
    }

    public function test_auction_claim_payment_is_not_credited_to_the_paying_customer(): void
    {
        $mapping = $this->walletMapping(row: ['transaction_type' => 'auction_claim_payment', 'debit' => '300']);
        $payable = array_values(array_filter($mapping['lines'], fn (array $line): bool => $line['account'] === LedgerAccount::PAYABLE_TO_AUCTION_OWNERS));

        $this->assertNull($payable[0]['party']);
    }

    public function test_wallet_rows_posted_by_orders_and_refunds_are_skipped(): void
    {
        $this->assertNull($this->walletMapping(row: ['transaction_type' => 'order_place', 'debit' => '50']));
        $this->assertNull($this->walletMapping(row: ['transaction_type' => 'order_refund', 'credit' => '50']));
    }

    public function test_vendor_pos_cash_and_card_sales_are_left_to_the_vendor(): void
    {
        foreach (['cash', 'card'] as $method) {
            $this->assertTrue($this->observerCall(method: 'isVendorOwnPosSale', order: $this->order(['order_type' => 'POS', 'seller_is' => 'seller', 'payment_method' => $method])));
        }

        $this->assertFalse($this->observerCall(method: 'isVendorOwnPosSale', order: $this->order(['order_type' => 'POS', 'seller_is' => 'seller', 'payment_method' => 'wallet'])));
        $this->assertFalse($this->observerCall(method: 'isVendorOwnPosSale', order: $this->order(['order_type' => 'POS', 'seller_is' => 'admin', 'payment_method' => 'cash'])));
        $this->assertFalse($this->observerCall(method: 'isVendorOwnPosSale', order: $this->order(['order_type' => 'default_type', 'seller_is' => 'seller', 'payment_method' => 'cash_on_delivery'])));
    }

    public function test_percent_extra_discount_is_read_from_the_saved_order_total(): void
    {
        $order = $this->order(['extra_discount' => '10', 'extra_discount_type' => 'percent', 'is_shipping_free' => false, 'discount_amount' => '20', 'order_amount' => '198', 'shipping_cost' => '0', 'total_tax_amount' => '0', 'refer_and_earn_discount' => '0']);
        $order->setRelation('details', new Collection([
            new OrderDetail(['price' => '100', 'qty' => 2, 'discount' => '10']),
            new OrderDetail(['price' => '50', 'qty' => 1, 'discount' => '0']),
        ]));

        $this->assertEqualsWithDelta(22.0, $this->observerCall(method: 'ownerDiscount', order: $order), 0.000001);

        $order->setAttribute('order_amount', '170');
        $this->assertEqualsWithDelta(50.0, $this->observerCall(method: 'ownerDiscount', order: $order), 0.000001);
    }

    public static function referralBearerCases(): array
    {
        return [
            'vendor ships and collects cash' => ['seller', 'sellerwise_shipping', 'cash_on_delivery', 'seller'],
            'vendor ships, offline payment' => ['seller', 'sellerwise_shipping', 'offline_payment', 'seller'],
            'vendor ships, paid online' => ['seller', 'sellerwise_shipping', 'ssl_commerz', 'admin'],
            'admin ships, cash on delivery' => ['seller', 'inhouse_shipping', 'cash_on_delivery', 'admin'],
            'in-house order' => ['admin', 'sellerwise_shipping', 'cash_on_delivery', 'admin'],
        ];
    }

    #[DataProvider('referralBearerCases')]
    public function test_referral_discount_bearer_matches_the_old_wallets(string $sellerIs, string $shipping, string $paymentMethod, string $bearer): void
    {
        $order = $this->order(['seller_is' => $sellerIs, 'shipping_responsibility' => $shipping, 'payment_method' => $paymentMethod]);

        $this->assertSame($bearer, $this->observerCall(method: 'referralBearer', order: $order, extra: ['isVendorOrder' => $sellerIs === 'seller']));
    }

    private function walletMapping(array $row, string $unconvertedLoyaltyValue = '0'): ?array
    {
        $method = new ReflectionMethod(LedgerPostingService::class, 'walletMapping');

        return $method->invoke(new LedgerPostingService(journal: new Journal), $row + ['user_id' => 7, 'credit' => '0', 'debit' => '0', 'admin_bonus' => '0', 'reference' => null], Amount::of($unconvertedLoyaltyValue));
    }

    private function nets(array $lines): array
    {
        $nets = [];

        foreach ($lines as $line) {
            $amount = (float) $line['amount'];
            if ($amount <= 0) {
                continue;
            }
            $nets[$line['account']] = rtrim(rtrim(number_format(($nets[$line['account']] ?? 0) + ($line['side'] === 'credit' ? $amount : -$amount), 6, '.', ''), '0'), '.');
        }

        return $nets;
    }

    private function order(array $attributes): Order
    {
        $order = new Order;
        $order->setRawAttributes($attributes + ['order_type' => 'default_type', 'seller_is' => 'seller', 'payment_method' => 'cash_on_delivery', 'shipping_responsibility' => 'inhouse_shipping']);

        return $order;
    }

    private function observerCall(string $method, Order $order, array $extra = []): mixed
    {
        $observer = new OrderLedgerObserver;

        return (new ReflectionMethod($observer, $method))->invoke($observer, $order, ...array_values($extra));
    }
}
