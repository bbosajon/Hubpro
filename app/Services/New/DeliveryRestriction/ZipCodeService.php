<?php

namespace App\Services\New\DeliveryRestriction;

use App\Enums\CacheGroup;
use App\Models\DeliveryZipCode;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use Illuminate\Support\Collection;

class ZipCodeService extends BaseService
{
    private const ALLOWED_ZIP_CODES_CACHE_KEY = 'delivery-zip-codes.allowed';

    public function __construct(DeliveryZipCode $deliveryZipCode)
    {
        parent::__construct($deliveryZipCode);
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
    ): Collection {
        $zipCodes = collect($this->getCachedAllowedZipCodes());

        if ($searchValue !== null && $searchValue !== '') {
            $zipCodes = $zipCodes->filter(
                static fn (string $zipCode): bool => stripos($zipCode, $searchValue) !== false
            );
        }

        return $zipCodes->sort()->values();
    }

    public function isAllowed(string $zipCode): bool
    {
        return in_array($zipCode, $this->getCachedAllowedZipCodes(), true);
    }

    /**
     * @return array<int, string>
     */
    public function getCachedAllowedZipCodes(): array
    {
        return AppCache::remember(
            group: CacheGroup::SHIPPING,
            key: self::ALLOWED_ZIP_CODES_CACHE_KEY,
            build: fn (): array => $this->query()->pluck('zipcode')->all(),
        );
    }
}
