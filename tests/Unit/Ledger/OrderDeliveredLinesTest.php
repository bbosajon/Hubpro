<?php

namespace Tests\Unit\Ledger;

use Alimrun\Ledger\Models\Journal;
use Alimrun\Ledger\Support\Amount;
use App\Enums\LedgerAccount;
use App\Enums\LedgerTag;
use App\Services\New\Ledger\LedgerPostingService;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OrderDeliveredLinesTest extends TestCase
{
    public static function vendorCases(): array
    {
        return [
            'case 1: inhouse shipping, admin free delivery, admin coupon' => ['inhouse_shipping', 'admin', 'inhouse', '-3', '190'],
            'case 2: inhouse shipping, admin free delivery, seller coupon' => ['inhouse_shipping', 'admin', 'seller', '17', '170'],
            'case 3: inhouse shipping, seller free delivery, admin coupon' => ['inhouse_shipping', 'seller', 'inhouse', '12', '175'],
            'case 4: inhouse shipping, seller free delivery, seller coupon' => ['inhouse_shipping', 'seller', 'seller', '32', '155'],
            'case 5: sellerwise shipping, admin free delivery, admin coupon' => ['sellerwise_shipping', 'admin', 'inhouse', '-18', '205'],
            'case 6: sellerwise shipping, admin free delivery, seller coupon' => ['sellerwise_shipping', 'admin', 'seller', '2', '185'],
            'case 7: sellerwise shipping, seller free delivery, admin coupon' => ['sellerwise_shipping', 'seller', 'inhouse', '-3', '190'],
            'case 8: sellerwise shipping, seller free delivery, seller coupon' => ['sellerwise_shipping', 'seller', 'seller', '17', '170'],
        ];
    }

    #[DataProvider('vendorCases')]
    public function test_vendor_case_balances_and_matches_the_old_formulas(string $shipping, string $freeDeliveryBearer, string $couponBearer, string $adminNet, string $sellerNet): void
    {
        $built = $this->service()->buildOrderDeliveredLines(order: $this->order(sellerIs: 'seller', shipping: $shipping, freeDeliveryBearer: $freeDeliveryBearer, couponBearer: $couponBearer));

        $this->assertBalanced(lines: $built['lines']);
        $this->assertSame(0, Amount::of('187')->compareTo(Amount::of($built['customer_amount'])));
        $this->assertSame(0, Amount::of($adminNet)->compareTo($this->adminNet(lines: $built['lines'])));
        $this->assertSame(0, Amount::of($sellerNet)->compareTo($this->accountNet(lines: $built['lines'], account: LedgerAccount::PAYABLE_TO_VENDORS)));
    }

    public function test_inhouse_order_ignores_bearers_and_holds_tax_as_a_liability(): void
    {
        $built = $this->service()->buildOrderDeliveredLines(order: $this->order(sellerIs: 'admin', shipping: 'sellerwise_shipping', freeDeliveryBearer: 'seller', couponBearer: 'seller'));

        $this->assertBalanced(lines: $built['lines']);
        $this->assertSame(0, Amount::of('170')->compareTo($this->adminNet(lines: $built['lines'])));
        $this->assertSame(0, Amount::of('17')->compareTo($this->accountNet(lines: $built['lines'], account: LedgerAccount::TAX_PAYABLE)));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(lines: $built['lines'], account: LedgerAccount::PAYABLE_TO_VENDORS)));
    }

    public function test_order_without_discounts_posts_no_zero_lines(): void
    {
        $order = $this->order(sellerIs: 'seller', shipping: 'inhouse_shipping', freeDeliveryBearer: 'admin', couponBearer: 'inhouse');
        $order['coupon_amount'] = 0;
        $order['is_shipping_free'] = false;

        $built = $this->service()->buildOrderDeliveredLines(order: $order);

        $this->assertBalanced(lines: $built['lines']);
        $this->assertSame(0, Amount::of('222')->compareTo(Amount::of($built['customer_amount'])));
        $this->assertNotContains(LedgerAccount::PLATFORM_COUPON_DISCOUNTS, array_column($built['lines'], 'account'));
        $this->assertNotContains(LedgerAccount::FREE_DELIVERY_SUBSIDY, array_column($built['lines'], 'account'));
    }

    public function test_owner_discount_is_borne_by_the_vendor_on_a_vendor_order(): void
    {
        $order = $this->order(sellerIs: 'seller', shipping: 'inhouse_shipping', freeDeliveryBearer: 'admin', couponBearer: 'inhouse');
        $order['owner_discount'] = '10';

        $built = $this->service()->buildOrderDeliveredLines(order: $order);

        $this->assertBalanced(lines: $built['lines']);
        $this->assertSame(0, Amount::of('177')->compareTo(Amount::of($built['customer_amount'])));
        $this->assertSame(0, Amount::of('180')->compareTo($this->accountNet(lines: $built['lines'], account: LedgerAccount::PAYABLE_TO_VENDORS)));
        $this->assertSame(0, Amount::of('-3')->compareTo($this->adminNet(lines: $built['lines'])));
    }

    public static function freeDeliveryCouponCases(): array
    {
        return [
            'admin bears the free delivery coupon' => ['inhouse', LedgerAccount::FREE_DELIVERY_SUBSIDY],
            'vendor bears the free delivery coupon' => ['seller', LedgerAccount::PAYABLE_TO_VENDORS],
        ];
    }

    #[DataProvider('freeDeliveryCouponCases')]
    public function test_free_delivery_coupon_is_booked_as_free_delivery(string $couponBearer, string $expectedAccount): void
    {
        $order = $this->order(sellerIs: 'seller', shipping: 'inhouse_shipping', freeDeliveryBearer: 'admin', couponBearer: $couponBearer);
        $order['coupon_is_free_delivery'] = true;
        $order['coupon_amount'] = '15';
        $order['is_shipping_free'] = false;

        $built = $this->service()->buildOrderDeliveredLines(order: $order);
        $couponLines = array_values(array_filter($built['lines'], fn (array $line): bool => $line['tag'] === LedgerTag::FREE_DELIVERY_COUPON));

        $this->assertBalanced(lines: $built['lines']);
        $this->assertCount(1, $couponLines);
        $this->assertSame($expectedAccount, $couponLines[0]['account']);
        $this->assertNotContains(LedgerTag::COUPON, array_column($built['lines'], 'tag'));
    }

    public function test_referral_discount_is_paid_by_admin_on_prepaid_orders(): void
    {
        $order = $this->order(sellerIs: 'seller', shipping: 'sellerwise_shipping', freeDeliveryBearer: 'admin', couponBearer: 'inhouse');
        $order['referral_discount'] = '5';
        $order['referral_bearer'] = 'admin';

        $built = $this->service()->buildOrderDeliveredLines(order: $order);

        $this->assertBalanced(lines: $built['lines']);
        $this->assertSame(0, Amount::of('-5')->compareTo($this->accountNet(lines: $built['lines'], account: LedgerAccount::REFERRAL_DISCOUNT)));
        $this->assertSame(0, Amount::of('205')->compareTo($this->accountNet(lines: $built['lines'], account: LedgerAccount::PAYABLE_TO_VENDORS)));
    }

    public function test_referral_discount_is_paid_by_the_vendor_when_the_vendor_keeps_the_cash(): void
    {
        $order = $this->order(sellerIs: 'seller', shipping: 'sellerwise_shipping', freeDeliveryBearer: 'admin', couponBearer: 'inhouse');
        $order['referral_discount'] = '5';
        $order['referral_bearer'] = 'seller';

        $built = $this->service()->buildOrderDeliveredLines(order: $order);

        $this->assertBalanced(lines: $built['lines']);
        $this->assertNotContains(LedgerAccount::REFERRAL_DISCOUNT, array_column($built['lines'], 'account'));
        $this->assertSame(0, Amount::of('200')->compareTo($this->accountNet(lines: $built['lines'], account: LedgerAccount::PAYABLE_TO_VENDORS)));
    }

    public function test_owner_discount_on_an_inhouse_order_is_a_platform_discount(): void
    {
        $order = $this->order(sellerIs: 'admin', shipping: 'inhouse_shipping', freeDeliveryBearer: 'admin', couponBearer: 'inhouse');
        $order['owner_discount'] = '10';

        $built = $this->service()->buildOrderDeliveredLines(order: $order);
        $ownerLines = array_values(array_filter($built['lines'], fn (array $line): bool => $line['tag'] === LedgerTag::OWNER_DISCOUNT));

        $this->assertBalanced(lines: $built['lines']);
        $this->assertSame(LedgerAccount::PLATFORM_COUPON_DISCOUNTS, $ownerLines[0]['account']);
        $this->assertSame(0, Amount::of('177')->compareTo(Amount::of($built['customer_amount'])));
    }

    private function service(): LedgerPostingService
    {
        return new LedgerPostingService(journal: new Journal);
    }

    private function order(string $sellerIs, string $shipping, string $freeDeliveryBearer, string $couponBearer): array
    {
        return [
            'seller_is' => $sellerIs,
            'seller_id' => 44,
            'goods_lines' => [['amount' => '190', 'reference' => ['order_detail', 1]]],
            'coupon_amount' => '20',
            'coupon_bearer' => $couponBearer,
            'commission' => '17',
            'tax' => '17',
            'shipping_cost' => '15',
            'is_shipping_free' => true,
            'extra_discount' => '15',
            'free_delivery_bearer' => $freeDeliveryBearer,
            'shipping_responsibility' => $shipping,
            'referral_discount' => '0',
            'collector_account' => LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS,
            'collector_party' => [LedgerAccount::PARTY_CUSTOMER, 812],
        ];
    }

    private function assertBalanced(array $lines): void
    {
        $debit = $this->sumSide(lines: $lines, side: 'debit');
        $credit = $this->sumSide(lines: $lines, side: 'credit');

        $this->assertSame(0, $debit->compareTo($credit), 'Debits '.$debit.' differ from credits '.$credit);
    }

    private function sumSide(array $lines, string $side): BigDecimal
    {
        return array_reduce(
            array_filter($lines, fn (array $line): bool => $line['side'] === $side),
            fn (BigDecimal $sum, array $line): BigDecimal => $sum->plus(Amount::of($line['amount'])),
            Amount::zero(),
        );
    }

    private function adminNet(array $lines): BigDecimal
    {
        $net = Amount::zero();

        foreach ($lines as $line) {
            $signed = $line['side'] === 'credit' ? Amount::of($line['amount']) : Amount::of($line['amount'])->negated();
            if (str_starts_with($line['account'], '4') || str_starts_with($line['account'], '5')) {
                $net = $net->plus($signed);
            }
        }

        return $net;
    }

    private function accountNet(array $lines, string $account): BigDecimal
    {
        $net = Amount::zero();

        foreach ($lines as $line) {
            if ($line['account'] === $account) {
                $net = $net->plus($line['side'] === 'credit' ? Amount::of($line['amount']) : Amount::of($line['amount'])->negated());
            }
        }

        return $net;
    }
}
