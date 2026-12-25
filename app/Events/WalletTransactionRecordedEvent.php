<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class WalletTransactionRecordedEvent
{
    use Dispatchable;

    public ?string $postingResult = null;

    public function __construct(public readonly array $entry) {}
}
