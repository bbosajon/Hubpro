<?php

namespace App\Services\New\Ledger;

use App\Models\LedgerOutbox;
use App\Services\BaseService;
use App\Utils\RequestMemo;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class LedgerOutboxService extends BaseService
{
    public const FILTER_STUCK = 'stuck';

    public const STUCK_ATTEMPTS = 5;

    public const MAX_BACKOFF_MINUTES = 60;

    public const ERROR_MAX_LENGTH = 2000;

    public const FIRST_RETRY_DELAY_MINUTES = 1;

    private const TABLE_EXISTS_MEMO_KEY = 'ledger-outbox:table-exists';

    public function __construct(LedgerOutbox $ledgerOutbox)
    {
        parent::__construct($ledgerOutbox);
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
            ->when($searchValue, fn (Builder $builder) => $builder->where(function (Builder $inner) use ($searchValue): void {
                $inner->where('source_id', $searchValue)->orWhere('event', 'like', '%'.$this->escapeLikeWildcards($searchValue).'%');
            }))
            ->when($filters[self::FILTER_STUCK] ?? false, fn (Builder $builder) => $this->applyStuckScope(query: $builder))
            ->latest('id');

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: $dataLimit, page: $page)->appends($this->listQueryString(searchValue: $searchValue, filters: $filters));
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function count(array $filters = []): int
    {
        return $this->query()
            ->when($filters[self::FILTER_STUCK] ?? false, fn (Builder $builder) => $this->applyStuckScope(query: $builder))
            ->count();
    }

    public function getIdempotencyKey(string $event, string $sourceId): string
    {
        return $event.':'.$sourceId;
    }

    public function isAvailable(): bool
    {
        return RequestMemo::remember(key: self::TABLE_EXISTS_MEMO_KEY, resolver: fn (): bool => Schema::hasTable($this->model->getTable()));
    }

    /** @return array{id: int, revision: int}|null */
    public function enqueue(string $observer, string $event, string $sourceId, array $payload = []): ?array
    {
        if (! $this->isAvailable()) {
            return null;
        }

        $idempotencyKey = $this->getIdempotencyKey(event: $event, sourceId: $sourceId);
        $now = now();
        $firstRetryAt = $now->copy()->addMinutes(self::FIRST_RETRY_DELAY_MINUTES);

        $this->query()->upsert(
            values: [[
                'observer' => $observer,
                'event' => $event,
                'source_id' => $sourceId,
                'idempotency_key' => $idempotencyKey,
                'payload' => json_encode($payload),
                'revision' => 1,
                'attempts' => 0,
                'next_attempt_at' => $firstRetryAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            uniqueBy: ['idempotency_key'],
            update: [
                'observer' => $observer,
                'payload',
                'revision' => DB::raw('`revision` + 1'),
                'attempts' => DB::raw('IF(`posted_at` IS NULL, `attempts`, 0)'),
                'last_error' => DB::raw('IF(`posted_at` IS NULL, `last_error`, NULL)'),
                'next_attempt_at' => $firstRetryAt,
                'posted_at' => null,
                'updated_at' => $now,
            ],
        );

        $entry = $this->query()->where('idempotency_key', $idempotencyKey)->first(['id', 'revision']);

        return ['id' => (int) $entry->id, 'revision' => (int) $entry->revision];
    }

    public function hasDueEntries(): bool
    {
        return $this->query()
            ->whereNull('posted_at')
            ->where('next_attempt_at', '<=', now())
            ->exists();
    }

    /** @return array<int, array{id: int, revision: int, observer: string}> */
    public function getDueEntries(int $limit): array
    {
        return $this->query()
            ->whereNull('posted_at')
            ->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')
            ->limit($limit)
            ->get(['id', 'revision', 'observer'])
            ->map(fn (Model $entry): array => ['id' => (int) $entry->id, 'revision' => (int) $entry->revision, 'observer' => (string) $entry->observer])
            ->all();
    }

    public function markPosted(int $id, int $revision): bool
    {
        return $this->query()
            ->whereKey($id)
            ->where('revision', $revision)
            ->whereNull('posted_at')
            ->update(['posted_at' => now(), 'last_error' => null, 'updated_at' => now()]) === 1;
    }

    public function markFailed(int $id, int $revision, string $error): bool
    {
        $entry = $this->query()->whereKey($id)->where('revision', $revision)->whereNull('posted_at')->first(['id', 'attempts']);

        if ($entry === null) {
            return false;
        }

        $attempts = (int) $entry->attempts + 1;

        return $this->query()
            ->whereKey($id)
            ->where('revision', $revision)
            ->whereNull('posted_at')
            ->update([
                'attempts' => $attempts,
                'last_error' => Str::limit($error, self::ERROR_MAX_LENGTH),
                'next_attempt_at' => now()->addMinutes($this->getBackoffMinutes(attempts: $attempts)),
                'updated_at' => now(),
            ]) === 1;
    }

    public function getBackoffMinutes(int $attempts): int
    {
        return min(2 ** max(0, $attempts - 1), self::MAX_BACKOFF_MINUTES);
    }

    private function applyStuckScope(Builder $query): Builder
    {
        return $query->whereNull('posted_at')->where('attempts', '>=', self::STUCK_ATTEMPTS);
    }
}
