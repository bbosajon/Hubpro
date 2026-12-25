<?php

namespace App\Http\Controllers\Vendor\POS;

use App\Http\Controllers\Shared\Pos\PosBaseController as SharedPosBaseController;
use App\Services\New\ProductRetailService;
use Illuminate\Database\Eloquent\Model;

abstract class PosBaseController extends SharedPosBaseController
{
    protected function getVendorId(): int
    {
        return (int) auth('seller')->id();
    }

    protected function getCartProductFilters(): array
    {
        return ['added_by' => ProductRetailService::ADDED_BY_SELLER, 'seller_id' => $this->getVendorId()];
    }

    protected function findVendorProduct(mixed $id, array $relations = [], array $withCount = []): ?Model
    {
        return $this->retailProductService->findSellerProductBy(
            sellerId: $this->getVendorId(),
            filters: ['id' => $id],
            relations: $relations,
            withCount: $withCount,
        );
    }
}
