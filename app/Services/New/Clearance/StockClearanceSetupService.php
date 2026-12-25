<?php

namespace App\Services\New\Clearance;

use App\Enums\CacheGroup;
use App\Events\StockClearanceOfferChangedEvent;
use App\Models\StockClearanceSetup;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class StockClearanceSetupService extends BaseService
{
    public const SETUP_BY_ADMIN = 'admin';

    public const SETUP_BY_VENDOR = 'vendor';

    public const OFFER_ACTIVE_ALWAYS = 'always';

    public const OFFER_ACTIVE_SPECIFIC_TIME = 'specific_time';

    public const FILTER_RUNNING = 'running';

    public const SORT_NEWEST = 'newest';

    public const SORT_OLDEST = 'oldest';

    /** @var array<int, string> */
    private const WRITABLE_COLUMNS = [
        'show_in_homepage',
        'show_in_homepage_once',
        'show_in_shop',
    ];

    /** @var array<int, string> */
    private const SEO_FIELDS = [
        'meta_title',
        'meta_description',
        'meta_index',
        'meta_no_follow',
        'meta_no_image_index',
        'meta_no_archive',
        'meta_no_snippet',
        'meta_max_snippet',
        'meta_max_video_preview',
        'meta_max_image_preview',
    ];

    private const DURATION_FORMAT = 'm/d/Y h:i:s A';

    private const RUNNING_CACHE_KEY = 'stock-clearance-setups.running';

    public function __construct(StockClearanceSetup $stockClearanceSetup)
    {
        parent::__construct($stockClearanceSetup);
    }

    public function getNextScheduleChangeAt(): ?CarbonInterface
    {
        $now = Carbon::now();

        return $this->query()
            ->toBase()
            ->where('is_active', 1)
            ->whereDate('duration_end_date', '>=', $now->toDateString())
            ->get(['offer_active_time', 'offer_active_range_start', 'offer_active_range_end', 'duration_start_date', 'duration_end_date'])
            ->flatMap(function (object $setup) use ($now): array {
                $boundaries = [
                    Carbon::parse($setup->duration_start_date)->startOfDay(),
                    Carbon::parse($setup->duration_end_date)->endOfDay(),
                ];

                if ($setup->offer_active_time === self::OFFER_ACTIVE_SPECIFIC_TIME && $setup->offer_active_range_start && $setup->offer_active_range_end) {
                    foreach ([Carbon::parse($setup->offer_active_range_start), Carbon::parse($setup->offer_active_range_end)->addSecond()] as $windowEdge) {
                        $edge = $now->copy()->setTimeFrom($windowEdge);
                        $boundaries[] = $edge->lessThanOrEqualTo($now) ? $edge->addDay() : $edge;
                    }
                }

                return $boundaries;
            })
            ->filter(fn (Carbon $boundary): bool => $boundary->greaterThan($now))
            ->min();
    }

    public function findCachedRunningSetup(string $setupBy, ?int $vendorId = null): ?Model
    {
        return AppCache::remember(
            group: CacheGroup::PROMOTIONS,
            key: self::RUNNING_CACHE_KEY,
            params: ['setup_by' => $setupBy, 'vendor_id' => $vendorId],
            build: fn (): ?Model => $this->query()
                ->with(['products' => fn (HasMany $query) => $query->active()])
                ->where('setup_by', $setupBy)
                ->when($vendorId !== null, fn (Builder $builder) => $builder->where('user_id', $vendorId))
                ->where('is_active', 1)
                ->where(fn (Builder $builder) => $builder
                    ->whereNull('duration_start_date')
                    ->orWhereDate('duration_start_date', '<=', Carbon::now()))
                ->where(fn (Builder $builder) => $builder
                    ->whereNull('duration_end_date')
                    ->orWhereDate('duration_end_date', '>=', Carbon::now()))
                ->first(),
        );
    }

    /** @return array<int, int> */
    public function getRunningSetupProductIds(string $setupBy, ?int $vendorId = null): array
    {
        return $this->findCachedRunningSetup($setupBy, $vendorId)?->products->pluck('product_id')->all() ?? [];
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
        $isRunning = ! empty($filters[self::FILTER_RUNNING]);
        unset($filters[self::FILTER_RUNNING]);

        $query = $this->query()
            ->with($relations)
            ->withCount($withCount)
            ->when($searchValue, fn (Builder $builder) => $builder->whereHas(
                'shop',
                fn (Builder $shop) => $shop->where('name', 'like', '%'.$this->escapeLikeWildcards($searchValue).'%'),
            ))
            ->when($isRunning, fn (Builder $builder) => $builder
                ->whereDate('duration_start_date', '<=', Carbon::now())
                ->whereDate('duration_end_date', '>=', Carbon::now()));

        match ($sortBy) {
            self::SORT_OLDEST => $query->oldest('id'),
            default => $query->latest('id'),
        };

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function find(mixed $id, array $relations = ['seo']): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function findBy(array $params, array $relations = ['seo']): ?Model
    {
        $query = $this->query()->with($relations);

        $this->applyFilters($query, $params);

        return $query->first();
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $record = $this->findBy(params: $params, relations: []);

        return $record === null ? null : $this->update(id: $record->id, data: $data);
    }

    public function create(array $data): ?Model
    {
        return DB::transaction(fn (): Model => $this->query()->create($this->setupAttributes($data)));
    }

    public function update(mixed $id, array $data, ?UploadedFile $metaImage = null): ?Model
    {
        $setup = $this->query()->find($id);

        if ($setup === null) {
            return null;
        }

        return DB::transaction(function () use ($setup, $data, $metaImage): Model {
            $columns = array_intersect_key($data, array_flip(self::WRITABLE_COLUMNS));

            if ($columns !== []) {
                $setup->update($columns);
            }

            if ($metaImage !== null || array_intersect_key($data, array_flip(self::SEO_FIELDS)) !== []) {
                $this->syncSeoMetaInfo($setup, $data, $metaImage);
                AppCache::forgetGroup(CacheGroup::PROMOTIONS);
            }

            event(new StockClearanceOfferChangedEvent);

            return $setup->refresh();
        });
    }

    public function updateStatus(mixed $id, bool $status): bool
    {
        $setup = $this->query()->find($id);

        if ($setup === null) {
            return false;
        }

        $isUpdated = (bool) $setup->update(['is_active' => (int) $status]);
        event(new StockClearanceOfferChangedEvent);

        return $isUpdated;
    }

    public function updateWhere(array $params, array $data): int
    {
        $affected = $this->query()->where($params)->update($data);
        AppCache::forgetGroup(CacheGroup::PROMOTIONS);
        event(new StockClearanceOfferChangedEvent);

        return $affected;
    }

    public function updateOrInsert(array $params, array $data): bool
    {
        return (bool) DB::transaction(function () use ($params, $data): bool {
            $this->query()->updateOrCreate($params, $this->setupAttributes($data));
            event(new StockClearanceOfferChangedEvent);

            return true;
        });
    }

    public function delete(mixed $id): bool
    {
        $setup = $this->query()->find($id);

        if ($setup === null) {
            return false;
        }

        return (bool) DB::transaction(function () use ($setup): bool {
            $this->deleteSeoMetaInfo($setup->id);
            $isDeleted = (bool) $setup->delete();
            event(new StockClearanceOfferChangedEvent);

            return $isDeleted;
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

    private function setupAttributes(array $data): array
    {
        $durationDates = explode(' - ', (string) ($data['clearance_sale_duration'] ?? ''));
        $offerTimes = explode(' - ', (string) ($data['offer_active_range'] ?? ''));
        $offerActiveTime = $data['offer_active_time'] ?? self::OFFER_ACTIVE_ALWAYS;
        $isSpecificTime = $offerActiveTime === self::OFFER_ACTIVE_SPECIFIC_TIME;

        $columns = [
            'shop_id' => $data['shop_id'] ?? null,
            'discount_type' => $data['discount_type'] ?? null,
            'discount_amount' => $data['discount_amount'] ?? null,
            'offer_active_time' => $offerActiveTime,
            'offer_active_range_start' => $isSpecificTime && ! empty($offerTimes[0]) ? date('H:i:s', strtotime($offerTimes[0])) : null,
            'offer_active_range_end' => $isSpecificTime && ! empty($offerTimes[1]) ? date('H:i:s', strtotime($offerTimes[1])) : null,
            'duration_start_date' => empty($durationDates[0]) ? null : Carbon::createFromFormat(self::DURATION_FORMAT, $durationDates[0]),
            'duration_end_date' => empty($durationDates[1]) ? null : Carbon::createFromFormat(self::DURATION_FORMAT, $durationDates[1]),
        ];

        if (array_key_exists('show_in_homepage', $data)) {
            $columns['show_in_homepage'] = $data['show_in_homepage'];
        }

        return $columns;
    }
}
