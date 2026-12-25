<?php

namespace Database\Seeders\LoadTest\Scenario;

use Alimrun\Ledger\Support\Table;
use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Services\New\CouponService;
use App\Services\New\Ledger\LedgerReportService;
use App\Services\New\OrderService;
use App\Services\New\OrderTransactionService;
use App\Services\New\Pos\PosCartService;
use App\Services\New\WithdrawRequestService;

class IntegrityCheck
{
    private const AMOUNT_TOLERANCE = 0.05;

    private const PLACEHOLDER_ORDER_GROUP = 'def-order-group';

    public function __construct(private readonly Registry $registry) {}

    public function run(): array
    {
        return [
            ...$this->countRecordViolations(),
            ...$this->countTransactionStateViolations(),
            ...$this->countSellerAmountViolations(),
            ...$this->countOrderFlowViolations(),
            ...$this->countCouponViolations(),
            ...$this->countRefundViolations(),
            ...$this->countLoyaltyViolations(),
            ...$this->countStockViolations(),
            ...$this->countVendorWalletViolations(),
            ...$this->countLedgerViolations(),
            ...$this->countTimelineViolations(),
        ];
    }

    private function countRecordViolations(): array
    {
        $orders = $this->registry->baseline('orders');
        $lines = $this->registry->baseline('order_details');
        $products = $this->registry->baseline('products');
        $reviews = $this->registry->baseline('reviews');
        $refunds = $this->registry->baseline('refund_requests');
        $users = $this->registry->baseline('users');
        $auctions = $this->registry->baseline('auction_products');

        return [
            ...$this->countEach(
                names: ['Order lines without an order', 'Order lines without a product', 'Order lines bought before their product existed'],
                sql: 'SELECT SUM(o.id IS NULL), SUM(p.id IS NULL), SUM(o.created_at < p.created_at) FROM order_details d LEFT JOIN orders o ON o.id = d.order_id LEFT JOIN products p ON p.id = d.product_id WHERE d.id > ?',
                bindings: [$lines],
            ),
            'Orders whose total differs from their lines' => $this->count(
                sql: "SELECT COUNT(*) FROM orders o JOIN (SELECT order_id, SUM(price * qty - discount) AS goods FROM order_details WHERE id > ? GROUP BY order_id) d ON d.order_id = o.id
                 WHERE o.id > ? AND ABS(o.order_amount - (d.goods + IF(o.tax_model = 'include', 0, o.total_tax_amount) + o.shipping_cost - o.discount_amount)) > ?",
                bindings: [$lines, $orders, self::AMOUNT_TOLERANCE],
            ),
            'Orders without lines' => $this->count(sql: 'SELECT COUNT(*) FROM orders o LEFT JOIN order_details d ON d.order_id = o.id WHERE o.id > ? AND d.id IS NULL', bindings: [$orders]),
            'Product reviews on undelivered orders' => $this->count(sql: "SELECT COUNT(*) FROM reviews r JOIN orders o ON o.id = r.order_id WHERE r.id > ? AND o.order_status <> 'delivered'", bindings: [$reviews]),
            'Refunds on orders never delivered' => $this->count(sql: "SELECT COUNT(*) FROM refund_requests r JOIN orders o ON o.id = r.order_id WHERE r.id > ? AND o.order_status <> 'delivered'", bindings: [$refunds]),
            'Products in a missing category' => $this->count(sql: 'SELECT COUNT(*) FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.id > ? AND c.id IS NULL', bindings: [$products]),
            'Variant products whose stock rows differ from stock' => $this->count(
                sql: 'SELECT COUNT(*) FROM products p JOIN (SELECT product_id, SUM(qty) AS stock FROM product_stocks GROUP BY product_id) s ON s.product_id = p.id WHERE p.id > ? AND p.variant_product = 1 AND s.stock <> p.current_stock',
                bindings: [$products],
            ),
            'Customers who joined after their first order' => $this->count(sql: 'SELECT COUNT(*) FROM users u JOIN (SELECT customer_id, MIN(created_at) AS first_order_at FROM orders WHERE id > ? AND is_guest = 0 GROUP BY customer_id) o ON o.customer_id = u.id WHERE u.id > ? AND u.created_at > o.first_order_at', bindings: [$orders, $users]),
            'Auction winners without a winning bid' => $this->count(sql: 'SELECT COUNT(*) FROM auction_products a LEFT JOIN auction_bids b ON b.id = a.winning_bid_id WHERE a.id > ? AND a.winner_user_id IS NOT NULL AND b.id IS NULL', bindings: [$auctions]),
            'Auction highest bid below starting price' => $this->count(sql: 'SELECT COUNT(*) FROM auction_products WHERE id > ? AND total_bids > 0 AND current_highest_bid_amount < starting_price', bindings: [$auctions]),
        ];
    }

    private function countTransactionStateViolations(): array
    {
        $pos = $this->quote(values: OrderService::SOURCE_POS);
        $settledOnDelivery = $this->quote(values: [OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY, OrderService::PAYMENT_METHOD_OFFLINE]);
        $openStatuses = $this->quote(values: OrderService::ONGOING_STATUSES);
        $closedStatuses = $this->quote(values: [OrderService::STATUS_CANCELED, OrderService::STATUS_FAILED, OrderService::STATUS_RETURNED]);
        $delivered = $this->quote(values: OrderService::STATUS_DELIVERED);
        $paid = $this->quote(values: OrderService::PAYMENT_STATUS_PAID);
        $hold = $this->quote(values: OrderTransactionService::STATUS_HOLD);
        $disburse = $this->quote(values: OrderTransactionService::STATUS_DISBURSE);
        $canceled = $this->quote(values: OrderTransactionService::STATUS_CANCELED);

        return $this->countEach(
            names: [
                'Delivered orders whose transaction is not disbursed',
                'Canceled, failed or returned prepaid orders whose transaction is not canceled',
                'Undelivered cash or offline orders with a transaction',
                'POS orders with a transaction',
                'Held transactions on orders that are not open and paid',
                'Open prepaid orders without a held transaction',
            ],
            sql: "SELECT
                    SUM(o.order_type <> {$pos} AND o.order_status = {$delivered} AND NOT (t.status <=> {$disburse})),
                    SUM(o.order_type <> {$pos} AND o.order_status IN ({$closedStatuses}) AND o.payment_method NOT IN ({$settledOnDelivery}) AND NOT (t.status <=> {$canceled})),
                    SUM(o.order_type <> {$pos} AND o.payment_method IN ({$settledOnDelivery}) AND o.order_status <> {$delivered} AND t.id IS NOT NULL),
                    SUM(o.order_type = {$pos} AND t.id IS NOT NULL),
                    SUM(t.status = {$hold} AND NOT (o.order_status IN ({$openStatuses}) AND o.payment_status = {$paid})),
                    SUM(o.order_type <> {$pos} AND o.order_status IN ({$openStatuses}) AND o.payment_method NOT IN ({$settledOnDelivery}) AND NOT (t.status <=> {$hold}))
                FROM orders o
                LEFT JOIN order_transactions t ON t.order_id = o.id
                WHERE o.id > ?",
            bindings: [$this->registry->baseline('orders')],
        );
    }

    private function countSellerAmountViolations(): array
    {
        $seller = $this->quote(values: OrderTransactionService::SELLER_IS_SELLER);
        $admin = $this->quote(values: OrderTransactionService::SELLER_IS_ADMIN);
        $couponDiscount = $this->quote(values: OrderService::DISCOUNT_TYPE_COUPON);
        $inhouse = $this->quote(values: CouponService::BEARER_INHOUSE);
        $sellerwise = $this->quote(values: OrderService::SHIPPING_RESPONSIBILITY_SELLERWISE);

        return [
            'Transactions whose seller amount differs from the app formula' => $this->count(
                sql: "SELECT COUNT(*) FROM order_transactions t
                    JOIN orders o ON o.id = t.order_id
                    JOIN (SELECT order_id, SUM(price * qty - discount) AS goods FROM order_details WHERE id > ? GROUP BY order_id) d ON d.order_id = o.id
                    WHERE t.id > ? AND ABS(t.seller_amount - (
                        d.goods - o.discount_amount - t.admin_commission + o.total_tax_amount
                        + CASE WHEN o.seller_is = {$seller} AND o.coupon_code NOT IN ('', '0') AND o.discount_type = {$couponDiscount} AND o.coupon_discount_bearer = {$inhouse} THEN o.discount_amount ELSE 0 END
                        + CASE
                            WHEN o.seller_is = {$seller} AND o.shipping_responsibility = {$sellerwise} AND o.is_shipping_free = 0 THEN o.shipping_cost
                            WHEN o.seller_is = {$seller} AND o.shipping_responsibility = {$sellerwise} AND o.free_delivery_bearer = {$admin} THEN o.extra_discount
                            WHEN o.seller_is = {$seller} AND NOT (o.shipping_responsibility <=> {$sellerwise}) AND o.is_shipping_free = 1 AND o.free_delivery_bearer = {$seller} THEN -o.extra_discount
                            ELSE 0
                        END
                    )) > ?",
                bindings: [$this->registry->baseline('order_details'), $this->registry->baseline('order_transactions'), self::AMOUNT_TOLERANCE],
            ),
        ];
    }

    private function countOrderFlowViolations(): array
    {
        $orders = $this->registry->baseline('orders');
        $pos = $this->quote(values: OrderService::SOURCE_POS);
        $settledOnDelivery = $this->quote(values: [OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY, OrderService::PAYMENT_METHOD_OFFLINE]);
        $wholesale = $this->quote(values: BusinessModule::WHOLESALE);

        return [
            'Prepaid orders with a pending status' => $this->count(
                sql: "SELECT COUNT(DISTINCT h.order_id) FROM order_status_histories h JOIN orders o ON o.id = h.order_id
                    WHERE h.status = ? AND h.order_id > ? AND o.order_type <> {$pos} AND o.payment_method NOT IN ({$settledOnDelivery})",
                bindings: [OrderService::STATUS_PENDING, $orders],
            ),
            ...$this->countEach(
                names: [
                    'Cash payments outside POS',
                    'Wholesale guest orders',
                    'Wholesale POS orders',
                    'Online orders on the placeholder group id',
                ],
                sql: "SELECT
                        SUM(payment_method = ? AND order_type <> {$pos}),
                        SUM(business_module = {$wholesale} AND is_guest = 1),
                        SUM(business_module = {$wholesale} AND order_type = {$pos}),
                        SUM(order_group_id = ? AND order_type <> {$pos})
                    FROM orders WHERE id > ?",
                bindings: [PosCartService::PAYMENT_TYPE_CASH, self::PLACEHOLDER_ORDER_GROUP, $orders],
            ),
        ];
    }

    private function countCouponViolations(): array
    {
        $firstOrder = $this->quote(values: CouponService::TYPE_FIRST_ORDER);
        $freeDelivery = $this->quote(values: CouponService::TYPE_FREE_DELIVERY);
        $percentage = $this->quote(values: CouponService::DISCOUNT_TYPE_PERCENTAGE);
        $admin = $this->quote(values: OrderTransactionService::SELLER_IS_ADMIN);
        $seller = $this->quote(values: OrderTransactionService::SELLER_IS_SELLER);

        return $this->countEach(
            names: [
                'Coupons on guest orders',
                'Coupons used outside their dates',
                'Shop coupons used on another shop',
                'Shop coupons below their minimum purchase',
                'Coupon discounts above the coupon cap',
            ],
            sql: "SELECT
                    SUM(o.is_guest = 1),
                    SUM(DATE(o.created_at) < c.start_date OR DATE(o.created_at) > c.expire_date),
                    SUM(c.coupon_type <> {$firstOrder} AND ((c.seller_id IS NULL AND o.seller_is <> {$admin}) OR (c.seller_id > 0 AND (o.seller_is <> {$seller} OR o.seller_id <> c.seller_id)))),
                    SUM((c.seller_id IS NULL OR c.seller_id > 0) AND (SELECT SUM(d.price * d.qty - d.discount) FROM order_details d WHERE d.order_id = o.id) < c.min_purchase),
                    SUM(c.coupon_type <> {$freeDelivery} AND o.discount_amount > IF(c.discount_type = {$percentage}, c.max_discount, c.discount) + ?)
                FROM orders o
                JOIN coupons c ON c.code = o.coupon_code AND c.id > ?
                WHERE o.id > ? AND o.coupon_code NOT IN ('', '0')",
            bindings: [self::AMOUNT_TOLERANCE, $this->registry->baseline('coupons'), $this->registry->baseline('orders')],
        );
    }

    private function countRefundViolations(): array
    {
        $refunds = $this->registry->baseline('refund_requests');

        return [
            'Refunds above the line paid amount' => $this->count(
                sql: 'SELECT COUNT(*) FROM refund_requests r
                    JOIN order_details d ON d.id = r.order_details_id
                    JOIN orders o ON o.id = r.order_id
                    JOIN (SELECT order_id, SUM(price * qty - discount + tax) AS line_total FROM order_details WHERE order_id IN (SELECT order_id FROM refund_requests WHERE id > ?) GROUP BY order_id) l ON l.order_id = r.order_id
                    WHERE r.id > ? AND r.amount > (d.price * d.qty - d.discount + d.tax) - IF(l.line_total > 0, o.discount_amount * (d.price * d.qty - d.discount + d.tax) / l.line_total, 0) + ?',
                bindings: [$refunds, $refunds, self::AMOUNT_TOLERANCE],
            ),
        ];
    }

    private function countLoyaltyViolations(): array
    {
        $users = $this->registry->baseline('users');

        return [
            'Customers whose loyalty points differ from their point rows' => $this->count(
                sql: 'SELECT COUNT(*) FROM users u
                    LEFT JOIN (SELECT user_id, SUM(credit - debit) AS points FROM loyalty_point_transactions WHERE user_id > ? GROUP BY user_id) t ON t.user_id = u.id
                    WHERE u.id > ? AND ABS(u.loyalty_point - COALESCE(t.points, 0)) > ?',
                bindings: [$users, $users, self::AMOUNT_TOLERANCE],
            ),
        ];
    }

    private function countStockViolations(): array
    {
        return [
            'Products with negative stock' => $this->count(sql: 'SELECT COUNT(*) FROM products WHERE id > ? AND current_stock < 0', bindings: [$this->registry->baseline('products')]),
        ];
    }

    private function countVendorWalletViolations(): array
    {
        $sellers = $this->registry->baseline('sellers');

        return $this->countEach(
            names: [
                'Vendor wallets whose withdrawn differs from approved withdraws',
                'Vendor wallets whose pending withdraw differs from pending requests',
            ],
            sql: 'SELECT
                    SUM(ABS(w.withdrawn - COALESCE(r.approved_amount, 0)) > ?),
                    SUM(ABS(w.pending_withdraw - COALESCE(r.pending_amount, 0)) > ?)
                FROM seller_wallets w
                LEFT JOIN (
                    SELECT seller_id, SUM(IF(approved = ?, amount, 0)) AS approved_amount, SUM(IF(approved = ?, amount, 0)) AS pending_amount
                    FROM withdraw_requests WHERE seller_id > ? AND delivery_man_id IS NULL GROUP BY seller_id
                ) r ON r.seller_id = w.seller_id
                WHERE w.seller_id > ?',
            bindings: [
                self::AMOUNT_TOLERANCE, self::AMOUNT_TOLERANCE,
                WithdrawRequestService::APPROVAL_APPROVED, WithdrawRequestService::APPROVAL_PENDING,
                $sellers, $sellers,
            ],
        );
    }

    private function countLedgerViolations(): array
    {
        $journals = $this->registry->baseline(Table::name('journals'));
        $hasLedger = $this->count(sql: 'SELECT EXISTS (SELECT 1 FROM '.Table::name('journals').' WHERE id > ?)', bindings: [$journals]) > 0;
        $names = [
            'Unbalanced ledger journals',
            'Paid or delivered orders without a ledger journal',
            'Customer wallets below zero',
            'Customer wallet balances that differ from the ledger',
            'Vendors who withdrew more than the ledger credited them',
        ];

        if (! $hasLedger) {
            return array_fill_keys($names, 0);
        }

        return array_combine($names, [
            $this->countUnbalancedJournals(journals: $journals),
            $this->countUnjournaledOrders(journals: $journals),
            ...array_values($this->countEach(
                names: [$names[2], $names[3]],
                sql: 'SELECT SUM(COALESCE(b.credit_total - b.debit_total, 0) < -?), SUM(ABS(u.wallet_balance - COALESCE(b.credit_total - b.debit_total, 0)) > ?)
                    FROM users u
                    JOIN '.Table::name('accounts').' a ON a.code = ?
                    LEFT JOIN '.Table::name('balances').' b ON b.account_id = a.id AND b.party_type = ? AND b.party_id = CONCAT(u.id)
                    WHERE u.id > ?',
                bindings: [self::AMOUNT_TOLERANCE, self::AMOUNT_TOLERANCE, LedgerAccount::CUSTOMER_WALLET, LedgerAccount::PARTY_CUSTOMER, $this->registry->baseline('users')],
            )),
            $this->countVendorOverdraws(),
        ]);
    }

    private function countVendorOverdraws(): int
    {
        return $this->count(
            sql: 'SELECT COUNT(*) FROM seller_wallets w
                JOIN '.Table::name('accounts').' a ON a.code = ?
                LEFT JOIN '.Table::name('balances').' b ON b.account_id = a.id AND b.party_type = ? AND b.party_id = CONCAT(w.seller_id)
                WHERE w.id > ? AND w.withdrawn + w.pending_withdraw > COALESCE(b.credit_total, 0) + ?',
            bindings: [LedgerAccount::PAYABLE_TO_VENDORS, LedgerAccount::PARTY_SELLER, $this->registry->baseline('seller_wallets'), self::AMOUNT_TOLERANCE],
        );
    }

    private function countUnbalancedJournals(int $journals): int
    {
        return $this->count(
            sql: 'SELECT COUNT(*) FROM (SELECT journal_id FROM '.Table::name('entries').' WHERE journal_id > ? GROUP BY journal_id HAVING SUM(debit) <> SUM(credit)) unbalanced',
            bindings: [$journals],
        );
    }

    private function countUnjournaledOrders(int $journals): int
    {
        $settledOnDelivery = $this->quote(values: [OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY, OrderService::PAYMENT_METHOD_OFFLINE]);
        $delivered = $this->quote(values: OrderService::STATUS_DELIVERED);
        $lastJournaledOrderId = $this->count(
            sql: 'SELECT COALESCE(MAX(CAST(source_id AS UNSIGNED)), 0) FROM '.Table::name('journals').' WHERE source_type = ? AND id > ?',
            bindings: [LedgerReportService::OWNER_SOURCE_ORDER, $journals],
        );

        return $this->count(
            sql: 'SELECT COUNT(*) FROM orders o
                LEFT JOIN '.Table::name('journals')." j ON j.source_type = ? AND j.source_id = CONCAT(o.id)
                WHERE o.id > ? AND o.id <= ? AND j.id IS NULL
                    AND (o.order_status = {$delivered} OR (o.payment_status = ? AND o.payment_method NOT IN ({$settledOnDelivery})))",
            bindings: [LedgerReportService::OWNER_SOURCE_ORDER, $this->registry->baseline('orders'), $lastJournaledOrderId, OrderService::PAYMENT_STATUS_PAID],
        );
    }

    private function countTimelineViolations(): array
    {
        $seller = $this->quote(values: OrderTransactionService::SELLER_IS_SELLER);

        return [
            'Orders placed before their vendor joined' => $this->count(
                sql: "SELECT COUNT(*) FROM orders o FORCE INDEX (PRIMARY) JOIN sellers s ON s.id = o.seller_id WHERE o.id > ? AND o.seller_is = {$seller} AND o.created_at < s.created_at",
                bindings: [$this->registry->baseline('orders')],
            ),
            'Status history rows before their order' => $this->count(
                sql: 'SELECT COUNT(*) FROM order_status_histories h JOIN orders o ON o.id = h.order_id WHERE h.id > ? AND h.created_at < o.created_at',
                bindings: [$this->registry->baseline('order_status_histories')],
            ),
            'Wishlist rows before the customer joined' => $this->count(
                sql: 'SELECT COUNT(*) FROM wishlists w JOIN users u ON u.id = w.customer_id WHERE w.id > ? AND w.created_at < u.created_at',
                bindings: [$this->registry->baseline('wishlists')],
            ),
            'Shop follows before the customer joined' => $this->count(
                sql: 'SELECT COUNT(*) FROM shop_followers f JOIN users u ON u.id = f.user_id WHERE f.id > ? AND f.created_at < u.created_at',
                bindings: [$this->registry->baseline('shop_followers')],
            ),
            'Chat messages before the customer joined' => $this->count(
                sql: 'SELECT COUNT(*) FROM chattings c JOIN users u ON u.id = c.user_id WHERE c.id > ? AND c.created_at < u.created_at',
                bindings: [$this->registry->baseline('chattings')],
            ),
            'Auction bids outside the auction window or in the future' => $this->count(
                sql: 'SELECT COUNT(*) FROM auction_bids b JOIN auction_products a ON a.id = b.auction_product_id
                    WHERE b.id > ? AND (COALESCE(b.bid_time, b.created_at) < a.start_time OR COALESCE(b.bid_time, b.created_at) > a.end_time OR COALESCE(b.bid_time, b.created_at) > NOW())',
                bindings: [$this->registry->baseline('auction_bids')],
            ),
        ];
    }

    private function count(string $sql, array $bindings): int
    {
        return (int) array_values((array) $this->registry->connection()->selectOne($sql, $bindings))[0];
    }

    private function countEach(array $names, string $sql, array $bindings): array
    {
        $counts = array_values((array) $this->registry->connection()->selectOne($sql, $bindings));

        return array_combine($names, array_map(static fn (mixed $count): int => (int) $count, $counts));
    }

    private function quote(string|array $values): string
    {
        $pdo = $this->registry->connection()->getPdo();

        return implode(', ', array_map(static fn (string $value): string => $pdo->quote($value), (array) $values));
    }
}
