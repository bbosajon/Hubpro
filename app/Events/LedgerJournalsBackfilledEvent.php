<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

class LedgerJournalsBackfilledEvent
{
    use Dispatchable;

    public function __construct(
        public readonly array $journalIds,
    ) {}
}
