<?php

namespace App\Traits;

use App\Services\New\OrderService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;

trait AnalyticsOrderRowTrait
{
    protected const PAYMENT_GROUP_CASH = 'cash_on_delivery';

    protected const PAYMENT_GROUP_DIGITAL = 'digital';

    protected const PAYMENT_GROUP_WALLET = 'wallet';

    protected const PAYMENT_GROUP_OFFLINE = 'offline';

    protected const PAYMENT_METHOD_POS_CASH = 'cash';

    protected function paymentGroup(?string $paymentMethod): string
    {
        return match ($paymentMethod) {
            OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY, self::PAYMENT_METHOD_POS_CASH => self::PAYMENT_GROUP_CASH,
            OrderService::PAYMENT_METHOD_WALLET => self::PAYMENT_GROUP_WALLET,
            OrderService::PAYMENT_METHOD_OFFLINE => self::PAYMENT_GROUP_OFFLINE,
            default => self::PAYMENT_GROUP_DIGITAL,
        };
    }

    protected function paymentGroupLabels(): array
    {
        return [
            self::PAYMENT_GROUP_CASH => translate('Cash and cash on delivery'),
            self::PAYMENT_GROUP_DIGITAL => translate('Digital payment'),
            self::PAYMENT_GROUP_WALLET => translate('Wallet'),
            self::PAYMENT_GROUP_OFFLINE => translate('Offline payment'),
        ];
    }

    protected function orderStatusLabels(): array
    {
        return [
            OrderService::STATUS_PENDING => translate('Pending'),
            OrderService::STATUS_CONFIRMED => translate('Confirmed'),
            OrderService::STATUS_PROCESSING => translate('Processing'),
            OrderService::STATUS_OUT_FOR_DELIVERY => translate('Out for delivery'),
            OrderService::STATUS_DELIVERED => translate('Delivered'),
            OrderService::STATUS_RETURNED => translate('Returned'),
            OrderService::STATUS_FAILED => translate('Failed to deliver'),
            OrderService::STATUS_CANCELED => translate('Canceled'),
        ];
    }

    protected function orderCustomerName(Model $order): string
    {
        if ($order->is_guest) {
            return $order->billing_address_data?->contact_person_name
                ?? $order->shipping_address_data?->contact_person_name
                ?? translate('Guest customer');
        }

        if ($order->customer === null) {
            return translate('Walk-in customer');
        }

        return trim($order->customer->f_name.' '.$order->customer->l_name);
    }

    protected function vendorOrderUrl(Model $order): ?string
    {
        $routeName = 'vendor.'.$order->business_module.'.orders.details';

        return Route::has($routeName) ? route($routeName, ['id' => $order->id]) : null;
    }
}
