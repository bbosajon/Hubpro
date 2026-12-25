<?php

namespace App\Services\New;

use App\Enums\CacheGroup;
use App\Models\Currency;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use App\Traits\CalculatorTrait;
use App\Utils\Convert;
use App\Utils\Helpers;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CurrencyService extends BaseService
{
    use CalculatorTrait;

    public const SORT_LATEST = 'latest';

    public const SORT_NAME_ASC = 'a-z';

    public const STATUS_ACTIVE = 1;

    public const PAYMENT_GATEWAY_FALLBACK_CODE = 'USD';

    public const PAYMENT_GATEWAY_PAYSTACK = 'paystack';

    public const PAYSTACK_CURRENCY_CODES = ['GHS', 'NGN'];

    public const REASON_DEFAULT_CURRENCY = 'default_currency';

    public const REASON_PROTECTED_CURRENCY = 'protected_currency';

    public const REASON_LAST_ACTIVE_CURRENCY = 'last_active_currency';

    public const REASON_INACTIVE_CURRENCY = 'inactive_currency';

    private const PROTECTED_CURRENCY_IDS = [1, 2, 3, 4, 5, 6, 7];

    private const CURRENCY_MODEL_SETTING = 'currency_model';

    private const CURRENCY_MODEL_MULTI = 'multi_currency';

    private const DEFAULT_CURRENCY_SETTING = 'system_default_currency';

    private const ACTIVE_LIST_CACHE_KEY = 'currencies.active';

    private const SINGLE_CACHE_KEY = 'currencies.single';

    private const BASE_CURRENCY_CODE = 'USD';

    public function __construct(Currency $currency)
    {
        parent::__construct($currency);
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
                $inner->where('name', 'like', '%'.$this->escapeLikeWildcards($searchValue).'%')
                    ->orWhere('code', 'like', '%'.$this->escapeLikeWildcards($searchValue).'%');
            }))
            ->when($sortBy === self::SORT_LATEST, fn (Builder $builder) => $builder->latest())
            ->when($sortBy === self::SORT_NAME_ASC, fn (Builder $builder) => $builder->orderBy('name'));

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)->appends(['searchValue' => $searchValue]);
    }

    public function find(mixed $id, array $relations = []): ?Model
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
        return $this->query()->create($data);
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
        $updated = $this->query()->where($params)->update($data);

        AppCache::forgetGroup(CacheGroup::SETTINGS);

        return $updated;
    }

    public function updateOrInsert(array $params, array $data): bool
    {
        $updated = (bool) $this->query()->updateOrInsert($params, $data);

        AppCache::forgetGroup(CacheGroup::SETTINGS);

        return $updated;
    }

    public function delete(mixed $id): bool
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return false;
        }

        return (bool) $record->delete();
    }

    public function getDeleteBlockReason(mixed $id, mixed $defaultCurrencyId): ?string
    {
        return match (true) {
            (int) $id === (int) $defaultCurrencyId => self::REASON_DEFAULT_CURRENCY,
            in_array((int) $id, self::PROTECTED_CURRENCY_IDS, true) => self::REASON_PROTECTED_CURRENCY,
            $this->isLastActiveCurrency(id: $id) => self::REASON_LAST_ACTIVE_CURRENCY,
            default => null,
        };
    }

    public function getStatusBlockReason(mixed $id, bool $status, mixed $defaultCurrencyId): ?string
    {
        return match (true) {
            $status => null,
            (int) $id === (int) $defaultCurrencyId => self::REASON_DEFAULT_CURRENCY,
            $this->isLastActiveCurrency(id: $id) => self::REASON_LAST_ACTIVE_CURRENCY,
            default => null,
        };
    }

    public function getDefaultBlockReason(?Model $currency): ?string
    {
        return $currency !== null && (int) $currency->status === self::STATUS_ACTIVE ? null : self::REASON_INACTIVE_CURRENCY;
    }

    public function deleteUnlessBlocked(mixed $id, mixed $defaultCurrencyId): ?string
    {
        return DB::transaction(function () use ($id, $defaultCurrencyId): ?string {
            $this->lockActiveCurrencies();
            $blockReason = $this->getDeleteBlockReason(id: $id, defaultCurrencyId: $defaultCurrencyId);

            if ($blockReason === null) {
                $this->delete(id: $id);
            }

            return $blockReason;
        });
    }

    public function updateStatusUnlessBlocked(mixed $id, bool $status, mixed $defaultCurrencyId): ?string
    {
        return DB::transaction(function () use ($id, $status, $defaultCurrencyId): ?string {
            $this->lockActiveCurrencies();
            $blockReason = $this->getStatusBlockReason(id: $id, status: $status, defaultCurrencyId: $defaultCurrencyId);

            if ($blockReason === null) {
                $this->query()->where('id', $id)->update(['status' => $status]);
                DB::afterCommit(fn () => AppCache::forgetGroup(CacheGroup::SETTINGS));
            }

            return $blockReason;
        });
    }

    private function lockActiveCurrencies(): void
    {
        $this->query()->where('status', self::STATUS_ACTIVE)->lockForUpdate()->pluck('id');
    }

    private function isLastActiveCurrency(mixed $id): bool
    {
        return $this->query()->whereKey($id)->where('status', self::STATUS_ACTIVE)->exists()
            && $this->query()->where('status', self::STATUS_ACTIVE)->count() === 1;
    }

    public function updateExchangeRates(array $exchangeRates): void
    {
        DB::transaction(function () use ($exchangeRates): void {
            foreach ($exchangeRates as $code => $exchangeRate) {
                $this->query()->where('code', $code)->update(['exchange_rate' => $exchangeRate]);
            }

            DB::afterCommit(fn () => AppCache::forgetGroup(CacheGroup::SETTINGS));
        });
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

    public function getCachedActiveList(): Collection
    {
        return AppCache::remember(
            group: CacheGroup::SETTINGS,
            key: self::ACTIVE_LIST_CACHE_KEY,
            build: fn () => $this->query()->where('status', self::STATUS_ACTIVE)->get(),
        );
    }

    public function getExchangeRatesStamp(): string
    {
        return md5($this->getCachedActiveList()->map(fn (Model $currency): string => $currency->code.':'.$currency->exchange_rate)->implode('|'));
    }

    public function findCachedBy(array $params): ?Model
    {
        return AppCache::remember(
            group: CacheGroup::SETTINGS,
            key: self::SINGLE_CACHE_KEY,
            params: $params,
            build: fn () => $this->findBy(params: $params),
        );
    }

    public function resolveBringChangeAmountCurrencyCode(?string $currentCurrencyCode): ?string
    {
        $defaultCurrencyCode = $this->find(id: getWebConfig(name: self::DEFAULT_CURRENCY_SETTING))?->code;

        return getWebConfig(name: self::CURRENCY_MODEL_SETTING) === self::CURRENCY_MODEL_MULTI
            ? ($currentCurrencyCode ?? $defaultCurrencyCode)
            : $defaultCurrencyCode;
    }

    public function resolvePaymentGatewayCurrencyCode(array $supportedCurrencies, ?string $currentCurrency = null, ?string $gatewayKey = null): string
    {
        $supportedCodes = array_keys($supportedCurrencies);

        if ($currentCurrency && array_key_exists($currentCurrency, $supportedCurrencies) && $this->exists(params: ['code' => $currentCurrency, 'status' => self::STATUS_ACTIVE])) {
            return $currentCurrency;
        }

        if (count($supportedCodes) === 1) {
            return $this->exists(params: ['code' => $supportedCodes[0], 'status' => self::STATUS_ACTIVE])
                ? $supportedCodes[0]
                : self::PAYMENT_GATEWAY_FALLBACK_CODE;
        }

        if (count($supportedCodes) > 1) {
            $candidateCodes = $gatewayKey === self::PAYMENT_GATEWAY_PAYSTACK ? self::PAYSTACK_CURRENCY_CODES : $supportedCodes;

            $currency = $this->query()
                ->whereIn('code', $candidateCodes)
                ->where('status', self::STATUS_ACTIVE)
                ->first();

            return $currency?->code ?? self::PAYMENT_GATEWAY_FALLBACK_CODE;
        }

        return self::PAYMENT_GATEWAY_FALLBACK_CODE;
    }

    public function convertToBaseUsd(float $amount, string $currencyCode): float
    {
        if ($currencyCode === '') {
            return (float) Helpers::convert_currency_to_usd(price: $amount);
        }

        if ($currencyCode === 'USD') {
            return $amount;
        }

        $currency = $this->findBy(params: ['code' => $currencyCode]);
        if ($currency === null || (float) $currency->exchange_rate === 0.0) {
            Log::warning('AI search: unrecognized or zero-rate currency for budget', [
                'currency_code' => $currencyCode,
            ]);

            return (float) Helpers::convert_currency_to_usd(price: $amount);
        }

        return Convert::usdPaymentModule(amount: $amount, currency: $currencyCode);
    }

    public function syncExchangeRatesWithDefault(mixed $defaultCurrencyId): bool
    {
        $default = $this->find(id: $defaultCurrencyId);

        if ($default === null) {
            return false;
        }

        DB::transaction(function () use ($default): void {
            foreach ($this->getList(dataLimit: 'all') as $currency) {
                $this->update(id: $currency->id, data: [
                    'exchange_rate' => $this->getDivideWithDynamicPrecision(
                        numerator: $currency->exchange_rate,
                        denominator: $default->exchange_rate,
                        maxPrecision: 20,
                    ),
                ]);
            }
        });

        return true;
    }

    public function convertBaseAmount(float $amount, ?string $currencyCode = null): ?float
    {
        $defaultCurrency = $this->findCachedBy(params: ['id' => getWebConfig(name: self::DEFAULT_CURRENCY_SETTING)]);
        $isMultiCurrency = getWebConfig(name: self::CURRENCY_MODEL_SETTING) === self::CURRENCY_MODEL_MULTI;

        if ($currencyCode === null || strcasecmp($currencyCode, (string) $defaultCurrency?->code) === 0) {
            return $isMultiCurrency && $defaultCurrency !== null
                ? $this->convertWithBaseRate(amount: $amount, exchangeRate: (float) $defaultCurrency->exchange_rate)
                : $amount;
        }

        if (! $isMultiCurrency) {
            return null;
        }

        $currency = $this->findCachedBy(params: ['code' => $currencyCode, 'status' => self::STATUS_ACTIVE]);

        return $currency === null ? null : $this->convertWithBaseRate(amount: $amount, exchangeRate: (float) $currency->exchange_rate);
    }

    private function convertWithBaseRate(float $amount, float $exchangeRate): ?float
    {
        if ($exchangeRate <= 0) {
            return null;
        }

        $baseRate = (float) ($this->findCachedBy(params: ['code' => self::BASE_CURRENCY_CODE])?->exchange_rate ?? 0);

        return $amount * $exchangeRate / ($baseRate > 0 ? $baseRate : 1);
    }

    public function getLedgerCurrencyCode(): ?string
    {
        if (getWebConfig(name: self::CURRENCY_MODEL_SETTING) === self::CURRENCY_MODEL_MULTI) {
            return null;
        }

        return $this->find(id: getWebConfig(name: self::DEFAULT_CURRENCY_SETTING))?->code;
    }
}
