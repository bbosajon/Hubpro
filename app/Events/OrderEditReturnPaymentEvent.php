<?php

namespace App\Events;

use App\Traits\OrderNotificationPayloadTrait;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class OrderEditReturnPaymentEvent
{
    use Dispatchable, OrderNotificationPayloadTrait, SerializesModels;

    public ?object $notification = null;

    public readonly ?array $data;

    public function __construct(
        ?object $notification = null,
        public readonly ?string $email = null,
        ?array $data = null,
    ) {
        $this->storeOrderPayload(notification: $notification, data: $data);
    }
}
