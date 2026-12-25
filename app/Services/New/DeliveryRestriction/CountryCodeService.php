<?php

namespace App\Services\New\DeliveryRestriction;

use App\Enums\CacheGroup;
use App\Models\DeliveryCountryCode;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use Illuminate\Support\Collection;

class CountryCodeService extends BaseService
{
    private const ALLOWED_CODES_CACHE_KEY = 'delivery-country-codes.allowed';

    public function __construct(DeliveryCountryCode $deliveryCountryCode)
    {
        parent::__construct($deliveryCountryCode);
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
        $countries = $this->getCachedAllowedCountries();

        if ($searchValue !== null && $searchValue !== '') {
            $countries = $countries->filter(
                static fn (array $country): bool => stripos($country['name'], $searchValue) !== false
                    || strcasecmp($country['code'], $searchValue) === 0
            );
        }

        return $countries->sortBy('name')->values();
    }

    public function isAllowed(string $countryName): bool
    {
        return $this->getCachedAllowedCountries()
            ->contains(static fn (array $country): bool => strcasecmp($country['name'], $countryName) === 0);
    }

    /**
     * @return Collection<int, array{code: string, name: string}>
     */
    public function getCachedAllowedCountries(): Collection
    {
        $namesByCode = collect(COUNTRIES)->pluck('name', 'code');

        $allowedCodes = AppCache::remember(
            group: CacheGroup::SHIPPING,
            key: self::ALLOWED_CODES_CACHE_KEY,
            build: fn (): array => $this->query()->pluck('country_code')->all(),
        );

        return collect($allowedCodes)
            ->filter(static fn (string $code): bool => $namesByCode->has($code))
            ->map(static fn (string $code): array => [
                'code' => $code,
                'name' => $namesByCode[$code],
            ])
            ->values();
    }
}
