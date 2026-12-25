<?php

namespace Database\Seeders\LoadTest\Scenario\Builders;

use App\Enums\BusinessModule;
use App\Enums\OrderActor;
use App\Enums\UserType;
use App\Services\New\CouponService;
use App\Services\New\LoyaltyPointTransactionService;
use App\Services\New\OrderEditService;
use App\Services\New\OrderService;
use App\Services\New\OrderTransactionService;
use App\Services\New\ProductService;
use App\Services\New\RefundRequestService;
use Database\Seeders\LoadTest\Scenario\ImagePool;
use Database\Seeders\LoadTest\Scenario\Registry;
use Database\Seeders\LoadTest\Scenario\Vocabulary;
use Database\Seeders\LoadTest\Scenario\ZipfSampler;
use Illuminate\Support\Str;
use RuntimeException;

class OrderBuilder extends Builder
{
    public const STATUS_PENDING = OrderService::STATUS_PENDING;

    public const STATUS_CONFIRMED = OrderService::STATUS_CONFIRMED;

    public const STATUS_PROCESSING = OrderService::STATUS_PROCESSING;

    public const STATUS_OUT_FOR_DELIVERY = OrderService::STATUS_OUT_FOR_DELIVERY;

    public const STATUS_DELIVERED = OrderService::STATUS_DELIVERED;

    public const STATUS_RETURNED = OrderService::STATUS_RETURNED;

    public const STATUS_FAILED = OrderService::STATUS_FAILED;

    public const STATUS_CANCELED = OrderService::STATUS_CANCELED;

    private const FORWARD_PATH = [self::STATUS_PENDING, self::STATUS_CONFIRMED, self::STATUS_PROCESSING, self::STATUS_OUT_FOR_DELIVERY, self::STATUS_DELIVERED];

    private const CLOSED_STATUSES = ProductService::STOCK_RESTORING_ORDER_STATUSES;

    private const RECENT_STATUS_WEIGHTS = [self::STATUS_PENDING => 40, self::STATUS_CONFIRMED => 25, self::STATUS_PROCESSING => 20, self::STATUS_OUT_FOR_DELIVERY => 10, self::STATUS_CANCELED => 5];

    private const WEEK_OLD_STATUS_WEIGHTS = [self::STATUS_PROCESSING => 10, self::STATUS_OUT_FOR_DELIVERY => 15, self::STATUS_DELIVERED => 60, self::STATUS_CANCELED => 10, self::STATUS_FAILED => 5];

    private const SETTLED_STATUS_WEIGHTS = [self::STATUS_DELIVERED => 76, self::STATUS_CANCELED => 11, self::STATUS_RETURNED => 6, self::STATUS_FAILED => 4, self::STATUS_PENDING => 3];

    private const RETAIL_PAYMENT_WEIGHTS = [OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY => 42, 'ssl_commerz' => 16, 'stripe' => 11, 'paypal' => 8, 'razor_pay' => 7, OrderService::PAYMENT_METHOD_WALLET => 9, OrderService::PAYMENT_METHOD_OFFLINE => 7];

    private const WHOLESALE_PAYMENT_WEIGHTS = [OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY => 30, OrderService::PAYMENT_METHOD_OFFLINE => 25, 'ssl_commerz' => 20, 'stripe' => 15, OrderService::PAYMENT_METHOD_WALLET => 10];

    private const DIGITAL_PAYMENT_METHODS = ['ssl_commerz', 'stripe', 'paypal', 'razor_pay'];

    private const SETTLED_ON_DELIVERY_PAYMENT_METHODS = [OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY, OrderService::PAYMENT_METHOD_OFFLINE];

    private const POS_PAYMENT_METHOD = 'cash';

    private const DISCOUNT_TYPE_COUPON = 'coupon_discount';

    private const SHIPPING_RESPONSIBILITY_SETTINGS = [BusinessModule::RETAIL => 'shipping_method', BusinessModule::WHOLESALE => 'wholesale_shipping_method'];

    private const DEFAULT_COMMISSION_SETTINGS = [BusinessModule::RETAIL => 'sales_commission', BusinessModule::WHOLESALE => 'wholesale_commission'];

    private const VENDOR_WISE_COMMISSION_SETTINGS = [BusinessModule::WHOLESALE => 'wholesale_vendor_wise_commission_status'];

    private const LOYALTY_SETTING_KEYS = ['loyalty_point_status', 'loyalty_point_exchange_rate', 'loyalty_point_item_purchase_point', 'loyalty_point_minimum_point', 'loyalty_point_each_order_status', 'loyalty_point_for_each_order'];

    private const TAX_TYPE_ORDER_WISE = 'order_wise';

    private const TAX_MODEL_INCLUDE = 'include';

    private const TAX_MODEL_EXCLUDE = 'exclude';

    private const TAX_ON_BASIC = 'basic';

    private const TAX_ON_DELIVERY_CHARGE = 'tax_on_delivery_charge';

    private const TAX_PAYER_VENDOR = 'vendor';

    private const TAX_ORDER_TYPE = 'order';

    private const TAX_FOR_ORDERS = 'tax_for_orders';

    private const REWARD_TYPE_COUPON = 'coupon';

    private const REWARD_TYPE_LOYALTY_POINT = 'loyalty_point';

    private const COUPON_BEARER_ADMIN = 'admin';

    private const PLATFORM_COUPON_BEARERS = [CouponService::BEARER_INHOUSE, self::COUPON_BEARER_ADMIN];

    private const REFUND_FLAGS = [RefundRequestService::STATUS_PENDING => 1, RefundRequestService::STATUS_APPROVED => 2, RefundRequestService::STATUS_REJECTED => 3, RefundRequestService::STATUS_REFUNDED => 4];

    private const REFUND_STATUS_WEIGHTS = [RefundRequestService::STATUS_PENDING => 30, RefundRequestService::STATUS_APPROVED => 20, RefundRequestService::STATUS_REJECTED => 25, RefundRequestService::STATUS_REFUNDED => 25];

    private const LINE_COUNT_WEIGHTS = [1 => 40, 2 => 28, 3 => 17, 4 => 10, 5 => 5];

    private const RETAIL_QUANTITY_WEIGHTS = [1 => 70, 2 => 20, 3 => 7, 4 => 3];

    private const MULTI_VENDOR_SHARE = 0.25;

    private const GUEST_SHARE = 0.08;

    private const POS_SHARE = 0.04;

    private const COUPON_SHARE = 0.12;

    private const COUPON_PICK_ATTEMPTS = 3;

    private const LEAD_PRODUCT_PICK_ATTEMPTS = 8;

    private const THIRD_PARTY_DELIVERY_SHARE = 0.18;

    private const THIRD_PARTY_DELIVERY_SERVICES = ['Pathao (Bangladesh)', 'RedX (Bangladesh)', 'Steadfast Courier'];

    private const SHIPPED_STATUSES = [self::STATUS_OUT_FOR_DELIVERY, self::STATUS_DELIVERED, self::STATUS_FAILED, self::STATUS_RETURNED];

    private const FREE_SHIPPING_SHARE = 0.3;

    private const REFUND_SHARE = 0.03;

    private const DELIVERY_TRACE_SHARE = 0.2;

    private const LOYALTY_SHARE = 0.5;

    private const DELIVERY_PROOF_SHARE = 0.3;

    private const EDITED_ORDER_SHARE = 0.02;

    private const DELIVERY_MAN_NOTIFICATION_RESCHEDULE_SHARE = 0.3;

    private const ROWS_PER_ORDER = 21;

    private const DELETE_CHUNK = 10000;

    private const TABLES_BUILT_FROM_ORDERS = ['reviews', 'chattings', 'withdraw_requests', 'vendor_cash_collections', 'courier_shipments', 'ledger_journals'];

    private const USER_CHUNK = 10000;

    private const PRODUCT_CHUNK = 5000;

    private array $productPools = [];

    private array $customerSampler = [];

    private array $marketplaceRules = [];

    private ?array $loyaltyRules = null;

    private array $deliveryFleets = [];

    private array $sellerTerms = [];

    private array $couponIndex = [];

    private array $orderedCustomers = [];

    private array $firstOrderFloors = [];

    private array $couponUses = [];

    public function name(): string
    {
        return 'orders';
    }

    public function primaryTable(): string
    {
        return 'orders';
    }

    public function tables(): array
    {
        return ['orders', 'order_details', 'order_details_rewards', 'order_status_histories', 'order_transactions', 'order_taxes', 'order_edit_histories', 'refund_requests', 'refund_statuses', 'delivery_histories', 'order_expected_delivery_histories', 'order_delivery_verifications', 'deliveryman_notifications', 'offline_payments', 'loyalty_point_transactions'];
    }

    public function plannedRowCount(): int
    {
        return ($this->volume->count('retail_orders') + $this->volume->count('wholesale_orders')) * self::ROWS_PER_ORDER;
    }

    public function isComplete(): bool
    {
        $generatedOrders = $this->registry->generatedCount('orders');

        return $generatedOrders > 0 && $generatedOrders >= $this->plannedOrderCount() && ! $this->hasUnsettledStock();
    }

    public function build(): void
    {
        if ($this->registry->generatedCount('orders') < $this->plannedOrderCount()) {
            $this->ensureNothingIsBuiltFromOrders();
            $this->deleteRowsAboveBaseline();
            $this->buildOrders();
        }

        $this->alignCustomerJoinDates();
        $this->settleLoyaltyBalances();
        $this->reduceSoldStock();
    }

    private function plannedOrderCount(): int
    {
        $planned = 0;

        foreach ([BusinessModule::RETAIL => 'retail_orders', BusinessModule::WHOLESALE => 'wholesale_orders'] as $businessModule => $volumeKey) {
            $planned += $this->registry->hasSellableProducts(businessModule: $businessModule) ? $this->volume->count($volumeKey) : 0;
        }

        return $this->registry->hasGeneratedRows(table: 'users') ? $planned : 0;
    }

    private function ensureNothingIsBuiltFromOrders(): void
    {
        $builtTables = array_values(array_filter(self::TABLES_BUILT_FROM_ORDERS, fn (string $table): bool => $this->registry->hasGeneratedRows(table: $table)));

        if ($builtTables !== []) {
            throw new RuntimeException('Orders are incomplete, but '.implode(', ', $builtTables).' already hold rows built from them; rebuilding would reuse their order ids. Run `php artisan loadtest:scenario --purge --force` first, then generate again.');
        }
    }

    private function hasUnsettledStock(): bool
    {
        $closedStatuses = $this->quotedClosedStatuses();

        return $this->connection()->selectOne(
            "SELECT d.id FROM order_details d JOIN orders o ON o.id = d.order_id WHERE d.id > ? AND d.is_stock_decreased = 0 AND o.order_status NOT IN ({$closedStatuses}) LIMIT 1",
            [$this->registry->baseline('order_details')],
        ) !== null;
    }

    private function deleteRowsAboveBaseline(): void
    {
        foreach ($this->tables() as $table) {
            $baseline = $this->registry->baseline($table);

            do {
                $deleted = $this->connection()->table($table)->where('id', '>', $baseline)->orderBy('id')->limit(self::DELETE_CHUNK)->delete();
            } while ($deleted > 0);
        }
    }

    private function buildOrders(): void
    {
        $this->loadMarketplaceRules();
        $customerIds = $this->registry->customerIds();
        shuffle($customerIds);
        $this->customerSampler = ['ids' => $customerIds, 'zipf' => ZipfSampler::forBuyers(random: $this->random, size: count($customerIds))];

        $this->buildModuleOrders(businessModule: BusinessModule::RETAIL, orderCount: $this->volume->count('retail_orders'));
        $this->buildModuleOrders(businessModule: BusinessModule::WHOLESALE, orderCount: $this->volume->count('wholesale_orders'));
        $this->writer->flushAll();
        $this->customerSampler = [];
        $this->sellerTerms = [];
    }

    private function loadMarketplaceRules(): void
    {
        foreach ([BusinessModule::RETAIL, BusinessModule::WHOLESALE] as $businessModule) {
            $vendorWiseSetting = self::VENDOR_WISE_COMMISSION_SETTINGS[$businessModule] ?? null;

            $this->marketplaceRules[$businessModule] = [
                'shipping_responsibility' => $this->registry->businessSetting(type: self::SHIPPING_RESPONSIBILITY_SETTINGS[$businessModule]) ?? OrderService::SHIPPING_RESPONSIBILITY_INHOUSE,
                'default_commission' => (float) ($this->registry->businessSetting(type: self::DEFAULT_COMMISSION_SETTINGS[$businessModule]) ?? 0),
                'is_vendor_wise_commission' => $vendorWiseSetting === null || (int) $this->registry->businessSetting(type: $vendorWiseSetting) === 1,
                'tax_setup' => $this->registry->orderTaxSetup(businessModule: $businessModule),
            ];
        }

        $this->loyaltyRules = $this->loadLoyaltyRules();
        $this->sellerTerms = $this->registry->sellerOrderTerms();
    }

    private function loadLoyaltyRules(): ?array
    {
        $settings = [];

        foreach (self::LOYALTY_SETTING_KEYS as $key) {
            $settings[$key] = $this->registry->businessSetting(type: $key);
        }

        $status = (int) $settings['loyalty_point_status'];
        $isEarnedPerOrder = $status === 1 && (int) ($settings['loyalty_point_for_each_order'] ?? $status) === 1;
        $purchasePoint = (float) $settings['loyalty_point_item_purchase_point'];

        return $isEarnedPerOrder && $purchasePoint > 0 ? ['purchase_point' => $purchasePoint, 'settings' => $settings] : null;
    }

    private function buildModuleOrders(string $businessModule, int $orderCount): void
    {
        $pool = $this->productPool($businessModule);

        if ($pool['products'] === [] || $this->customerSampler['ids'] === []) {
            return;
        }

        $this->couponIndex = $this->indexCoupons(businessModule: $businessModule);
        $this->orderedCustomers = [];
        $this->firstOrderFloors = [];
        $this->couponUses = [];
        $created = 0;

        while ($created < $orderCount) {
            $vendorCount = $this->random->chance(self::MULTI_VENDOR_SHARE) ? $this->random->int(2, 3) : 1;
            $created += $this->buildCheckout(businessModule: $businessModule, pool: $pool, vendorCount: min($vendorCount, $orderCount - $created));
        }

        unset($this->productPools[$businessModule]);
        $this->couponIndex = [];
        $this->orderedCustomers = [];
        $this->firstOrderFloors = [];
        $this->couponUses = [];
    }

    private function indexCoupons(string $businessModule): array
    {
        $index = ['all' => [], 'admin' => [], 'seller' => [], 'first_order' => []];

        foreach ($this->registry->activeCoupons(businessModule: $businessModule) as $coupon) {
            match (true) {
                $coupon['coupon_type'] === CouponService::TYPE_FIRST_ORDER => $index['first_order'][] = $coupon,
                $coupon['seller_id'] === CouponService::VENDOR_ALL => $index['all'][] = $coupon,
                $coupon['seller_id'] === null => $index['admin'][] = $coupon,
                default => $index['seller'][$coupon['seller_id']][] = $coupon,
            };
        }

        return $index;
    }

    private function buildCheckout(string $businessModule, array $pool, int $vendorCount): int
    {
        $buyer = $this->pickBuyer(businessModule: $businessModule);
        $isPos = $businessModule === BusinessModule::RETAIL && ! $buyer['is_guest'] && $this->random->chance(self::POS_SHARE);
        $checkout = [
            'business_module' => $businessModule,
            'buyer' => $isPos ? $this->walkInBuyer() : $buyer,
            'is_pos' => $isPos,
            'payment_method' => $this->pickPaymentMethod(businessModule: $businessModule, buyer: $buyer, isPos: $isPos),
            'is_coupon_offered' => ! $isPos && ! $buyer['is_guest'] && $this->random->chance(self::COUPON_SHARE),
            'placed_at' => $this->pickPlacedAt(buyer: $buyer),
        ];
        $usedOwners = [];

        for ($vendor = 0; $vendor < $vendorCount; $vendor++) {
            $leadProduct = $this->pickLeadProduct(pool: $pool, placedAt: $checkout['placed_at'], usedOwners: $usedOwners);

            if ($leadProduct === null && $vendor > 0) {
                continue;
            }

            if ($leadProduct === null) {
                $leadProduct = $pool['products'][$pool['zipf']->sample()];
                $checkout['placed_at'] = $this->timeline->momentAfter(max($this->getOrderableFrom(product: $leadProduct), $this->getOrderFloor(buyer: $buyer)));
            }

            $checkout['order_group_id'] ??= $this->generateOrderGroupId(placedAt: $checkout['placed_at']);
            $usedOwners[$this->ownerKey($leadProduct)] = true;
            $lines = $this->pickLines(pool: $pool, leadProduct: $leadProduct, placedAt: $checkout['placed_at']);
            $this->buildOrder(checkout: $checkout, lines: $lines);
            $checkout['is_coupon_offered'] = false;
        }

        if ($this->isRegisteredBuyer(buyer: $checkout['buyer'])) {
            $this->orderedCustomers[$checkout['buyer']['id']] = true;
        }

        return count($usedOwners);
    }

    private function pickPlacedAt(array $buyer): int
    {
        $floor = $this->getOrderFloor(buyer: $buyer);

        return $floor > 0 ? $this->timeline->momentAfter($floor) : $this->timeline->moment();
    }

    private function pickLeadProduct(array $pool, int $placedAt, array $usedOwners): ?array
    {
        for ($attempt = 0; $attempt < self::LEAD_PRODUCT_PICK_ATTEMPTS; $attempt++) {
            $product = $pool['products'][$pool['zipf']->sample()];

            if (! isset($usedOwners[$this->ownerKey($product)]) && $this->getOrderableFrom(product: $product) <= $placedAt) {
                return $product;
            }
        }

        return null;
    }

    private function pickBuyer(string $businessModule): array
    {
        if ($businessModule === BusinessModule::RETAIL && $this->registry->guestIds() !== [] && $this->random->chance(self::GUEST_SHARE)) {
            return ['id' => $this->random->pick($this->registry->guestIds()), 'is_guest' => true];
        }

        return ['id' => $this->customerSampler['ids'][$this->customerSampler['zipf']->sample()], 'is_guest' => false];
    }

    private function walkInBuyer(): array
    {
        return ['id' => 0, 'is_guest' => false];
    }

    private function isRegisteredBuyer(array $buyer): bool
    {
        return ! $buyer['is_guest'] && $buyer['id'] !== 0;
    }

    private function pickPaymentMethod(string $businessModule, array $buyer, bool $isPos): string
    {
        if ($isPos) {
            return self::POS_PAYMENT_METHOD;
        }

        $paymentMethod = (string) $this->random->weighted($businessModule === BusinessModule::WHOLESALE ? self::WHOLESALE_PAYMENT_WEIGHTS : self::RETAIL_PAYMENT_WEIGHTS);

        return $buyer['is_guest'] && $paymentMethod === OrderService::PAYMENT_METHOD_WALLET ? OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY : $paymentMethod;
    }

    private function getOrderableFrom(array $product): int
    {
        $sellerJoinedAt = $product['added_by'] === ProductService::ADDED_BY_ADMIN ? 0 : ($this->sellerTerms[$product['user_id']]['joined_at'] ?? 0);

        return max($product['created_at'], $sellerJoinedAt);
    }

    private function getOrderFloor(array $buyer): int
    {
        return isset($this->firstOrderFloors[$buyer['id']]) && $this->isRegisteredBuyer(buyer: $buyer) ? $this->firstOrderFloors[$buyer['id']] + 1 : 0;
    }

    private function generateOrderGroupId(int $placedAt): string
    {
        return $this->random->int(1000, 9999).'-'.$this->random->token(5).'-'.$placedAt;
    }

    private function productPool(string $businessModule): array
    {
        if (isset($this->productPools[$businessModule])) {
            return $this->productPools[$businessModule];
        }

        $products = $this->registry->sellableProducts($businessModule);
        $this->registry->forgetSellableProducts($businessModule);
        shuffle($products);
        $byOwner = [];

        foreach ($products as $rank => $product) {
            $byOwner[$this->ownerKey($product)][] = $rank;
        }

        return $this->productPools[$businessModule] = [
            'products' => $products,
            'by_owner' => $byOwner,
            'zipf' => $this->random->zipf(max(count($products), 1), 1.0),
            'tiers' => $businessModule === BusinessModule::WHOLESALE ? $this->registry->wholesaleTiersByProduct() : [],
        ];
    }

    private function ownerKey(array $product): string
    {
        return $product['added_by'] === ProductService::ADDED_BY_ADMIN ? ProductService::ADDED_BY_ADMIN : ProductService::ADDED_BY_SELLER.$product['user_id'];
    }

    private function pickLines(array $pool, array $leadProduct, int $placedAt): array
    {
        $ownerRanks = $pool['by_owner'][$this->ownerKey($leadProduct)];
        $lineCount = min((int) $this->random->weighted(self::LINE_COUNT_WEIGHTS), count($ownerRanks));
        $lines = [$leadProduct['id'] => $this->priceLine(product: $leadProduct, tiers: $pool['tiers'])];
        $attempts = 0;

        while (count($lines) < $lineCount && $attempts++ < 10) {
            $product = $pool['products'][$ownerRanks[$this->random->skewedIndex(count($ownerRanks), 2.5)]];

            if ($product['created_at'] <= $placedAt && ! isset($lines[$product['id']])) {
                $lines[$product['id']] = $this->priceLine(product: $product, tiers: $pool['tiers']);
            }
        }

        return array_values($lines);
    }

    private function priceLine(array $product, array $tiers): array
    {
        $isWholesale = $product['business_module'] === BusinessModule::WHOLESALE;
        $quantity = $isWholesale ? $product['minimum_order_qty'] * $this->random->int(1, 6) : (int) $this->random->weighted(self::RETAIL_QUANTITY_WEIGHTS);
        $unitPrice = $product['unit_price'];

        foreach ($tiers[$product['id']] ?? [] as $tier) {
            if ($quantity >= $tier['min_qty'] && $quantity <= $tier['max_qty']) {
                $unitPrice = (float) $tier['unit_price'];
            }
        }

        $unitDiscount = $product['discount_type'] === 'percent' ? $unitPrice * $product['discount'] / 100 : min($product['discount'], $unitPrice);
        $unitPrice = $this->money($unitPrice);
        $lineDiscount = $this->money($unitDiscount * $quantity);

        return [
            'product' => $product,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'discount' => $lineDiscount,
            'goods' => $this->money($unitPrice * $quantity - $lineDiscount),
            'is_physical' => $product['product_type'] === ProductService::PRODUCT_TYPE_PHYSICAL,
            'variant' => $product['variants'] === [] ? null : $this->random->pick($product['variants']),
        ];
    }

    private function buildOrder(array $checkout, array $lines): void
    {
        $leadProduct = $lines[0]['product'];
        $isAdminSeller = $leadProduct['added_by'] === ProductService::ADDED_BY_ADMIN;
        $sellerId = $isAdminSeller ? Registry::ADMIN_SELLER_ID : $leadProduct['user_id'];
        $isPrepaid = $this->isPrepaid(paymentMethod: $checkout['payment_method']);
        $status = $this->pickStatus(isPos: $checkout['is_pos'], isPrepaid: $isPrepaid, placedAt: $checkout['placed_at']);
        $history = $this->statusPath(status: $status, placedAt: $checkout['placed_at'], isPos: $checkout['is_pos'], isPrepaid: $isPrepaid);
        $deliveredAt = $status === self::STATUS_DELIVERED ? end($history)['at'] : null;
        $isThirdPartyDelivery = ! $checkout['is_pos'] && in_array($status, self::SHIPPED_STATUSES, true) && $this->random->chance(self::THIRD_PARTY_DELIVERY_SHARE);

        $order = [
            ...$checkout,
            'id' => $this->writer->nextId('orders'),
            'seller_id' => $sellerId,
            'is_admin_seller' => $isAdminSeller,
            'shop_id' => $leadProduct['shop_id'],
            'status' => $status,
            'payment_status' => $this->paymentStatus(paymentMethod: $checkout['payment_method'], status: $status, history: $history),
            'history' => $history,
            'delivered_at' => $deliveredAt,
            'finished_at' => end($history)['at'],
            'delivery_man_id' => $checkout['is_pos'] || $isThirdPartyDelivery ? null : $this->assignDeliveryMan(status: $status, isAdminSeller: $isAdminSeller, sellerId: $sellerId, businessModule: $checkout['business_module'], placedAt: $checkout['placed_at']),
            'is_third_party_delivery' => $isThirdPartyDelivery,
            'earns_loyalty' => $this->loyaltyRules !== null && ! $checkout['is_pos'] && $this->isRegisteredBuyer(buyer: $checkout['buyer']) && $this->random->chance(self::LOYALTY_SHARE),
        ];
        $order['amounts'] = $this->orderAmounts(order: $order, lines: $lines);
        $address = $this->buyerAddress($order['buyer']);

        $this->writer->add('orders', $this->orderRow(order: $order, address: $address));

        $refundPlan = $this->planRefunds(order: $order, lineCount: count($lines));
        $lineIds = $this->buildLines(order: $order, lines: $lines, refundPlan: $refundPlan);
        $earnedPoints = $this->buildRewards(order: $order, lines: $lines, lineIds: $lineIds);
        $this->buildHistory(order: $order);
        $this->buildEditHistory(order: $order);
        $this->buildDeliveryManTrail(order: $order);
        $this->buildTransaction(order: $order);
        $this->buildTaxes(order: $order, lines: $lines);
        $this->buildRefunds(order: $order, lines: $lines, lineIds: $lineIds, refundPlan: $refundPlan);
        $this->buildDeliveryExtras(order: $order, address: $address);
        $this->buildLoyalty(order: $order, earnedPoints: $earnedPoints);
        $this->recordCouponUse(order: $order);
    }

    private function orderRow(array $order, ?array $address): array
    {
        $amounts = $order['amounts'];
        $taxSetup = $this->marketplaceRules[$order['business_module']]['tax_setup'];

        return [
            'id' => $order['id'],
            'business_module' => $order['business_module'],
            'customer_id' => $order['buyer']['id'],
            'is_guest' => $order['buyer']['is_guest'] ? 1 : 0,
            'customer_type' => OrderService::CUSTOMER_TYPE_CUSTOMER,
            'payment_status' => $order['payment_status'],
            'order_status' => $order['status'],
            'payment_method' => $order['payment_method'],
            'transaction_ref' => in_array($order['payment_method'], self::DIGITAL_PAYMENT_METHODS, true) ? strtoupper($this->random->token(12)) : null,
            'payment_by' => null,
            'payment_note' => null,
            'order_amount' => $amounts['order_amount'],
            'init_order_amount' => $amounts['order_amount'],
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'total_tax_amount' => $amounts['tax'],
            'tax_type' => $taxSetup['tax_type'] ?? self::TAX_TYPE_ORDER_WISE,
            'tax_model' => $this->orderTaxModel(businessModule: $order['business_module']),
            'paid_amount' => $order['payment_status'] === OrderService::PAYMENT_STATUS_PAID ? $amounts['order_amount'] : 0,
            'bring_change_amount' => 0,
            'bring_change_amount_currency' => null,
            'admin_commission' => $amounts['commission'],
            'is_pause' => '0',
            'cause' => $order['status'] === self::STATUS_CANCELED ? 'Customer changed mind' : null,
            'shipping_address' => $address['id'] ?? null,
            ...$this->timestamps($order['placed_at'], $order['finished_at']),
            'discount_amount' => $amounts['coupon_discount'],
            'discount_type' => $amounts['coupon'] === null ? null : self::DISCOUNT_TYPE_COUPON,
            'coupon_code' => $amounts['coupon']['code'] ?? null,
            'coupon_discount_bearer' => $amounts['coupon']['coupon_bearer'] ?? CouponService::BEARER_INHOUSE,
            'shipping_responsibility' => $this->marketplaceRules[$order['business_module']]['shipping_responsibility'],
            'shipping_method_id' => $order['is_pos'] ? 0 : $this->registry->shippingMethodId($order['business_module']),
            'shipping_cost' => $amounts['shipping_cost'],
            'is_shipping_free' => 0,
            'order_group_id' => $order['order_group_id'],
            'verification_code' => (string) $this->random->int(100000, 999999),
            'verification_status' => $order['status'] === self::STATUS_DELIVERED ? 1 : 0,
            'seller_id' => $order['seller_id'],
            'seller_is' => $this->sellerIs(order: $order),
            'shipping_address_data' => $address === null ? null : $this->json($address),
            'delivery_man_id' => $order['delivery_man_id'],
            'deliveryman_assigned_at' => $order['delivery_man_id'] === null ? null : $this->stamp($this->assignedAt(order: $order)),
            'deliveryman_charge' => $order['delivery_man_id'] === null ? 0 : $this->random->int(1, 5),
            'expected_delivery_date' => $order['delivery_man_id'] === null ? null : $this->timeline->formatDate($order['placed_at'] + $this->random->int(2, 6) * 86400),
            'order_note' => $this->random->chance(0.1) ? 'Please call before delivery.' : null,
            'billing_address' => $address['id'] ?? null,
            'billing_address_data' => $address === null ? null : $this->json($address),
            'order_type' => $order['is_pos'] ? OrderService::SOURCE_POS : OrderService::ORDER_TYPE_DEFAULT,
            'extra_discount' => 0,
            'extra_discount_type' => null,
            'refer_and_earn_discount' => 0,
            'free_delivery_bearer' => $order['is_admin_seller'] ? OrderTransactionService::SELLER_IS_ADMIN : null,
            'checked' => $this->timeline->ageInDays($order['placed_at']) > 2 ? 1 : 0,
            'shipping_type' => 'order_wise',
            'delivery_type' => $this->deliveryType(order: $order),
            'delivery_service_name' => $order['is_third_party_delivery'] ? $this->random->pick(self::THIRD_PARTY_DELIVERY_SERVICES) : null,
            'third_party_delivery_tracking_id' => $order['is_third_party_delivery'] ? strtoupper($this->random->token(12)) : null,
            'edited_status' => 0,
        ];
    }

    private function deliveryType(array $order): ?string
    {
        return match (true) {
            $order['is_third_party_delivery'] => OrderService::DELIVERY_TYPE_THIRD_PARTY,
            $order['delivery_man_id'] !== null => OrderService::DELIVERY_TYPE_SELF,
            default => null,
        };
    }

    private function sellerIs(array $order): string
    {
        return $order['is_admin_seller'] ? OrderTransactionService::SELLER_IS_ADMIN : OrderTransactionService::SELLER_IS_SELLER;
    }

    private function assignedAt(array $order): int
    {
        return $order['history'][min(1, count($order['history']) - 1)]['at'];
    }

    private function isPrepaid(string $paymentMethod): bool
    {
        return in_array($paymentMethod, [...self::DIGITAL_PAYMENT_METHODS, OrderService::PAYMENT_METHOD_WALLET, self::POS_PAYMENT_METHOD], true);
    }

    private function isSettledOnDelivery(string $paymentMethod): bool
    {
        return in_array($paymentMethod, self::SETTLED_ON_DELIVERY_PAYMENT_METHODS, true);
    }

    private function pickStatus(bool $isPos, bool $isPrepaid, int $placedAt): string
    {
        if ($isPos) {
            return self::STATUS_DELIVERED;
        }

        $age = $this->timeline->ageInDays($placedAt);
        $status = (string) $this->random->weighted(match (true) {
            $age < 2 => self::RECENT_STATUS_WEIGHTS,
            $age < 10 => self::WEEK_OLD_STATUS_WEIGHTS,
            default => self::SETTLED_STATUS_WEIGHTS,
        });

        return $isPrepaid && $status === self::STATUS_PENDING ? self::STATUS_CONFIRMED : $status;
    }

    private function statusPath(string $status, int $placedAt, bool $isPos, bool $isPrepaid): array
    {
        if ($isPos) {
            return [['status' => self::STATUS_DELIVERED, 'at' => $placedAt]];
        }

        $forwardPath = array_slice(self::FORWARD_PATH, $isPrepaid ? 1 : 0);
        $steps = match ($status) {
            self::STATUS_CANCELED => array_slice($forwardPath, 0, $this->random->int(1, 2)),
            self::STATUS_FAILED, self::STATUS_RETURNED => array_slice($forwardPath, 0, array_search(self::STATUS_OUT_FOR_DELIVERY, $forwardPath, true) + 1),
            default => array_slice($forwardPath, 0, array_search($status, $forwardPath, true) + 1),
        };

        if (in_array($status, self::CLOSED_STATUSES, true)) {
            $steps[] = $status;
        }

        $path = [];
        $at = $placedAt;

        foreach ($steps as $step) {
            $path[] = ['status' => $step, 'at' => $at];
            $at = $this->timeline->plusHours($at, 2, 30);
        }

        return $path;
    }

    private function paymentStatus(string $paymentMethod, string $status, array $history): string
    {
        $isPaid = match (true) {
            $this->isPrepaid(paymentMethod: $paymentMethod) => true,
            $paymentMethod === OrderService::PAYMENT_METHOD_OFFLINE => in_array(self::STATUS_CONFIRMED, array_column($history, 'status'), true),
            default => $status === self::STATUS_DELIVERED,
        };

        return $isPaid ? OrderService::PAYMENT_STATUS_PAID : OrderService::PAYMENT_STATUS_UNPAID;
    }

    private function assignDeliveryMan(string $status, bool $isAdminSeller, int $sellerId, string $businessModule, int $placedAt): ?int
    {
        if (in_array($status, [self::STATUS_PENDING, self::STATUS_CANCELED], true)) {
            return null;
        }

        $shipsOwnOrders = ! $isAdminSeller && $this->marketplaceRules[$businessModule]['shipping_responsibility'] === OrderService::SHIPPING_RESPONSIBILITY_SELLERWISE;
        $sellerRider = $shipsOwnOrders && $this->random->chance(0.7) ? $this->pickRiderJoinedBefore(ownerId: $sellerId, placedAt: $placedAt) : null;

        return $sellerRider ?? $this->pickRiderJoinedBefore(ownerId: Registry::ADMIN_DELIVERY_OWNER_ID, placedAt: $placedAt) ?? $this->pickEarliestRider(ownerId: Registry::ADMIN_DELIVERY_OWNER_ID);
    }

    private function pickRiderJoinedBefore(int $ownerId, int $placedAt): ?int
    {
        $fleet = $this->getDeliveryFleet(ownerId: $ownerId);
        $low = 0;
        $high = count($fleet['joined_at']);

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            $fleet['joined_at'][$middle] <= $placedAt ? $low = $middle + 1 : $high = $middle;
        }

        return $low === 0 ? null : $fleet['ids'][$this->random->int(0, $low - 1)];
    }

    private function pickEarliestRider(int $ownerId): ?int
    {
        return $this->getDeliveryFleet(ownerId: $ownerId)['ids'][0] ?? null;
    }

    private function getDeliveryFleet(int $ownerId): array
    {
        if (isset($this->deliveryFleets[$ownerId])) {
            return $this->deliveryFleets[$ownerId];
        }

        $joinTimes = $this->registry->deliveryManJoinTimes();
        $riders = array_map(static fn (int $id): array => ['id' => $id, 'joined_at' => $joinTimes[$id] ?? 0], $this->registry->deliveryMenByOwner()[$ownerId] ?? []);
        usort($riders, static fn (array $left, array $right): int => $left['joined_at'] <=> $right['joined_at']);

        return $this->deliveryFleets[$ownerId] = ['ids' => array_column($riders, 'id'), 'joined_at' => array_column($riders, 'joined_at')];
    }

    private function orderAmounts(array $order, array $lines): array
    {
        $subtotal = 0.0;
        $productDiscount = 0.0;
        $hasPhysicalLine = false;

        foreach ($lines as $line) {
            $subtotal += $line['unit_price'] * $line['quantity'];
            $productDiscount += $line['discount'];
            $hasPhysicalLine = $hasPhysicalLine || $line['is_physical'];
        }

        $goods = $this->money($subtotal - $productDiscount);
        $shippingCost = $order['is_pos'] || ! $hasPhysicalLine || $this->random->chance(self::FREE_SHIPPING_SHARE) ? 0.0 : (float) $this->random->int(1, $order['business_module'] === BusinessModule::WHOLESALE ? 60 : 10);
        $appliedCoupon = $order['is_coupon_offered'] ? $this->pickCoupon(order: $order, goods: $goods, shippingCost: $shippingCost) : null;
        $coupon = $appliedCoupon['coupon'] ?? null;
        $couponDiscount = $appliedCoupon['discount'] ?? 0.0;
        $isFreeDeliveryCoupon = ($coupon['coupon_type'] ?? null) === CouponService::TYPE_FREE_DELIVERY;
        $productCouponDiscount = $isFreeDeliveryCoupon ? 0.0 : $couponDiscount;
        $taxes = $this->orderTaxes(businessModule: $order['business_module'], lines: $lines, goods: $goods, productCouponDiscount: $productCouponDiscount, taxableShipping: $isFreeDeliveryCoupon ? $shippingCost - $couponDiscount : $shippingCost);
        $commission = $order['is_admin_seller'] ? 0.0 : $this->money(($goods - $productCouponDiscount) * $this->commissionRate(businessModule: $order['business_module'], sellerId: $order['seller_id']) / 100);

        return [
            'subtotal' => $this->money($subtotal),
            'goods' => $goods,
            'tax' => $taxes['total'],
            'line_taxes' => $taxes['lines'],
            'line_shipping_taxes' => $taxes['shipping'],
            'coupon' => $coupon,
            'coupon_discount' => $couponDiscount,
            'shipping_cost' => $shippingCost,
            'commission' => $commission,
            'order_amount' => $this->money($goods + $shippingCost - $couponDiscount + $taxes['total']),
            'seller_amount' => $this->sellerAmount(order: $order, goods: $goods, couponDiscount: $couponDiscount, coupon: $coupon, commission: $commission, tax: $taxes['total'], shippingCost: $shippingCost),
        ];
    }

    private function sellerAmount(array $order, float $goods, float $couponDiscount, ?array $coupon, float $commission, float $tax, float $shippingCost): float
    {
        $isVendorOrder = ! $order['is_admin_seller'];
        $couponReimbursement = $isVendorOrder && $coupon !== null && $couponDiscount > 0 && $coupon['coupon_bearer'] === CouponService::BEARER_INHOUSE ? $couponDiscount : 0.0;
        $vendorShippingShare = $isVendorOrder && $this->marketplaceRules[$order['business_module']]['shipping_responsibility'] === OrderService::SHIPPING_RESPONSIBILITY_SELLERWISE ? $shippingCost : 0.0;

        return $this->money($goods - $couponDiscount - $commission + $tax + $couponReimbursement + $vendorShippingShare);
    }

    private function commissionRate(string $businessModule, int $sellerId): float
    {
        $rules = $this->marketplaceRules[$businessModule];
        $sellerRate = $this->sellerTerms[$sellerId][$businessModule === BusinessModule::WHOLESALE ? 'wholesale_commission' : 'commission'] ?? null;

        return $sellerRate !== null && $rules['is_vendor_wise_commission'] ? $sellerRate : $rules['default_commission'];
    }

    private function orderTaxes(string $businessModule, array $lines, float $goods, float $productCouponDiscount, float $taxableShipping): array
    {
        $setup = $this->marketplaceRules[$businessModule]['tax_setup'];
        $isTaxed = $setup !== null && ! $setup['is_included'] && $setup['tax_type'] === self::TAX_TYPE_ORDER_WISE;
        $productRate = $isTaxed ? array_sum(array_column($setup['product_taxes'], 'tax_rate')) : 0.0;
        $shippingRate = $isTaxed ? array_sum(array_column($setup['shipping_taxes'], 'tax_rate')) : 0.0;
        $physicalGoods = array_sum(array_map(static fn (array $line): float => $line['is_physical'] ? $line['goods'] : 0.0, $lines));
        $taxes = ['lines' => [], 'shipping' => [], 'total' => 0.0];

        foreach ($lines as $index => $line) {
            $couponShare = $goods > 0 ? $productCouponDiscount * $line['goods'] / $goods : 0.0;
            $taxes['lines'][$index] = $this->money(($line['goods'] - $couponShare) * $productRate / 100);
            $taxes['shipping'][$index] = $line['is_physical'] && $physicalGoods > 0 && $taxableShipping > 0 ? $this->money($taxableShipping * $line['goods'] / $physicalGoods * $shippingRate / 100) : 0.0;
            $taxes['total'] += $taxes['lines'][$index] + $taxes['shipping'][$index];
        }

        $taxes['total'] = $this->money($taxes['total']);

        return $taxes;
    }

    private function orderTaxModel(string $businessModule): string
    {
        return ($this->marketplaceRules[$businessModule]['tax_setup']['is_included'] ?? false) ? self::TAX_MODEL_INCLUDE : self::TAX_MODEL_EXCLUDE;
    }

    private function pickCoupon(array $order, float $goods, float $shippingCost): ?array
    {
        $customerId = $order['buyer']['id'];
        $isFirstOrder = ! isset($this->orderedCustomers[$customerId]);

        for ($attempt = 0; $attempt < self::COUPON_PICK_ATTEMPTS; $attempt++) {
            $coupon = $this->sampleCoupon(isAdminSeller: $order['is_admin_seller'], sellerId: $order['seller_id'], isFirstOrder: $isFirstOrder);

            if ($coupon === null) {
                return null;
            }

            $discount = $this->couponDiscount(coupon: $coupon, customerId: $customerId, goods: $goods, shippingCost: $shippingCost, placedAt: $order['placed_at']);

            if ($discount > 0) {
                return ['coupon' => $coupon, 'discount' => $discount];
            }
        }

        return null;
    }

    private function sampleCoupon(bool $isAdminSeller, int $sellerId, bool $isFirstOrder): ?array
    {
        $pools = [
            $this->couponIndex['all'],
            $isAdminSeller ? $this->couponIndex['admin'] : ($this->couponIndex['seller'][$sellerId] ?? []),
            $isFirstOrder ? $this->couponIndex['first_order'] : [],
        ];
        $total = count($pools[0]) + count($pools[1]) + count($pools[2]);

        if ($total === 0) {
            return null;
        }

        $position = $this->random->int(0, $total - 1);

        foreach ($pools as $pool) {
            if ($position < count($pool)) {
                return $pool[$position];
            }

            $position -= count($pool);
        }

        return null;
    }

    private function couponDiscount(array $coupon, int $customerId, float $goods, float $shippingCost, int $placedAt): float
    {
        $placedOn = $this->timeline->formatDate($placedAt);
        $isFirstOrderCoupon = $coupon['coupon_type'] === CouponService::TYPE_FIRST_ORDER;
        $isUsable = $placedOn >= $coupon['start_date'] && $placedOn <= $coupon['expire_date']
            && ($coupon['customer_id'] === CouponService::CUSTOMER_ALL || $coupon['customer_id'] === $customerId)
            && ($isFirstOrderCoupon || $coupon['limit'] > ($this->couponUses[$customerId.':'.$coupon['id']] ?? 0))
            && $goods > 0 && $coupon['min_purchase'] <= $goods;

        if (! $isUsable) {
            return 0.0;
        }

        if ($coupon['coupon_type'] === CouponService::TYPE_FREE_DELIVERY) {
            return $shippingCost;
        }

        if ($coupon['discount'] > $goods) {
            return 0.0;
        }

        return $this->money($coupon['discount_type'] === CouponService::DISCOUNT_TYPE_PERCENTAGE ? min($goods * $coupon['discount'] / 100, $coupon['max_discount']) : $coupon['discount']);
    }

    private function recordCouponUse(array $order): void
    {
        $coupon = $order['amounts']['coupon'];

        if ($coupon === null) {
            return;
        }

        $customerId = $order['buyer']['id'];
        $usageKey = $customerId.':'.$coupon['id'];
        $this->couponUses[$usageKey] = ($this->couponUses[$usageKey] ?? 0) + 1;

        if ($coupon['coupon_type'] === CouponService::TYPE_FIRST_ORDER) {
            $this->firstOrderFloors[$customerId] = $order['placed_at'];
        }
    }

    private function buyerAddress(array $buyer): ?array
    {
        if (! $this->isRegisteredBuyer(buyer: $buyer)) {
            return null;
        }

        $addresses = $this->registry->addressesByCustomer()[$buyer['id']] ?? [];

        return $addresses === [] ? null : $this->random->pick($addresses);
    }

    private function buildLines(array $order, array $lines, array $refundPlan): array
    {
        $lineIds = [];
        $isPaid = $order['status'] === self::STATUS_DELIVERED;
        $deliveryStatus = in_array($order['status'], [self::STATUS_DELIVERED, ...self::CLOSED_STATUSES], true) ? $order['status'] : self::STATUS_PENDING;
        $taxModel = $this->orderTaxModel(businessModule: $order['business_module']);

        foreach ($lines as $index => $line) {
            $refund = $refundPlan[$index] ?? null;
            $product = $line['product'];
            $lineIds[] = $this->writer->add('order_details', [
                'order_id' => $order['id'],
                'product_id' => $product['id'],
                'seller_id' => $order['seller_id'],
                'campaign_id' => null,
                'promotion_type' => null,
                'promotion_id' => null,
                'promotion_title' => null,
                'promotion_discount_type' => null,
                'deal_type' => null,
                'deal_id' => null,
                'deal_title' => null,
                'digital_file_after_sell' => null,
                'product_details' => $this->json($this->productSnapshot($product)),
                'qty' => $line['quantity'],
                'price' => $line['unit_price'],
                'tax' => $order['amounts']['line_taxes'][$index],
                'discount' => $line['discount'],
                'tax_model' => $taxModel,
                'delivery_status' => $deliveryStatus,
                'payment_status' => $isPaid ? OrderService::PAYMENT_STATUS_PAID : OrderService::PAYMENT_STATUS_UNPAID,
                ...$this->timestamps($order['placed_at'], $order['finished_at']),
                'shipping_method_id' => null,
                'variant' => $line['variant'],
                'variation' => '[]',
                'discount_type' => 'discount_on_product',
                'is_stock_decreased' => 0,
                'refund_request' => $refund === null ? 0 : self::REFUND_FLAGS[$refund['status']],
                'refund_started_at' => $order['delivered_at'] === null ? null : $this->stamp($order['delivered_at']),
            ]);
        }

        return $lineIds;
    }

    private function productSnapshot(array $product): array
    {
        return [
            'id' => $product['id'],
            'business_module' => $product['business_module'],
            'added_by' => $product['added_by'],
            'user_id' => $product['user_id'],
            'shop_id' => $product['shop_id'],
            'name' => $product['name'],
            'slug' => $product['slug'],
            'product_type' => $product['product_type'],
            'category_id' => (int) $product['category_id'],
            'brand_id' => $product['brand_id'] === null ? null : (int) $product['brand_id'],
            'unit' => $product['unit'],
            'thumbnail' => $product['thumbnail'],
            'thumbnail_storage_type' => self::STORAGE_PUBLIC,
            'unit_price' => $product['unit_price'],
            'tax' => $product['tax'],
            'tax_type' => 'percent',
            'tax_model' => $product['tax_model'],
            'discount' => $product['discount'],
            'discount_type' => $product['discount_type'],
            'minimum_order_qty' => $product['minimum_order_qty'],
            'status' => 1,
        ];
    }

    private function buildHistory(array $order): void
    {
        $vendorActor = [$order['is_admin_seller'] ? UserType::ADMIN : UserType::SELLER, $order['seller_id']];
        $carrierActor = $order['delivery_man_id'] === null ? $vendorActor : [UserType::DELIVERY_MAN, $order['delivery_man_id']];

        foreach ($order['history'] as $position => $step) {
            [$userType, $userId] = match (true) {
                $position === 0 && ! $order['is_pos'] => [UserType::CUSTOMER, $order['buyer']['id']],
                in_array($step['status'], [self::STATUS_OUT_FOR_DELIVERY, self::STATUS_DELIVERED, self::STATUS_FAILED, self::STATUS_RETURNED], true) => $carrierActor,
                default => $vendorActor,
            };

            $this->writer->add('order_status_histories', [
                'order_id' => $order['id'],
                'user_id' => $userId,
                'user_type' => $userType,
                'status' => $step['status'],
                'cause' => null,
                ...$this->timestamps($step['at']),
            ]);
        }
    }

    private function buildTransaction(array $order): void
    {
        if ($order['is_pos']) {
            return;
        }

        $isSettledOnDelivery = $this->isSettledOnDelivery(paymentMethod: $order['payment_method']);

        if ($isSettledOnDelivery && $order['delivered_at'] === null) {
            return;
        }

        $amounts = $order['amounts'];
        $receivedBy = $isSettledOnDelivery ? $this->deliveredBy(order: $order) : OrderTransactionService::RECEIVED_BY_ADMIN;
        $createdAt = $isSettledOnDelivery ? $order['delivered_at'] : $order['placed_at'];
        $status = $this->transactionStatus(orderStatus: $order['status']);

        $this->writer->add('order_transactions', [
            'seller_id' => $order['seller_id'],
            'shop_id' => $order['shop_id'],
            'order_id' => $order['id'],
            'order_amount' => $amounts['order_amount'],
            'seller_amount' => $amounts['seller_amount'],
            'admin_commission' => $amounts['commission'],
            'received_by' => $receivedBy,
            'status' => $status,
            'delivery_charge' => $amounts['shipping_cost'],
            'tax' => $amounts['tax'],
            ...$this->timestamps($createdAt, $status === OrderTransactionService::STATUS_HOLD ? $createdAt : $order['finished_at']),
            'customer_id' => $order['buyer']['id'],
            'seller_is' => $this->sellerIs(order: $order),
            'delivered_by' => $isSettledOnDelivery ? $receivedBy : OrderTransactionService::DELIVERED_BY_ADMIN,
            'payment_method' => $order['payment_method'],
            'transaction_id' => $this->random->int(1000, 9999).'-'.$this->random->token(5).'-'.$createdAt,
        ]);
    }

    private function transactionStatus(string $orderStatus): string
    {
        return match (true) {
            $orderStatus === self::STATUS_DELIVERED => OrderTransactionService::STATUS_DISBURSE,
            in_array($orderStatus, self::CLOSED_STATUSES, true) => OrderTransactionService::STATUS_CANCELED,
            default => OrderTransactionService::STATUS_HOLD,
        };
    }

    private function deliveredBy(array $order): string
    {
        return OrderActor::WALLET_RECEIVED_BY[match (true) {
            $order['delivery_man_id'] !== null => OrderActor::DELIVERY_MAN,
            $order['is_admin_seller'] => OrderActor::ADMIN,
            default => OrderActor::VENDOR,
        }];
    }

    private function buildTaxes(array $order, array $lines): void
    {
        $setup = $this->marketplaceRules[$order['business_module']]['tax_setup'];

        if ($setup === null || $setup['is_included'] || $setup['tax_type'] !== self::TAX_TYPE_ORDER_WISE) {
            return;
        }

        $amounts = $order['amounts'];
        $productRate = array_sum(array_column($setup['product_taxes'], 'tax_rate'));
        $shippingRate = array_sum(array_column($setup['shipping_taxes'], 'tax_rate'));

        foreach ($lines as $index => $line) {
            foreach ($setup['product_taxes'] as $tax) {
                $this->addOrderTax(order: $order, setup: $setup, tax: $tax, taxOn: self::TAX_ON_BASIC, figures: [
                    'tax_amount' => $this->shareByRate(amount: $amounts['line_taxes'][$index], rate: $tax['tax_rate'], totalRate: $productRate),
                    'before_tax_amount' => $line['goods'],
                    'after_tax_amount' => $this->money($line['goods'] + $amounts['line_taxes'][$index]),
                    'quantity' => $line['quantity'],
                ]);
            }

            if (! $line['is_physical']) {
                continue;
            }

            foreach ($setup['shipping_taxes'] as $tax) {
                $this->addOrderTax(order: $order, setup: $setup, tax: $tax, taxOn: self::TAX_ON_DELIVERY_CHARGE, figures: [
                    'tax_amount' => $this->shareByRate(amount: $amounts['line_shipping_taxes'][$index], rate: $tax['tax_rate'], totalRate: $shippingRate),
                    'before_tax_amount' => $this->money($amounts['order_amount'] - $amounts['tax']),
                    'after_tax_amount' => $amounts['order_amount'],
                    'quantity' => 0,
                ]);
            }
        }
    }

    private function shareByRate(float $amount, float $rate, float $totalRate): float
    {
        return $amount > 0 && $totalRate > 0 ? $this->money($amount * $rate / $totalRate) : 0.0;
    }

    private function addOrderTax(array $order, array $setup, array $tax, string $taxOn, array $figures): void
    {
        $this->writer->add('order_taxes', [
            'tax_name' => $tax['name'],
            'tax_type' => $setup['tax_type'],
            'tax_on' => $taxOn,
            'tax_rate' => $tax['tax_rate'],
            'tax_amount' => $figures['tax_amount'],
            'before_tax_amount' => $figures['before_tax_amount'],
            'after_tax_amount' => $figures['after_tax_amount'],
            'tax_payer' => self::TAX_PAYER_VENDOR,
            'order_id' => $order['id'],
            'order_type' => self::TAX_ORDER_TYPE,
            'quantity' => $figures['quantity'],
            'tax_id' => $tax['id'],
            'taxable_id' => null,
            'taxable_type' => '',
            'seller_id' => $order['seller_id'],
            'seller_type' => $this->sellerIs(order: $order),
            'system_tax_setup_id' => $setup['id'],
            ...$this->timestamps($order['placed_at']),
            'tax_for' => self::TAX_FOR_ORDERS,
        ]);
    }

    private function planRefunds(array $order, int $lineCount): array
    {
        if ($order['delivered_at'] === null || $order['is_pos'] || ! $this->isRegisteredBuyer(buyer: $order['buyer'])) {
            return [];
        }

        $plan = [];

        for ($index = 0; $index < $lineCount; $index++) {
            if (! $this->random->chance(self::REFUND_SHARE)) {
                continue;
            }

            $refundStatus = (string) $this->random->weighted(self::REFUND_STATUS_WEIGHTS);
            $requestedAt = $this->timeline->plusHours($order['delivered_at'], 12, 96);
            $decidedAt = $refundStatus === RefundRequestService::STATUS_PENDING ? null : $this->timeline->plusHours($requestedAt, 4, 48);

            $plan[$index] = [
                'status' => $refundStatus,
                'requested_at' => $requestedAt,
                'decided_at' => $decidedAt,
                'refunded_at' => $refundStatus === RefundRequestService::STATUS_REFUNDED ? $this->timeline->plusHours($decidedAt, 4, 48) : null,
            ];
        }

        return $plan;
    }

    private function buildRefunds(array $order, array $lines, array $lineIds, array $refundPlan): void
    {
        if ($refundPlan === []) {
            return;
        }

        $amounts = $order['amounts'];
        $paidTotal = 0.0;

        foreach ($lines as $index => $line) {
            $paidTotal += $line['goods'] + $amounts['line_taxes'][$index];
        }

        foreach ($refundPlan as $index => $refund) {
            $line = $lines[$index];
            $linePaid = $line['goods'] + $amounts['line_taxes'][$index];
            $couponShare = $paidTotal > 0 ? $amounts['coupon_discount'] * $linePaid / $paidTotal : 0.0;
            $amount = $this->money($linePaid - $couponShare);
            $refundStatus = $refund['status'];
            $isAccepted = in_array($refundStatus, [RefundRequestService::STATUS_APPROVED, RefundRequestService::STATUS_REFUNDED], true);
            $isRefunded = $refundStatus === RefundRequestService::STATUS_REFUNDED;
            $refundId = $this->writer->add('refund_requests', [
                'order_details_id' => $lineIds[$index],
                'customer_id' => $order['buyer']['id'],
                'status' => $refundStatus,
                'approved_count' => $isAccepted ? 1 : 0,
                'denied_count' => $refundStatus === RefundRequestService::STATUS_REJECTED ? 1 : 0,
                'amount' => $amount,
                'admin_commission_share' => $isAccepted ? $this->refundCommissionShare(order: $order, lines: $lines, line: $line, amount: $amount) : null,
                'platform_coupon_share' => $isAccepted ? $this->refundPlatformCouponShare(order: $order, couponShare: $couponShare) : null,
                'product_id' => $line['product']['id'],
                'order_id' => $order['id'],
                'refund_reason' => $this->random->pick(Vocabulary::REFUND_REASONS),
                'images' => $this->json($this->refundImages()),
                ...$this->timestamps($refund['requested_at'], $refund['refunded_at'] ?? $refund['decided_at'] ?? $refund['requested_at']),
                'approved_note' => $isAccepted ? 'Approved after review.' : null,
                'rejected_note' => $refundStatus === RefundRequestService::STATUS_REJECTED ? 'Product shows signs of use.' : null,
                'payment_info' => $isRefunded ? 'Refunded to wallet' : null,
                'payment_method' => $isRefunded ? 'customer_wallet' : null,
                'payment_status' => $isRefunded ? OrderService::PAYMENT_STATUS_PAID : null,
                'change_by' => $refundStatus === RefundRequestService::STATUS_PENDING ? null : UserType::ADMIN,
            ]);

            $this->buildRefundStatuses(refundId: $refundId, refund: $refund, customerId: $order['buyer']['id']);
        }
    }

    private function refundCommissionShare(array $order, array $lines, array $line, float $amount): float
    {
        $commission = $order['amounts']['commission'];
        $lineGoods = max(0.0, $line['goods']);
        $orderGoods = array_sum(array_map(static fn (array $orderLine): float => max(0.0, $orderLine['goods']), $lines));

        if ($order['is_admin_seller'] || $commission <= 0 || $lineGoods <= 0 || $orderGoods <= 0 || $amount <= 0) {
            return 0.0;
        }

        return $this->money(min($amount, $commission * min(1.0, $lineGoods / $orderGoods)));
    }

    private function refundPlatformCouponShare(array $order, float $couponShare): float
    {
        $coupon = $order['amounts']['coupon'];
        $isPlatformPaidCoupon = $coupon !== null && $order['amounts']['coupon_discount'] > 0 && in_array($coupon['coupon_bearer'], self::PLATFORM_COUPON_BEARERS, true);

        return ! $order['is_admin_seller'] && $isPlatformPaidCoupon && $couponShare > 0 ? $this->money($couponShare) : 0.0;
    }

    private function buildRefundStatuses(int $refundId, array $refund, int $customerId): void
    {
        $steps = [[RefundRequestService::STATUS_PENDING, UserType::CUSTOMER, $customerId, $refund['requested_at']]];

        if ($refund['decided_at'] !== null) {
            $decision = $refund['status'] === RefundRequestService::STATUS_REFUNDED ? RefundRequestService::STATUS_APPROVED : $refund['status'];
            $steps[] = [$decision, UserType::ADMIN, 1, $refund['decided_at']];
        }

        if ($refund['refunded_at'] !== null) {
            $steps[] = [RefundRequestService::STATUS_REFUNDED, UserType::ADMIN, 1, $refund['refunded_at']];
        }

        foreach ($steps as [$stepStatus, $changedBy, $changedById, $at]) {
            $this->writer->add('refund_statuses', [
                'refund_request_id' => $refundId,
                'change_by' => $changedBy,
                'change_by_id' => $changedById,
                'status' => $stepStatus,
                'message' => null,
                ...$this->timestamps($at),
            ]);
        }
    }

    private function buildDeliveryExtras(array $order, ?array $address): void
    {
        $deliveryManId = $order['delivery_man_id'];

        if ($deliveryManId !== null && in_array($order['status'], [self::STATUS_OUT_FOR_DELIVERY, self::STATUS_DELIVERED], true) && $this->random->chance(self::DELIVERY_TRACE_SHARE)) {
            $at = $this->timeline->plusHours($order['placed_at'], 24, 72);

            for ($point = 0, $points = $this->random->int(2, 3); $point < $points; $point++) {
                $this->writer->add('delivery_histories', [
                    'order_id' => $order['id'],
                    'deliveryman_id' => $deliveryManId,
                    'time' => $this->stamp($at),
                    'longitude' => (string) (($address['longitude'] ?? 90.41) + $this->random->float(-0.02, 0.02, 5)),
                    'latitude' => (string) (($address['latitude'] ?? 23.81) + $this->random->float(-0.02, 0.02, 5)),
                    'location' => $address['address'] ?? 'Dhaka',
                    ...$this->timestamps($at),
                ]);
                $at += $this->random->int(600, 3600);
            }
        }

        if ($deliveryManId !== null && $this->random->chance(0.06)) {
            $this->writer->add('order_expected_delivery_histories', [
                'order_id' => $order['id'],
                'user_id' => 1,
                'user_type' => UserType::ADMIN,
                'expected_delivery_date' => $this->timeline->formatDate($order['placed_at'] + $this->random->int(3, 9) * 86400),
                'cause' => 'Courier delay',
                ...$this->timestamps($order['placed_at'] + 86400),
            ]);
        }

        if ($order['payment_method'] === OrderService::PAYMENT_METHOD_OFFLINE) {
            $this->writer->add('offline_payments', [
                'order_id' => $order['id'],
                'payment_info' => $this->json(['method_name' => 'Bank Transfer', 'transaction_id' => strtoupper($this->random->token(10)), 'payment_note' => null]),
                ...$this->timestamps($order['placed_at']),
            ]);
        }
    }

    private function buildRewards(array $order, array $lines, array $lineIds): int
    {
        $amounts = $order['amounts'];
        $earnedPoints = 0;

        foreach ($lines as $index => $line) {
            $couponShare = $amounts['coupon'] === null || $amounts['goods'] <= 0 ? 0.0 : $amounts['coupon_discount'] * $line['goods'] / $amounts['goods'];

            if ($couponShare > 0) {
                $this->writer->add('order_details_rewards', [
                    'order_id' => $order['id'],
                    'order_details_id' => $lineIds[$index],
                    'reward_type' => self::REWARD_TYPE_COUPON,
                    'reward_details' => $this->json([...$amounts['coupon'], 'individual_coupon_discount' => $couponShare]),
                    'reward_amount' => $this->money($couponShare),
                    'reward_delivered' => 1,
                    ...$this->timestamps($order['placed_at']),
                ]);
            }

            if (! $order['earns_loyalty']) {
                continue;
            }

            $points = (int) floor(($line['goods'] - $couponShare) * $this->loyaltyRules['purchase_point'] / 100);
            $earnedPoints += $points;

            $this->writer->add('order_details_rewards', [
                'order_id' => $order['id'],
                'order_details_id' => $lineIds[$index],
                'reward_type' => self::REWARD_TYPE_LOYALTY_POINT,
                'reward_details' => $this->json([...$this->loyaltyRules['settings'], 'individual_loyalty_point' => $points]),
                'reward_amount' => $points,
                'reward_delivered' => $order['delivered_at'] === null ? 0 : 1,
                ...$this->timestamps($order['placed_at'], $order['delivered_at'] ?? $order['placed_at']),
            ]);
        }

        return $earnedPoints;
    }

    private function buildLoyalty(array $order, int $earnedPoints): void
    {
        if ($earnedPoints <= 0 || $order['delivered_at'] === null) {
            return;
        }

        $this->writer->add('loyalty_point_transactions', [
            'user_id' => $order['buyer']['id'],
            'business_module' => $order['business_module'],
            'transaction_id' => (string) Str::uuid(),
            'credit' => $earnedPoints,
            'debit' => 0,
            'balance' => 0,
            'reference' => (string) $order['id'],
            'transaction_type' => LoyaltyPointTransactionService::TRANSACTION_TYPE_ORDER_PLACE,
            ...$this->timestamps($order['delivered_at']),
        ]);
    }

    private function buildEditHistory(array $order): void
    {
        if ($order['is_pos'] || $order['business_module'] !== BusinessModule::RETAIL || ! $this->random->chance(self::EDITED_ORDER_SHARE)) {
            return;
        }

        $this->writer->add('order_edit_histories', [
            'u_id' => (string) Str::uuid(),
            'order_id' => $order['id'],
            'edit_by' => $order['is_admin_seller'] ? UserType::ADMIN : OrderEditService::EDITOR_SELLER,
            'edited_user_id' => $order['seller_id'],
            'edited_user_name' => $order['is_admin_seller'] ? 'Admin' : 'Vendor '.$order['seller_id'],
            'order_amount' => $order['amounts']['order_amount'],
            'order_due_amount' => 0,
            'order_due_payment_status' => null,
            'order_due_payment_info' => null,
            'order_due_payment_method' => null,
            'order_due_transaction_ref' => null,
            'order_due_payment_note' => null,
            'order_return_amount' => 0,
            'order_return_payment_status' => null,
            'order_return_payment_method' => null,
            'order_return_payment_info' => null,
            'order_return_transaction_ref' => null,
            'order_return_payment_note' => null,
            ...$this->timestamps($this->timeline->plusHours($order['placed_at'], 1, 24)),
        ]);
    }

    private function buildDeliveryManTrail(array $order): void
    {
        $deliveryManId = $order['delivery_man_id'];

        if ($deliveryManId === null) {
            return;
        }

        $assignedAt = $this->assignedAt(order: $order);
        $this->writer->add('deliveryman_notifications', ['delivery_man_id' => $deliveryManId, 'order_id' => $order['id'], 'description' => 'Deliveryman assign ID: '.$order['id'], ...$this->timestamps($assignedAt)]);

        if ($this->random->chance(self::DELIVERY_MAN_NOTIFICATION_RESCHEDULE_SHARE)) {
            $this->writer->add('deliveryman_notifications', ['delivery_man_id' => $deliveryManId, 'order_id' => $order['id'], 'description' => 'Order rescheduled ID: '.$order['id'], ...$this->timestamps($this->timeline->plusHours($assignedAt, 2, 48))]);
        }

        if ($order['delivered_at'] !== null && $this->images->hasImages(ImagePool::DELIVERY_PROOF) && $this->random->chance(self::DELIVERY_PROOF_SHARE)) {
            $this->writer->add('order_delivery_verifications', ['order_id' => $order['id'], 'image' => $this->images->pick(ImagePool::DELIVERY_PROOF), ...$this->timestamps($order['delivered_at'])]);
        }
    }

    private function refundImages(): array
    {
        if (! $this->images->hasImages(ImagePool::REFUND) || ! $this->random->chance(0.5)) {
            return [];
        }

        return $this->imageEntries($this->images->pickMany(ImagePool::REFUND, $this->random->int(1, 3)));
    }

    private function alignCustomerJoinDates(): void
    {
        $this->eachGeneratedIdRange(table: 'users', size: self::USER_CHUNK, callback: fn (int $fromId, int $toId) => $this->connection()->statement(
            'UPDATE users u JOIN (SELECT customer_id, MIN(created_at) AS first_order_at FROM orders WHERE is_guest = 0 AND customer_id BETWEEN ? AND ? GROUP BY customer_id) o ON o.customer_id = u.id
             SET u.created_at = LEAST(u.created_at, o.first_order_at - INTERVAL 1 DAY), u.updated_at = GREATEST(u.updated_at, o.first_order_at)
             WHERE u.id BETWEEN ? AND ?',
            [$fromId, $toId, $fromId, $toId],
        ));
    }

    private function settleLoyaltyBalances(): void
    {
        $this->eachGeneratedIdRange(table: 'users', size: self::USER_CHUNK, callback: function (int $fromId, int $toId): void {
            $connection = $this->connection();
            $connection->statement('SET @loyalty_user := 0, @loyalty_balance := 0');
            $connection->statement(
                'UPDATE loyalty_point_transactions
                 SET balance = (@loyalty_balance := IF(@loyalty_user = user_id, @loyalty_balance, 0) + credit - debit), updated_at = IF((@loyalty_user := user_id) IS NULL, updated_at, updated_at)
                 WHERE user_id BETWEEN ? AND ?
                 ORDER BY user_id, created_at, id',
                [$fromId, $toId],
            );
            $connection->statement(
                'UPDATE users u LEFT JOIN (SELECT user_id, SUM(credit) - SUM(debit) AS points FROM loyalty_point_transactions WHERE user_id BETWEEN ? AND ? GROUP BY user_id) t ON t.user_id = u.id
                 SET u.loyalty_point = COALESCE(t.points, 0)
                 WHERE u.id BETWEEN ? AND ?',
                [$fromId, $toId, $fromId, $toId],
            );
        });
    }

    private function reduceSoldStock(): void
    {
        $this->eachGeneratedIdRange(table: 'products', size: self::PRODUCT_CHUNK, callback: fn (int $fromId, int $toId) => $this->connection()->transaction(
            fn () => $this->settleStockForProducts(fromId: $fromId, toId: $toId),
        ));
    }

    private function settleStockForProducts(int $fromId, int $toId): void
    {
        $connection = $this->connection();
        $closedStatuses = $this->quotedClosedStatuses();
        $liveLines = "SELECT d.product_id, d.variant, d.qty FROM order_details d JOIN orders o ON o.id = d.order_id
            WHERE d.id > ? AND d.product_id BETWEEN ? AND ? AND d.is_stock_decreased = 0 AND o.order_status NOT IN ({$closedStatuses})";
        $lineBindings = [$this->registry->baseline('order_details'), $fromId, $toId];
        $physical = ProductService::PRODUCT_TYPE_PHYSICAL;

        $connection->statement(
            "UPDATE product_stocks s JOIN products p ON p.id = s.product_id
             JOIN (SELECT product_id, variant, SUM(qty) AS sold FROM ({$liveLines}) l WHERE variant IS NOT NULL GROUP BY product_id, variant) l ON l.product_id = s.product_id AND l.variant = s.variant
             SET s.qty = IF(s.qty > l.sold, s.qty - l.sold, 0)
             WHERE p.product_type = ?",
            [...$lineBindings, $physical],
        );
        $connection->statement(
            "UPDATE products p JOIN (SELECT product_id, SUM(qty) AS sold FROM ({$liveLines}) l GROUP BY product_id) l ON l.product_id = p.id
             SET p.current_stock = IF(p.current_stock > l.sold, p.current_stock - l.sold, 0)
             WHERE p.product_type = ?",
            [...$lineBindings, $physical],
        );
        $connection->statement(
            "UPDATE products p JOIN (SELECT s.product_id, SUM(s.qty) AS stock FROM product_stocks s JOIN (SELECT DISTINCT product_id FROM ({$liveLines}) l WHERE variant IS NOT NULL) v ON v.product_id = s.product_id GROUP BY s.product_id) t ON t.product_id = p.id
             SET p.current_stock = t.stock
             WHERE p.product_type = ?",
            [...$lineBindings, $physical],
        );
        $connection->statement(
            "UPDATE order_details d JOIN orders o ON o.id = d.order_id
             SET d.is_stock_decreased = 1
             WHERE d.id > ? AND d.product_id BETWEEN ? AND ? AND d.is_stock_decreased = 0 AND o.order_status NOT IN ({$closedStatuses})",
            $lineBindings,
        );
    }

    private function eachGeneratedIdRange(string $table, int $size, callable $callback): void
    {
        $lastId = $this->registry->maxId($table);

        for ($fromId = $this->registry->baseline($table) + 1; $fromId <= $lastId; $fromId += $size) {
            $callback(fromId: $fromId, toId: min($fromId + $size - 1, $lastId));
        }
    }

    private function quotedClosedStatuses(): string
    {
        return implode(', ', array_map(static fn (string $status): string => "'".$status."'", self::CLOSED_STATUSES));
    }
}
