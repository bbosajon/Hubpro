<?php

namespace App\Observers\Ledger;

use App\Enums\LedgerAccount;
use App\Models\Order;
use App\Services\New\CouponService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderService;
use App\Services\New\ShopService;
use App\Utils\OrderManager;
use Illuminate\Database\Eloquent\Model;

class OrderLedgerObserver extends LedgerObserver
{
    private const CASH_PAYMENT_METHODS = ['cash_on_delivery', 'cash'];

    private const OFFLINE_PAYMENT_METHOD = 'offline_payment';

    private const WALLET_PAYMENT_METHODS = ['pay_by_wallet', 'wallet'];

    private const REFERRAL_VENDOR_PAYMENT_METHODS = ['cash_on_delivery', 'offline_payment'];

    private const POS_ORDER_TYPE = 'POS';

    private const THIRD_PARTY_DELIVERY_TYPE = 'third_party_delivery';

    private const DELIVERED_STATUS = 'delivered';

    private const CANCELLED_STATUSES = ['canceled', 'failed', 'returned'];

    private const RETURNED_STATUS = 'returned';

    private const CLOSED_WITHOUT_RETURN_STATUSES = ['canceled', 'failed'];

    private const PAID_STATUS = 'paid';

    private const COUPON_DISCOUNT_TYPE = 'coupon_discount';

    private const OWNER_DISCOUNT_PERCENT = 'percent';

    private const OWNER_DISCOUNT_AMOUNT = 'amount';

    private const TAX_MODEL_EXCLUDE = 'exclude';

    public const OUTBOX_EVENT_ORDER = 'order';

    public function created(Order $order): void
    {
        $this->postOrder(order: $order);
    }

    public function updated(Order $order): void
    {
        $this->postOrder(order: $order);
    }

    public function recordOrder(Model $order, array $shopIds, string $origin): array
    {
        $subject = 'order #'.$order->id;

        $payload = $this->orderPayload(order: $order, shopIds: $shopIds);
        $entries = [];

        if ($payload['collector_account'] === LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS && $order->payment_status === self::PAID_STATUS) {
            $paidFrom = in_array($order->payment_method, self::WALLET_PAYMENT_METHODS, true) ? LedgerPostingService::PAID_FROM_WALLET : LedgerPostingService::PAID_FROM_GATEWAY;
            $entries = $this->attempt(domain: 'order.paid', subject: $subject, post: fn (): string => $this->ledgerPostingService()->postOrderPaid(order: $payload, paidFrom: $paidFrom, origin: $origin));
        }

        if ($order->order_status === self::RETURNED_STATUS) {
            $entries = array_merge($entries, $this->attempt(domain: 'order.returned', subject: $subject, post: fn (): string => $this->ledgerPostingService()->postOrderReturned(order: $payload, origin: $origin)));
        }

        if (in_array($order->order_status, self::CLOSED_WITHOUT_RETURN_STATUSES, true)) {
            $entries = array_merge($entries, $this->attempt(domain: 'order.cancelled_after_delivery', subject: $subject, post: fn (): string => $this->ledgerPostingService()->postOrderCancelledAfterDelivery(order: $payload, origin: $origin)));
        }

        if (in_array($order->order_status, self::CANCELLED_STATUSES, true) && $payload['collector_account'] === LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS) {
            return array_merge($entries, $this->attempt(domain: 'order.cancelled_paid', subject: $subject, post: fn (): string => $this->ledgerPostingService()->postOrderCancelledPaid(order: $payload, origin: $origin)));
        }

        if ($order->order_status !== self::DELIVERED_STATUS) {
            return $entries;
        }

        $delivered = $this->attempt(domain: 'order.delivered', subject: $subject, post: fn (): string => $this->ledgerPostingService()->postOrderDelivered(order: $payload, origin: $origin));

        if ($delivered[0]['result'] === LedgerPostingService::RESULT_AMOUNT_MISMATCH) {
            $built = $this->ledgerPostingService()->buildOrderDeliveredLines(order: $payload);
            $delivered[0]['issue'] = ['reason' => LedgerPostingService::RESULT_AMOUNT_MISMATCH, 'order_amount' => (string) $order->order_amount, 'computed_amount' => $built['customer_amount'], 'payload' => array_diff_key($payload, ['goods_lines' => true])];
        }

        $entries = array_merge($entries, $delivered);

        if (! $order->delivery_man_id || (float) $order->deliveryman_charge <= 0) {
            return $entries;
        }

        $earning = $this->attempt(domain: 'order.dm_earning', subject: $subject, post: fn (): string => $this->ledgerPostingService()->postDeliverymanEarning(order: $payload, deliveryManId: (int) $order->delivery_man_id, origin: $origin));

        if ($order->deliveryMan === null) {
            $earning[0]['issue'] = ['reason' => 'delivery_man_missing', 'delivery_man_id' => $order->delivery_man_id, 'posted_as' => 'platform delivery man'];
        }

        return array_merge($entries, $earning);
    }

    public function getDeliveryCorrectionLines(Model $order, array $shopIds): array
    {
        return $this->ledgerPostingService()->buildOrderDeliveredCorrectionLines(order: $this->orderPayload(order: $order, shopIds: $shopIds));
    }

    public function recordDeliveryCorrection(Model $order, array $shopIds, string $origin): array
    {
        return $this->attempt(domain: 'order.delivery_corrected', subject: 'order #'.$order->id, post: fn (): string => $this->ledgerPostingService()->postOrderDeliveredCorrection(order: $this->orderPayload(order: $order, shopIds: $shopIds), origin: $origin));
    }

    public function getDeliveryRedateDate(Model $order, array $shopIds): ?string
    {
        return $this->ledgerPostingService()->getOrderDeliveryRedateDate(order: $this->orderPayload(order: $order, shopIds: $shopIds));
    }

    public function recordDeliveryRedate(Model $order, array $shopIds): array
    {
        return $this->attempt(domain: 'order.delivered.redated', subject: 'order #'.$order->id, post: fn (): string => $this->ledgerPostingService()->redateOrderDelivery(order: $this->orderPayload(order: $order, shopIds: $shopIds)));
    }

    public function postPlacedOrder(int $orderId): void
    {
        $this->postLive(event: self::OUTBOX_EVENT_ORDER, sourceId: $orderId);
    }

    public function recordOutboxEvent(string $event, string $sourceId, array $payload): array
    {
        return $this->recordStoredOrder(orderId: (int) $sourceId);
    }

    private function postOrder(Order $order): void
    {
        if ($order->order_status !== self::DELIVERED_STATUS && $order->payment_status !== self::PAID_STATUS) {
            return;
        }

        $this->postLive(event: self::OUTBOX_EVENT_ORDER, sourceId: $order->id);
    }

    private function recordStoredOrder(int $orderId): array
    {
        $order = $this->orderService()->findForLedger(id: $orderId);

        return $order === null ? [] : $this->recordOrder(order: $order, shopIds: $this->shopService()->getShopIdsByOwner(), origin: LedgerPostingService::ORIGIN_LIVE);
    }

    private function ledgerPostingService(): LedgerPostingService
    {
        return app(LedgerPostingService::class);
    }

    private function orderService(): OrderService
    {
        return app(OrderService::class);
    }

    private function shopService(): ShopService
    {
        return app(ShopService::class);
    }

    private function couponService(): CouponService
    {
        return app(CouponService::class);
    }

    private function orderPayload(Model $order, array $shopIds): array
    {
        $isVendorOrder = $order->seller_is === LedgerPostingService::OWNER_VENDOR;
        [$collectorAccount, $collectorParty] = $this->collector(order: $order, isVendorOrder: $isVendorOrder);
        $isCoupon = $order->discount_type === self::COUPON_DISCOUNT_TYPE || ! empty($order->coupon_code);
        $deliveredAt = $order->orderStatusHistory->where('status', self::DELIVERED_STATUS)->sortByDesc('created_at')->first()?->created_at;
        $posInvoice = $order->order_type === self::POS_ORDER_TYPE ? OrderManager::getOrderTotalPriceSummary(order: $order) : null;

        return [
            'id' => $order->id,
            'seller_is' => $order->seller_is,
            'seller_id' => $order->seller_id,
            'shop_id' => $isVendorOrder ? ($shopIds[(string) $order->seller_id] ?? null) : ($shopIds[ShopService::AUTHOR_TYPE_ADMIN] ?? null),
            'business_module' => $order->business_module,
            'payment_method' => $order->payment_method,
            'transaction_ref' => $order->transaction_ref,
            'order_amount' => (string) ($posInvoice['totalAmount'] ?? $order->order_amount),
            'goods_lines' => $order->details->map(fn (Model $detail): array => [
                'amount' => (string) ((float) $detail->price * (int) $detail->qty - (float) $detail->discount),
                'reference' => ['order_detail', $detail->id],
            ])->all(),
            'coupon_amount' => $isCoupon ? (string) $order->discount_amount : '0',
            'coupon_bearer' => $this->couponBearer(order: $order),
            'coupon_is_free_delivery' => $isCoupon && ! empty($order->coupon_code) && $this->couponService()->getTypeByCode(code: (string) $order->coupon_code, businessModule: $order->business_module) === CouponService::TYPE_FREE_DELIVERY,
            'referral_bearer' => $this->referralBearer(order: $order, isVendorOrder: $isVendorOrder),
            'commission' => (string) $this->orderService()->getAdminCommission(order: $order),
            'tax' => (string) ($posInvoice['taxTotal'] ?? $this->orderTax(order: $order)),
            'owner_discount' => (string) ($posInvoice === null ? $this->ownerDiscount(order: $order) : $this->posOwnerDiscount(order: $order, posInvoice: $posInvoice)),
            'shipping_cost' => (string) $order->shipping_cost,
            'is_shipping_free' => (bool) $order->is_shipping_free,
            'extra_discount' => (string) $order->extra_discount,
            'free_delivery_bearer' => $order->free_delivery_bearer,
            'shipping_responsibility' => $order->shipping_responsibility,
            'referral_discount' => (string) $order->refer_and_earn_discount,
            'deliveryman_charge' => (string) $order->deliveryman_charge,
            'collector_account' => $collectorAccount,
            'collector_party' => $collectorParty,
            'customer_party' => $this->customerParty(order: $order),
            'placed_at' => (string) $order->created_at,
            'status_changed_at' => (string) $order->updated_at,
            'delivered_at' => (string) ($deliveredAt ?? $order->orderTransaction?->created_at ?? $order->created_at),
        ];
    }

    private function orderTax(Model $order): float
    {
        if ((float) $order->total_tax_amount > 0) {
            return (float) $order->total_tax_amount;
        }

        return (float) $order->details->where('tax_model', self::TAX_MODEL_EXCLUDE)->sum('tax');
    }

    private function ownerDiscount(Model $order): float
    {
        if ($order->is_shipping_free || (float) $order->extra_discount <= 0) {
            return 0;
        }

        if ($order->extra_discount_type === self::OWNER_DISCOUNT_PERCENT) {
            $discountedSubtotal = $order->details->sum(fn (Model $detail): float => (float) $detail->price * (int) $detail->qty - (float) $detail->discount) - (float) $order->discount_amount;
            $discountInOrderTotal = $discountedSubtotal + $this->orderTax(order: $order) + (float) $order->shipping_cost - (float) $order->refer_and_earn_discount - (float) $order->order_amount;

            return $discountInOrderTotal >= 0 ? $discountInOrderTotal : max($discountedSubtotal, 0) * (float) $order->extra_discount / 100;
        }

        return $order->extra_discount_type === self::OWNER_DISCOUNT_AMOUNT ? (float) $order->extra_discount : 0;
    }

    private function posOwnerDiscount(Model $order, array $posInvoice): float
    {
        return $order->is_shipping_free ? 0 : (float) $posInvoice['extraDiscount'];
    }

    private function couponBearer(Model $order): ?string
    {
        return $order->order_type === self::POS_ORDER_TYPE && $order->seller_is === LedgerPostingService::OWNER_VENDOR
            ? LedgerPostingService::BEARER_SELLER
            : $order->coupon_discount_bearer;
    }

    private function isVendorOwnPosSale(Model $order): bool
    {
        return $order->order_type === self::POS_ORDER_TYPE
            && $order->seller_is === LedgerPostingService::OWNER_VENDOR
            && ! in_array($order->payment_method, self::WALLET_PAYMENT_METHODS, true);
    }

    private function referralBearer(Model $order, bool $isVendorOrder): string
    {
        $vendorKeepsCash = $isVendorOrder
            && $order->shipping_responsibility === LedgerPostingService::SHIPPING_SELLERWISE
            && in_array($order->payment_method, self::REFERRAL_VENDOR_PAYMENT_METHODS, true);

        return $vendorKeepsCash ? LedgerPostingService::BEARER_SELLER : LedgerPostingService::OWNER_ADMIN;
    }

    private function collector(Model $order, bool $isVendorOrder): array
    {
        if ($this->isVendorOwnPosSale(order: $order)) {
            return [LedgerAccount::CASH_HELD_BY_VENDORS, [LedgerAccount::PARTY_SELLER, $order->seller_id]];
        }

        if ($order->payment_method === self::OFFLINE_PAYMENT_METHOD) {
            return [LedgerAccount::PAYMENT_GATEWAY_CLEARING, null];
        }

        if (! in_array($order->payment_method, self::CASH_PAYMENT_METHODS, true)) {
            return [LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS, $this->customerParty(order: $order)];
        }

        if ($order->delivery_man_id) {
            return [LedgerAccount::CASH_HELD_BY_DELIVERY_MEN, [LedgerAccount::PARTY_DELIVERY_MAN, $order->delivery_man_id]];
        }

        if ($order->delivery_type === self::THIRD_PARTY_DELIVERY_TYPE && deliveryPartnerShipment(orderId: $order->id) !== null) {
            return [LedgerAccount::CASH_HELD_BY_COURIERS, null];
        }

        $vendorHoldsCash = $isVendorOrder && ($order->shipping_responsibility === LedgerPostingService::SHIPPING_SELLERWISE || $order->order_type === self::POS_ORDER_TYPE);

        return $vendorHoldsCash
            ? [LedgerAccount::CASH_HELD_BY_VENDORS, [LedgerAccount::PARTY_SELLER, $order->seller_id]]
            : [LedgerAccount::CASH_ON_HAND, null];
    }

    private function customerParty(Model $order): array
    {
        return [LedgerAccount::PARTY_CUSTOMER, $order->is_guest ? 'guest:'.$order->customer_id : (string) $order->customer_id];
    }
}
