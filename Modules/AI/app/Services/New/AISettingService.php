<?php

namespace Modules\AI\app\Services\New;

use App\Enums\CacheGroup;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Modules\AI\app\Models\AISetting;

class AISettingService extends BaseService
{
    private const ACTIVE_PROVIDER_SUMMARY_CACHE_KEY = 'ai-settings.active-provider';

    public const SORT_LATEST = 'latest';

    public const SORT_NAME_ASC = 'a-z';

    /** @var array<string, mixed> */
    private const DEFAULT_CONFIGURATION = [
        'ai_name' => 'OpenAI',
        'api_key' => '',
        'organization_id' => '',
        'image_upload_limit' => 0,
        'generate_limit' => 0,
        'customer_generate_limit' => 0,
        'customer_image_upload_limit' => 0,
        'status' => 0,
    ];

    public function __construct(AISetting $aiSetting)
    {
        parent::__construct($aiSetting);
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
            ->when($searchValue, fn (Builder $builder) => $builder->where('ai_name', 'like', "%{$searchValue}%"));

        match ($sortBy) {
            self::SORT_LATEST => $query->latest(),
            self::SORT_NAME_ASC => $query->orderBy('ai_name'),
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
        return $this->query()->with($relations)->where($params)->first();
    }

    public function hasActiveProvider(): bool
    {
        return $this->query()
            ->where('status', 1)
            ->whereNotNull('api_key')
            ->where('api_key', '!=', '')
            ->exists();
    }

    public function getCachedActiveProviderSummary(): ?array
    {
        return AppCache::remember(
            group: CacheGroup::SETTINGS,
            key: self::ACTIVE_PROVIDER_SUMMARY_CACHE_KEY,
            build: function (): ?array {
                $provider = $this->query()
                    ->where('status', 1)
                    ->whereNotNull('api_key')
                    ->where('api_key', '!=', '')
                    ->first();

                return $provider === null ? null : ['id' => $provider->id, 'ai_name' => $provider->ai_name];
            },
        );
    }

    public function getActiveProvider(): ?AISetting
    {
        $summary = $this->getCachedActiveProviderSummary();

        return $summary === null ? null : $this->find(id: $summary['id']);
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $record = $this->findBy(params: $params, relations: []);

        return $record === null ? null : $this->update(id: $record->id, data: $data);
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create($data + self::DEFAULT_CONFIGURATION);
    }

    public function update(mixed $id, array $data): ?Model
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return null;
        }

        $record->update($data);

        return $record->refresh();
    }

    public function updateStatus(mixed $id, bool $status): bool
    {
        $updated = (bool) $this->query()->where('id', $id)->update(['status' => $status]);

        AppCache::forgetGroup(CacheGroup::SETTINGS);

        return $updated;
    }

    public function updateWhere(array $params, array $data): int
    {
        $affected = $this->query()->where($params)->update($data);

        AppCache::forgetGroup(CacheGroup::SETTINGS);

        return $affected;
    }

    public function updateOrInsert(array $params, array $data): bool
    {
        $result = (bool) $this->query()->updateOrInsert($params, $data);

        AppCache::forgetGroup(CacheGroup::SETTINGS);

        return $result;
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
}
