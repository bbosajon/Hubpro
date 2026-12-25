<?php

namespace Modules\Courier\app\Events;

use Illuminate\Foundation\Events\Dispatchable;

class ShipmentCodRemitted
{
    use Dispatchable;

    public function __construct(
        public readonly string $consignmentId,
        public readonly float $amount,
        public readonly string $remittedAt,
        public readonly ?string $hostOrderReference = null,
        public readonly ?string $businessModule = null,
    ) {}
}
