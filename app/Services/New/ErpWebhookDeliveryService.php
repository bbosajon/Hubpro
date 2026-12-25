<?php

namespace App\Services\New;

use App\Models\ErpWebhookDelivery;
use App\Services\BaseService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class ErpWebhookDeliveryService extends BaseService
{
    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    public function __construct(ErpWebhookDelivery $erpWebhookDelivery)
    {
        parent::__construct($erpWebhookDelivery);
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
            ->when($searchValue, fn ($builder) => $builder->where('idempotency_key', 'like', "%{$searchValue}%"))
            ->latest('id');

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        $query = $this->query()->with($relations);

        $this->applyFilters($query, $params);

        return $query->first();
    }

    public function exists(array $params): bool
    {
        return $this->query()->where($params)->exists();
    }

    public function recordDelivered(int $tokenId, string $idempotencyKey, string $event, string $modelType, int $modelId, int $attempts, ?int $httpStatus): bool
    {
        return $this->record(
            tokenId: $tokenId,
            idempotencyKey: $idempotencyKey,
            event: $event,
            modelType: $modelType,
            modelId: $modelId,
            status: self::STATUS_DELIVERED,
            attempts: $attempts,
            httpStatus: $httpStatus,
            error: null,
        );
    }

    public function recordFailed(int $tokenId, string $idempotencyKey, string $event, string $modelType, int $modelId, int $attempts, ?int $httpStatus, ?string $error): bool
    {
        return $this->record(
            tokenId: $tokenId,
            idempotencyKey: $idempotencyKey,
            event: $event,
            modelType: $modelType,
            modelId: $modelId,
            status: self::STATUS_FAILED,
            attempts: $attempts,
            httpStatus: $httpStatus,
            error: $error,
        );
    }

    private function record(int $tokenId, string $idempotencyKey, string $event, string $modelType, int $modelId, string $status, int $attempts, ?int $httpStatus, ?string $error): bool
    {
        $isDelivered = $status === self::STATUS_DELIVERED;

        $this->query()->updateOrCreate(
            ['erp_api_token_id' => $tokenId, 'idempotency_key' => $idempotencyKey],
            [
                'event' => $event,
                'model_type' => $modelType,
                'model_id' => $modelId,
                'status' => $status,
                'attempts' => $attempts,
                'http_status' => $httpStatus,
                'error' => $error === null ? null : mb_substr($error, 0, 1000),
                'delivered_at' => $isDelivered ? now() : null,
            ],
        );

        return true;
    }
}
