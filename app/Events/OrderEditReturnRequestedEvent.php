<?php

namespace App\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

class OrderEditReturnRequestedEvent
{
    use Dispatchable;

    public const REASON_ORDER_NOT_FOUND = 'order_not_found';

    public const REASON_WALLET_CREDIT_FAILED = 'wallet_credit_failed';

    public const REASON_AMOUNT_CHANGED = 'return_amount_changed';

    public ?Model $order = null;

    public ?string $refusalReason = null;

    /** @param  array{edit_by: string, edited_user_id: int|string|null, edited_user_name: ?string}  $editor */
    public function __construct(
        public readonly int|string $orderId,
        public readonly mixed $amount,
        public readonly string $paymentMethod,
        public readonly ?string $paymentNote,
        public readonly array $editor,
    ) {}
}
