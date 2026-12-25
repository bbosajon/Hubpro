<?php

namespace Modules\Courier\app\Services;

use Modules\Courier\app\Contracts\CourierCodAmountResolver;

class RequestedCodAmountResolver implements CourierCodAmountResolver
{
    public function resolveCodAmount(?string $hostOrderReference, ?string $currency = null, ?int $decimals = null): ?float
    {
        return null;
    }

    public function resolveOrderValue(?string $hostOrderReference, ?string $currency = null, ?int $decimals = null): ?float
    {
        return null;
    }

    public function canCollectIn(?string $currency): bool
    {
        return true;
    }
}
