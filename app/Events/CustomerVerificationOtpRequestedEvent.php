<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class CustomerVerificationOtpRequestedEvent
{
    use Dispatchable;

    public bool $isSent = false;

    public int $resendAfter = 0;

    public function __construct(
        public readonly string $identity,
        public readonly string $channel,
        public readonly string $customerName = '',
    ) {}
}
