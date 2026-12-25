<?php

namespace App\Services\New;

use App\Events\DeliveryManCashCollectedEvent;
use App\Events\DeliveryManEarningSettledEvent;
use App\Models\DeliveryManTransaction;
use App\Services\BaseService;
use App\Services\New\Ledger\LedgerPostingService;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Ramsey\Uuid\Uuid;

class DeliveryManTransactionService extends BaseService
{
    public const TYPE_CASH_IN_HAND = 'cash_in_hand';

    public const USER_TYPE_ADMIN = 'admin';

    public const USER_TYPE_SELLER = 'seller';

    public const FILTER_DATE_RANGE = 'date_range';

    public const SORT_LATEST = 'latest';

    public const SORT_OLDEST = 'oldest';

    public function __construct(DeliveryManTransaction $deliveryManTransaction)
    {
        parent::__construct($deliveryManTransaction);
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
        $dateRange = $filters[self::FILTER_DATE_RANGE] ?? [];
        unset($filters[self::FILTER_DATE_RANGE]);

        $query = $this->query()
            ->with($relations)
            ->withCount($withCount)
            ->when($dateRange, fn (Builder $builder) => $builder->whereBetween('created_at', $dateRange));

        match ($sortBy) {
            self::SORT_OLDEST => $query->oldest(),
            default => $query->latest(),
        };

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

    public function recordCashCollection(int $deliveryManId, int $collectorId, string $collectorType, float $amount): void
    {
        $transactionId = Uuid::uuid4()->toString();

        DeliveryManCashCollectedEvent::dispatch([
            'id' => $transactionId,
            'transaction_id' => $transactionId,
            'delivery_man_id' => $deliveryManId,
            'amount' => (string) $amount,
            'collected_by' => $collectorType === self::USER_TYPE_ADMIN ? LedgerPostingService::OWNER_ADMIN : LedgerPostingService::OWNER_VENDOR,
            'collector_id' => $collectorId,
            'collected_at' => (string) now(),
        ]);
    }

    public function recordEarningSettlement(int $deliveryManId, int $settlerId, string $settlerType, string $amount): void
    {
        DeliveryManEarningSettledEvent::dispatch([
            'id' => Uuid::uuid4()->toString(),
            'delivery_man_id' => $deliveryManId,
            'amount' => $amount,
            'settled_by' => $settlerType === self::USER_TYPE_ADMIN ? LedgerPostingService::OWNER_ADMIN : LedgerPostingService::OWNER_VENDOR,
            'settler_id' => $settlerId,
            'settled_at' => (string) now(),
        ]);
    }

    public function sumCredit(array $filters = []): float
    {
        $query = $this->query();

        $this->applyFilters($query, $filters);

        return (float) $query->sum('credit');
    }

    public function chunkCashCollectionsForLedgerBackfill(Closure $callback, int $chunkSize = 200): void
    {
        $this->query()
            ->where('transaction_type', self::TYPE_CASH_IN_HAND)
            ->chunkById($chunkSize, $callback);
    }

    public function getForLedgerBackfill(int $afterId, int $limit): Collection
    {
        return $this->query()->where('transaction_type', self::TYPE_CASH_IN_HAND)
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }
}
