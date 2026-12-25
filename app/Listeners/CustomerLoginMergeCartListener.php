<?php

namespace App\Listeners;

use App\Services\New\CartService;
use Illuminate\Auth\Events\Login;

class CustomerLoginMergeCartListener
{
    private const CUSTOMER_GUARD = 'customer';

    private const GUEST_ID_SESSION_KEY = 'guest_id';

    public function __construct(private readonly CartService $cartService) {}

    public function handle(Login $event): void
    {
        if ($event->guard !== self::CUSTOMER_GUARD || ! session()->has(self::GUEST_ID_SESSION_KEY)) {
            return;
        }

        $this->cartService->moveGuestCartToCustomer(
            guestId: session(self::GUEST_ID_SESSION_KEY),
            customerId: (int) $event->user->id,
        );
    }
}
