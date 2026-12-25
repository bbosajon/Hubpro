<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class DigitalProductFileReleasedEvent
{
    use Dispatchable;

    public function __construct(
        public readonly string $fileName,
        public readonly int $productId,
    ) {}
}
