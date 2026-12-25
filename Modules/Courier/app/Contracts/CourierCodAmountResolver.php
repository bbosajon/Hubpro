<?php

namespace Modules\Courier\app\Contracts;

interface CourierCodAmountResolver
{
    public function resolveCodAmount(?string $hostOrderReference, ?string $currency = null, ?int $decimals = null): ?float;

    public function resolveOrderValue(?string $hostOrderReference, ?string $currency = null, ?int $decimals = null): ?float;

    public function canCollectIn(?string $currency): bool;
}
