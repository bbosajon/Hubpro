<?php

namespace App\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

class RestockRequestedEvent
{
    use Dispatchable;

    public ?Model $restockRequest = null;

    public function __construct(
        public readonly Model $product,
        public readonly ?string $variant,
        public readonly ?int $customerId,
    ) {}
}
