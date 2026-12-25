<?php

namespace App\Services\New;

use App\Models\VendorTaxReport;
use App\Services\BaseService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class VendorTaxReportService extends BaseService
{
    public function __construct(VendorTaxReport $vendorTaxReport)
    {
        parent::__construct($vendorTaxReport);
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
    ): Collection|LengthAwarePaginator {
        $query = $this->query()
            ->with($relations)
            ->withCount($withCount)
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        $query = $this->query()->with($relations);

        $this->applyFilters($query, $params);

        return $query->first();
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create($data);
    }

    public function update(mixed $id, array $data): ?Model
    {
        $report = $this->query()->find($id);
        $report?->update($data);

        return $report;
    }

    public function delete(mixed $id): bool
    {
        return (bool) $this->query()->whereKey($id)->delete();
    }

    public function deleteBy(array $params): int
    {
        $query = $this->query();

        $this->applyFilters($query, $params);

        return $query->delete();
    }

    public function updateOrInsert(array $params, array $data): bool
    {
        $report = $this->query()->updateOrCreate($params, $data);
        $report->touch();

        return true;
    }
}
