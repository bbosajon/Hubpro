<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class CustomerBlockedEvent
{
    use Dispatchable;

    public function __construct(
        public readonly int $customerId,
        public readonly array $deviceTokens,
        public readonly ?string $language,
    ) {}
}
