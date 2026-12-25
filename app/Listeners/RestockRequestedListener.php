<?php

namespace App\Listeners;

use App\Enums\BusinessModule;
use App\Events\RequestProductRestockEvent;
use App\Events\RestockRequestedEvent;
use App\Services\New\ProductService;
use App\Services\New\RestockProductCustomerService;
use App\Services\New\RestockProductService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class RestockRequestedListener
{
    private const AUTHOR_SUMMARY_COUNT_CAP = 100;

    public function __construct(
        private readonly RestockProductService $restockProductService,
        private readonly RestockProductCustomerService $restockProductCustomerService,
    ) {}

    public function handle(RestockRequestedEvent $event): void
    {
        $event->restockRequest = DB::transaction(fn (): ?Model => $this->createRestockRequest(
            productId: (int) $event->product->id,
            variant: $event->variant,
            customerId: $event->customerId,
        ));

        if ($event->restockRequest === null) {
            return;
        }

        $this->dispatchAuthorNotification(product: $event->product);
    }

    private function createRestockRequest(int $productId, ?string $variant, ?int $customerId): ?Model
    {
        $restockRequest = $this->restockProductService->firstOrCreateForVariant(productId: $productId, variant: $variant);
        $customerRequest = [
            'restock_product_id' => $restockRequest->id,
            'customer_id' => $customerId,
            'variant' => $variant,
        ];

        if ($this->restockProductCustomerService->findBy(params: $customerRequest) !== null) {
            return null;
        }

        $this->restockProductCustomerService->create(data: $customerRequest);
        $this->restockProductService->update(id: $restockRequest->id, data: ['updated_at' => now()]);

        return $restockRequest;
    }

    private function dispatchAuthorNotification(Model $product): void
    {
        $firebaseToken = $product->added_by === ProductService::ADDED_BY_SELLER
            ? $product->seller?->cm_firebase_token
            : null;

        if (blank($firebaseToken)) {
            return;
        }

        $notification = $this->buildAuthorNotification(
            summary: $this->restockProductService->getAuthorRestockSummary(
                addedBy: ProductService::ADDED_BY_SELLER,
                sellerId: (int) $product->user_id,
            ),
            firebaseToken: $firebaseToken,
        );

        if ($notification === []) {
            return;
        }

        event(new RequestProductRestockEvent(key: 'message_from_customer', data: $notification));
    }

    /** @return array<string, mixed> */
    private function buildAuthorNotification(array $summary, string $firebaseToken): array
    {
        if ($summary['product_count'] === 1) {
            $latest = $summary['latest'];
            $count = (int) ($latest?->restock_product_customers_count ?? 0);

            return [
                'title' => $latest?->product?->name ?? '',
                'body' => translate('This product has').' '
                    .($count < self::AUTHOR_SUMMARY_COUNT_CAP ? $count : '99+').' '
                    .translate('Restock request'),
                'image' => getStorageImages(path: $latest?->product?->thumbnail_full_url ?? '', type: 'product'),
                'firebase_token' => $firebaseToken,
                'business_module' => BusinessModule::RETAIL,
            ];
        }

        if ($summary['product_count'] > 1) {
            return [
                'title' => translate('Restock request'),
                'body' => ($summary['product_count'] < self::AUTHOR_SUMMARY_COUNT_CAP ? $summary['product_count'] : '99 +').' '
                    .translate('More products have restock request'),
                'image' => dynamicAsset(path: 'public/assets/back-end/img/icons/restock-request-icon.svg'),
                'firebase_token' => $firebaseToken,
                'business_module' => BusinessModule::RETAIL,
            ];
        }

        return [];
    }
}
