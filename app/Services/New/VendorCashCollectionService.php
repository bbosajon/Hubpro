<?php

namespace App\Services\New;

use App\Models\VendorCashCollection;
use App\Services\BaseService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;

class VendorCashCollectionService extends BaseService
{
    public function __construct(VendorCashCollection $vendorCashCollection)
    {
        parent::__construct($vendorCashCollection);
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
    ): LengthAwarePaginator {
        return $this->applyFilters(query: $this->query(), filters: $filters)
            ->with($relations)
            ->withCount($withCount)
            ->latest()
            ->paginate(perPage: (int) $dataLimit, page: $page);
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create($data);
    }
}
