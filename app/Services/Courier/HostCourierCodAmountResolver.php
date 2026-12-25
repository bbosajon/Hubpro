<?php

namespace App\Services\Courier;

use App\Contracts\BusinessModuleServiceResolver;
use App\Services\New\CurrencyService;
use App\Services\New\OrderService;
use Illuminate\Database\Eloquent\Model;
use Modules\Courier\app\Contracts\CourierCodAmountResolver;

class HostCourierCodAmountResolver implements CourierCodAmountResolver
{
    private const ORDER_RELATIONS = ['latestEditHistory'];

    private const ORDER_AMOUNT_COLUMN = 'order_amount';

    private const BUSINESS_MODULE_COLUMN = 'business_module';

    /** @var array<string, ?Model> */
    private array $orders = [];

    public function __construct(
        private readonly OrderService $orderService,
        private readonly CurrencyService $currencyService,
        private readonly BusinessModuleServiceResolver $businessModuleServiceResolver,
    ) {}

    public function resolveCodAmount(?string $hostOrderReference, ?string $currency = null, ?int $decimals = null): ?float
    {
        $order = $this->findOrder(hostOrderReference: $hostOrderReference);

        return $order === null ? null : $this->convertBaseAmount(
            amount: $this->orderServiceFor(order: $order)->getCourierCodBaseAmount(order: $order),
            currency: $currency,
            decimals: $decimals,
        );
    }

    public function resolveOrderValue(?string $hostOrderReference, ?string $currency = null, ?int $decimals = null): ?float
    {
        $order = $this->findOrder(hostOrderReference: $hostOrderReference);

        return $order === null ? null : $this->convertBaseAmount(
            amount: (float) ($order[self::ORDER_AMOUNT_COLUMN] ?? 0),
            currency: $currency,
            decimals: $decimals,
        );
    }

    public function canCollectIn(?string $currency): bool
    {
        return $currency === null || $this->currencyService->convertBaseAmount(amount: 0.0, currencyCode: $currency) !== null;
    }

    private function convertBaseAmount(float $amount, ?string $currency, ?int $decimals): ?float
    {
        $converted = $this->currencyService->convertBaseAmount(amount: $amount, currencyCode: $currency);

        return $converted === null ? null : roundMoney(value: $converted, decimals: $decimals ?? currencyDecimalPlaces());
    }

    private function findOrder(?string $hostOrderReference): ?Model
    {
        if ($hostOrderReference === null || $hostOrderReference === '') {
            return null;
        }

        if (! array_key_exists($hostOrderReference, $this->orders)) {
            $this->orders[$hostOrderReference] = $this->orderService->findInAnyBusinessModule(id: $hostOrderReference, relations: self::ORDER_RELATIONS);
        }

        return $this->orders[$hostOrderReference];
    }

    private function orderServiceFor(Model $order): OrderService
    {
        $businessModuleOrderService = $this->businessModuleServiceResolver->resolve(
            businessModule: (string) $order[self::BUSINESS_MODULE_COLUMN],
            service: OrderService::class,
        );

        return $businessModuleOrderService instanceof OrderService ? $businessModuleOrderService : $this->orderService;
    }
}
