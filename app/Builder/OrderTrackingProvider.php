<?php

namespace App\Builder;

use App\Services\New\OrderService;
use Modules\Builder\app\Contracts\OrderTrackingProvider as OrderTrackingProviderContract;
use Modules\Builder\app\ValueObjects\StorefrontScope;

class OrderTrackingProvider implements OrderTrackingProviderContract
{
    public function __construct(
        private OrderProvider $orderFormatter,
        private readonly OrderService $orderService,
    ) {}

    public function track(
        ?StorefrontScope $scope,
        int $orderId,
        ?string $contactNumber,
        ?int $customerId,
    ): ?array {
        $order = $this->orderService->findForStorefrontOwner(
            id: $orderId,
            customerId: $customerId,
            guestPhone: $contactNumber ? trim($contactNumber) : null,
            sellerId: $scope?->tenantId,
            relations: ['details.product', 'details.productAllStatus', 'deliveryMan', 'seller.shop'],
        );

        return $order ? $this->orderFormatter->formatOrder($order) : null;
    }
}
