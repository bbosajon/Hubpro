<?php

namespace App\Services\Courier;

use App\Contracts\AdvancedSearchValueResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class OrderTrackingCodeResolver implements AdvancedSearchValueResolver
{
    public function resolveValues(Collection $models): array
    {
        $courierService = courierService();

        if ($courierService === null || $models->isEmpty()) {
            return [];
        }

        $trackingCodes = $courierService->getTrackingCodesForHostOrders(
            hostOrderReferences: $models->map(fn (Model $order): string => (string) $order->getKey())->all(),
        );

        return array_map(fn (array $codes): array => [self::CODES => $codes], $trackingCodes);
    }
}
