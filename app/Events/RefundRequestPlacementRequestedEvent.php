<?php

namespace App\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

class RefundRequestPlacementRequestedEvent
{
    use Dispatchable;

    public ?Model $refundRequest = null;

    public ?Model $orderDetail = null;

    public ?string $failureReason = null;

    /** @param array<int, array{image_name: string, storage: string}> $images */
    public function __construct(
        public readonly int|string $orderDetailId,
        public readonly int|string $customerId,
        public readonly ?string $refundReason,
        public readonly array $images,
        public readonly mixed $refundDayLimit,
    ) {}
}
