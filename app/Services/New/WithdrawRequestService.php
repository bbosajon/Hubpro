<?php

namespace App\Services\New;

use App\Contracts\AdvancedSearchLiveSource;
use App\Models\WithdrawRequest;
use App\Services\BaseService;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class WithdrawRequestService extends BaseService implements AdvancedSearchLiveSource
{
    public const APPROVAL_PENDING = 0;

    public const APPROVAL_APPROVED = 1;

    public const APPROVAL_DENIED = 2;

    public const STATUS_ALL = 'all';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_DENIED = 'denied';

    public const DISPLAY_ID_PREFIX = 'WR-';

    public const ADMIN_DISPLAY_ID_PREFIX = 'WD-';

    public const FILTER_DATE_RANGE = 'date_range';

    public const FILTER_HAS_DELIVERY_MAN = 'has_delivery_man';

    public const SORT_LATEST = 'latest';

    public const SORT_NEWEST_ID = 'newest-id';

    public const REQUEST_METHOD_TYPE_SYSTEM = 'system';

    private const AMOUNT_MATCH_TOLERANCE = 0.01;

    public function __construct(WithdrawRequest $withdrawRequest)
    {
        parent::__construct($withdrawRequest);
    }

    private function filteredQuery(array $filters): Builder
    {
        $dateRange = $filters[self::FILTER_DATE_RANGE] ?? [];
        $hasDeliveryMan = ! empty($filters[self::FILTER_HAS_DELIVERY_MAN]);
        unset($filters[self::FILTER_DATE_RANGE], $filters[self::FILTER_HAS_DELIVERY_MAN]);

        $query = $this->query()
            ->when($hasDeliveryMan, fn (Builder $builder) => $builder->whereNotNull('delivery_man_id'))
            ->when($dateRange, fn (Builder $builder) => $builder->whereBetween('created_at', $dateRange));

        return $this->applyFilters($query, $filters);
    }

    private function orWhereAmountMatches(Builder $query, float $amount): Builder
    {
        return $query->orWhereBetween('amount', [$amount - self::AMOUNT_MATCH_TOLERANCE, $amount + self::AMOUNT_MATCH_TOLERANCE]);
    }

    public function getVendorIdQuery(): Builder
    {
        return $this->model->newQuery()->whereNotNull('seller_id')->whereNull('delivery_man_id')->select('id');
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
        $query = $this->filteredQuery(filters: $filters)
            ->with($relations)
            ->withCount($withCount)
            ->when($searchValue, fn (Builder $builder) => $builder->where(function (Builder $inner) use ($searchValue): void {
                $likeValue = '%'.$this->escapeLikeWildcards($searchValue).'%';

                $inner->whereHas('seller', function (Builder $seller) use ($likeValue): void {
                    $seller->where('f_name', 'like', $likeValue)
                        ->orWhere('l_name', 'like', $likeValue)
                        ->orWhereRaw("CONCAT(f_name, ' ', l_name) LIKE ?", [$likeValue])
                        ->orWhereHas('shop', fn (Builder $shop) => $shop->where('name', 'like', $likeValue));
                })->orWhereHas('deliveryMan', function (Builder $deliveryMan) use ($likeValue): void {
                    $deliveryMan->where('f_name', 'like', $likeValue)
                        ->orWhere('l_name', 'like', $likeValue)
                        ->orWhereRaw("CONCAT(f_name, ' ', l_name) LIKE ?", [$likeValue]);
                })->when(is_numeric($searchValue), fn (Builder $amount) => $this->orWhereAmountMatches(query: $amount, amount: (float) $searchValue));
            }));

        match ($sortBy) {
            self::SORT_LATEST => $query->latest(),
            self::SORT_NEWEST_ID => $query->orderByDesc('id'),
            default => $query->latest(),
        };

        unset($filters[self::FILTER_DATE_RANGE], $filters[self::FILTER_HAS_DELIVERY_MAN]);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function getKeywordMatches(string $keyword, int $limit, array $relations = [], array $filters = []): Collection
    {
        if (! is_numeric($keyword)) {
            return new Collection;
        }

        return $this->filteredQuery(filters: $filters)
            ->with($relations)
            ->where(fn (Builder $amount) => $this->orWhereAmountMatches(query: $amount, amount: (float) $keyword))
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    public function find(mixed $id, array $relations = ['seller']): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->where($params)->first();
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $record = $this->findBy(params: $params, relations: []);

        return $record === null ? null : $this->update(id: $record->id, data: $data);
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create($this->withdrawRequestColumns($data));
    }

    public function update(mixed $id, array $data): ?Model
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return null;
        }

        $record->update($this->withdrawRequestColumns($data));

        return $record->refresh();
    }

    public function findPendingForDecision(mixed $id, array $params = []): ?Model
    {
        return $this->query()
            ->whereKey($id)
            ->where($params)
            ->where('approved', self::APPROVAL_PENDING)
            ->lockForUpdate()
            ->first();
    }

    public function updateStatus(mixed $id, int $status): bool
    {
        return (bool) $this->query()->where('id', $id)->update(['approved' => $status]);
    }

    public function updateWhere(array $params, array $data): int
    {
        return $this->query()->where($params)->update($data);
    }

    public function updateOrInsert(array $params, array $data): bool
    {
        return (bool) $this->query()->updateOrInsert($params, $data);
    }

    /** @return array{pending: int, approved: int, denied: int} */
    public function getStatusCounts(?string $searchValue = null, array $filters = []): array
    {
        $hasDeliveryMan = ! empty($filters[self::FILTER_HAS_DELIVERY_MAN]);
        unset($filters[self::FILTER_HAS_DELIVERY_MAN]);

        $query = $this->query()
            ->when($hasDeliveryMan, fn (Builder $builder) => $builder->whereNotNull('delivery_man_id'))
            ->when($searchValue, fn (Builder $builder) => $builder->whereHas('seller', function (Builder $seller) use ($searchValue): void {
                $likeValue = '%'.$this->escapeLikeWildcards($searchValue).'%';
                $seller->where('f_name', 'like', $likeValue)
                    ->orWhere('l_name', 'like', $likeValue);
            }));

        $this->applyFilters($query, $filters);

        $counts = $query->select('approved')
            ->selectRaw('count(*) as total')
            ->groupBy('approved')
            ->pluck('total', 'approved');

        return [
            self::STATUS_PENDING => (int) ($counts[self::APPROVAL_PENDING] ?? 0),
            self::STATUS_APPROVED => (int) ($counts[self::APPROVAL_APPROVED] ?? 0),
            self::STATUS_DENIED => (int) ($counts[self::APPROVAL_DENIED] ?? 0),
        ];
    }

    public function delete(mixed $id): bool
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return false;
        }

        return (bool) $record->delete();
    }

    public function exists(array $params): bool
    {
        return $this->query()->where($params)->exists();
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    /** @return array<string, mixed> */
    public function getWithdrawalMethodFields(Model $withdrawalMethod, array $methodInfo): array
    {
        $fields = ['method_name' => $withdrawalMethod->method_name];

        foreach (array_column($withdrawalMethod->method_fields ?? [], 'input_name') as $inputName) {
            if (array_key_exists($inputName, $methodInfo)) {
                $fields[$inputName] = $methodInfo[$inputName];
            }
        }

        return $fields;
    }

    private function withdrawRequestColumns(array $data): array
    {
        return array_filter([
            'seller_id' => $data['seller_id'] ?? null,
            'delivery_man_id' => $data['delivery_man_id'] ?? null,
            'admin_id' => $data['admin_id'] ?? null,
            'amount' => $data['amount'] ?? null,
            'withdrawal_method_id' => $data['withdrawal_method_id'] ?? null,
            'withdrawal_method_fields' => $data['withdrawal_method_fields'] ?? null,
            'transaction_note' => $data['transaction_note'] ?? null,
            'approved' => isset($data['approved']) ? (int) $data['approved'] : null,
            'request_method_type' => $data['request_method_type'] ?? null,
        ], static fn ($value) => $value !== null);
    }

    public function chunkForLedgerBackfill(Closure $callback, int $chunkSize = 200): void
    {
        $this->query()->chunkById($chunkSize, $callback);
    }

    public function getForLedgerBackfill(int $afterId, int $limit): Collection
    {
        return $this->query()
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }
}
