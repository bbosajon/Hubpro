<?php

namespace App\Builder;

use App\Services\New\CustomerService;
use Modules\Builder\app\Contracts\PushNotificationProvider as PushNotificationProviderContract;

class PushNotificationProvider implements PushNotificationProviderContract
{
    public function __construct(private readonly CustomerService $customerService) {}

    public function storeCustomerToken(int $customerId, string $token): void
    {
        $this->customerService->updateWhere(params: ['id' => $customerId], data: ['cm_firebase_token' => $token]);
    }

    public function clearCustomerToken(int $customerId): void
    {
        $this->customerService->updateWhere(params: ['id' => $customerId], data: ['cm_firebase_token' => null]);
    }
}
