<?php

namespace App\Rules;

use App\Services\New\ProductRetailService;
use App\Services\New\StorageService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Request;

class OwnedDigitalFile implements ValidationRule
{
    private const VENDOR_ROUTE_PREFIX = 'vendor.';

    public function __construct(
        private readonly Request $request,
        private readonly StorageService $storageService,
        private readonly ProductRetailService $productService,
        private readonly ?int $productId = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (blank($value)) {
            return;
        }

        [$ownerType, $ownerId] = $this->owner();
        $fileName = (string) $value;

        $isOwned = $this->storageService->isDigitalFileOwnedBy(fileName: $fileName, ownerType: $ownerType, ownerId: $ownerId)
            || $this->productService->isDigitalFileUsableBy(fileName: $fileName, addedBy: $ownerType, userId: $ownerId, productId: $this->productId);

        if (! $isOwned) {
            $fail(translate('This digital file does not belong to you. Upload the file again.'));
        }
    }

    private function owner(): array
    {
        $seller = $this->request->attributes->get('seller');

        if ($seller === null && str_starts_with((string) $this->request->route()?->getName(), self::VENDOR_ROUTE_PREFIX)) {
            $seller = auth('seller')->user();
        }

        return $seller === null
            ? [StorageService::OWNER_ADMIN, 0]
            : [StorageService::OWNER_SELLER, (int) $seller->id];
    }
}
