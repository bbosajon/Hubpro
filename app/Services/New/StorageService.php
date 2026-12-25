<?php

namespace App\Services\New;

use App\Models\Storage;
use App\Services\BaseService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class StorageService extends BaseService
{
    public const DATA_TYPE_DIGITAL_PRODUCT_VARIATION = 'App\Models\DigitalProductVariation';

    public const DATA_TYPE_ORDER_DETAIL = 'App\Models\OrderDetail';

    public const OWNER_ADMIN = 'admin';

    public const OWNER_SELLER = 'seller';

    private const DATA_TYPE_DIGITAL_FILE_OWNER = 'digital_file_owner:';

    private const DIGITAL_FILE_KEYS = [
        self::DATA_TYPE_DIGITAL_PRODUCT_VARIATION => 'file',
        self::DATA_TYPE_ORDER_DETAIL => 'digital_file_after_sell',
    ];

    public function __construct(Storage $storage)
    {
        parent::__construct($storage);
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
        $query = $this->query()->with($relations)->withCount($withCount);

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

    public function markDigitalFilesPrivate(string $publicType, string $privateType): int
    {
        $updated = 0;

        foreach (self::DIGITAL_FILE_KEYS as $dataType => $key) {
            $updated += $this->query()
                ->where(['data_type' => $dataType, 'key' => $key, 'value' => $publicType])
                ->update(['value' => $privateType]);
        }

        return $updated;
    }

    public function recordDigitalFileOwner(string $fileName, string $ownerType, int $ownerId, string $storageType): bool
    {
        return $this->query()->toBase()->updateOrInsert(
            ['data_type' => self::DATA_TYPE_DIGITAL_FILE_OWNER.$ownerType, 'data_id' => $ownerId, 'key' => $fileName],
            ['value' => $storageType, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    public function isDigitalFileOwnedBy(string $fileName, string $ownerType, int $ownerId): bool
    {
        return $this->query()
            ->where(['data_type' => self::DATA_TYPE_DIGITAL_FILE_OWNER.$ownerType, 'data_id' => $ownerId, 'key' => $fileName])
            ->exists();
    }

    public function isDigitalFileRegisteredToAnotherOwner(string $fileName, string $ownerType, int $ownerId): bool
    {
        return $this->query()
            ->where('data_type', 'like', self::DATA_TYPE_DIGITAL_FILE_OWNER.'%')
            ->where('key', $fileName)
            ->where(fn ($query) => $query->where('data_type', '!=', self::DATA_TYPE_DIGITAL_FILE_OWNER.$ownerType)->orWhere('data_id', '!=', $ownerId))
            ->exists();
    }

    public function forgetDigitalFileOwner(string $fileName): int
    {
        return $this->query()
            ->where('data_type', 'like', self::DATA_TYPE_DIGITAL_FILE_OWNER.'%')
            ->where('key', $fileName)
            ->delete();
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        $this->applyFilters($query, $filters);

        return $query->count();
    }
}
