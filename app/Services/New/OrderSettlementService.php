<?php

namespace App\Services\New;

use App\Models\Order;
use App\Services\BaseService;
use Illuminate\Database\Eloquent\Model;

class OrderSettlementService extends BaseService
{
    public const FIELD_DELIVERYMAN_CHARGE = 'deliveryman_charge';

    public const FIELD_EXPECTED_DELIVERY_DATE = 'expected_delivery_date';

    public const DELIVERY_SCHEDULE_FIELDS = [self::FIELD_DELIVERYMAN_CHARGE, self::FIELD_EXPECTED_DELIVERY_DATE];

    private const SELLER_IS_SELLER = 'seller';

    private const PAYMENT_METHOD_CASH_ON_DELIVERY = 'cash_on_delivery';

    private const PAYMENT_METHOD_OFFLINE = 'offline_payment';

    private const SHIPPING_SELLERWISE = 'sellerwise_shipping';

    private const SHIPPING_INHOUSE = 'inhouse_shipping';

    private const DISCOUNT_TYPE_COUPON = 'coupon_discount';

    private const BEARER_INHOUSE = 'inhouse';

    private const BEARER_ADMIN = 'admin';

    private const BEARER_SELLER = 'seller';

    public function __construct(Order $order)
    {
        parent::__construct($order);
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->model->with($relations)->find($id);
    }

    public function lockForSettlement(int|string $id): ?Model
    {
        return $this->model->newQuery()->lockForUpdate()->find($id);
    }

    public function isPaidOnDelivery(Model $order): bool
    {
        return $order['payment_method'] == self::PAYMENT_METHOD_CASH_ON_DELIVERY || $order['payment_method'] == self::PAYMENT_METHOD_OFFLINE;
    }

    public function isVendorOrder(Model $order): bool
    {
        return $order['seller_is'] == self::SELLER_IS_SELLER;
    }

    private function isCashKeptBySeller(Model $order): bool
    {
        return $order['payment_method'] == self::PAYMENT_METHOD_CASH_ON_DELIVERY && $order['shipping_responsibility'] == self::SHIPPING_SELLERWISE;
    }

    public function getVendorWalletSettlementDeltas(Model $order, array $orderSummary, float $cashOnDeliveryEditDuePaid): array
    {
        $deltas = ['total_earning' => 0, 'commission_given' => 0, 'commission_due' => 0, 'collected_cash' => 0, 'delivery_charge_earned' => 0, 'total_tax_collected' => 0];
        $orderAmount = $orderSummary['subtotal'] - $orderSummary['total_discount_on_product'] - $order['discount_amount'];
        $commission = $order['admin_commission'];
        $isSellerShipping = $order->shipping_responsibility == self::SHIPPING_SELLERWISE;
        $cashOnDeliveryDuePaid = $isSellerShipping ? $cashOnDeliveryEditDuePaid : 0;

        if ($order['coupon_code'] && $order['coupon_code'] != '0' && $order['discount_type'] == self::DISCOUNT_TYPE_COUPON && $order['coupon_discount_bearer'] == self::BEARER_INHOUSE) {
            $deltas['total_earning'] += $order['discount_amount'];
        }

        if ($order['is_shipping_free']) {
            if ($order['free_delivery_bearer'] == self::BEARER_ADMIN && $isSellerShipping) {
                $deltas['delivery_charge_earned'] += $order->extra_discount;
                $deltas['total_earning'] += $order->extra_discount;
            } elseif ($order->free_delivery_bearer == self::BEARER_SELLER && $order->shipping_responsibility == self::SHIPPING_INHOUSE) {
                $deltas['delivery_charge_earned'] -= $order->extra_discount;
                $deltas['total_earning'] -= $order->extra_discount;
            }
        }

        $deltas['collected_cash'] += $cashOnDeliveryDuePaid;
        $deltas[$this->isCashKeptBySeller(order: $order) ? 'commission_due' : 'commission_given'] += $commission;
        $deltas['total_tax_collected'] += $orderSummary['total_tax'];

        if ($isSellerShipping && ! $order['is_shipping_free']) {
            $deltas['delivery_charge_earned'] += $order['shipping_cost'];
        }

        if (! $isSellerShipping) {
            $deltas['total_earning'] += ($orderAmount - $commission) + $orderSummary['total_tax'];
        } elseif (! $this->isPaidOnDelivery(order: $order)) {
            $deltas['total_earning'] += ($orderAmount - $commission) + $orderSummary['total_tax'] + ($order['is_shipping_free'] ? 0 : $order['shipping_cost']) - $cashOnDeliveryDuePaid;
        } elseif ($order['payment_method'] == self::PAYMENT_METHOD_OFFLINE) {
            $deltas['total_earning'] += ($order['order_amount'] - $cashOnDeliveryDuePaid) - $commission;
        } elseif (empty($order['delivery_man_id'])) {
            $deltas['collected_cash'] += $order['order_amount'];
        }

        return $deltas;
    }
}
