<?php

namespace App\Events;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Events\Dispatchable;

class BusinessModuleParticipantsRequestedEvent
{
    use Dispatchable;

    public const PARTICIPANT_VENDOR = 'vendor';

    public const PARTICIPANT_CUSTOMER = 'customer';

    public ?Builder $participantIdQuery = null;

    public function __construct(
        public readonly string $businessModule,
        public readonly string $participantType,
    ) {}
}
