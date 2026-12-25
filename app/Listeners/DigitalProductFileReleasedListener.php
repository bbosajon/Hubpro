<?php

namespace App\Listeners;

use App\Events\DigitalProductFileReleasedEvent;
use App\Services\New\OrderDetailService;
use App\Services\New\ProductRetailService;
use App\Services\New\StorageService;
use App\Utils\DigitalFileStorage;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

class DigitalProductFileReleasedListener implements ShouldHandleEventsAfterCommit
{
    public function __construct(
        private readonly ProductRetailService $productRetailService,
        private readonly OrderDetailService $orderDetailService,
        private readonly StorageService $storageService,
    ) {}

    public function handle(DigitalProductFileReleasedEvent $event): void
    {
        $product = $this->productRetailService->findUnscoped(id: $event->productId);

        $isKept = $product === null
            || $this->productRetailService->isDigitalFileInUse(fileName: $event->fileName)
            || $this->orderDetailService->isDigitalFileInPaidOrder(fileName: $event->fileName, productId: $event->productId)
            || $this->storageService->isDigitalFileRegisteredToAnotherOwner(
                fileName: $event->fileName,
                ownerType: (string) $product->added_by,
                ownerId: $product->added_by === ProductRetailService::ADDED_BY_SELLER ? (int) $product->user_id : 0,
            );

        if ($isKept) {
            return;
        }

        DigitalFileStorage::delete(fileName: $event->fileName);
        $this->storageService->forgetDigitalFileOwner(fileName: $event->fileName);
    }
}
