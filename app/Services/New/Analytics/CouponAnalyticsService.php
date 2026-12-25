<?php

namespace App\Services\New\Analytics;

use App\Services\New\CouponService;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class CouponAnalyticsService extends CouponService
{
    public function getCodesByType(string $couponType, ?string $businessModule = null): array
    {
        return $this->model->newQuery()
            ->when($businessModule !== null, fn (Builder $query) => $query->businessModule($businessModule))
            ->where('coupon_type', $couponType)
            ->pluck('code')
            ->unique()
            ->values()
            ->all();
    }

    public function countOverlapping(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null, ?string $addedBy = null): int
    {
        return $this->model->newQuery()
            ->when($businessModule !== null, fn (Builder $query) => $query->businessModule($businessModule))
            ->when($addedBy !== null, fn (Builder $query) => $query->where('added_by', $addedBy))
            ->where('created_at', '<=', $to)
            ->where(fn (Builder $query) => $query->whereNull('start_date')->orWhereDate('start_date', '<=', $to))
            ->where(fn (Builder $query) => $query->whereNull('expire_date')->orWhereDate('expire_date', '>=', $from))
            ->count();
    }

    public function getReportList(?string $businessModule, ?string $searchValue, int|string $dataLimit = DEFAULT_DATA_LIMIT, ?int $page = null, ?int $sellerId = null, ?string $addedBy = null): LengthAwarePaginator
    {
        return $this->model->newQuery()
            ->when($businessModule !== null, fn (Builder $query) => $query->businessModule($businessModule))
            ->when($sellerId !== null, fn (Builder $query) => $query->where('added_by', 'seller')->where('seller_id', $sellerId))
            ->when($addedBy !== null, fn (Builder $query) => $query->where('added_by', $addedBy))
            ->when($searchValue, fn (Builder $query) => $query->where(fn (Builder $inner) => $inner->where('code', 'like', "%{$searchValue}%")->orWhere('title', 'like', "%{$searchValue}%")))
            ->orderByDesc('id')
            ->paginate(perPage: (int) $dataLimit, page: $page, columns: ['id', 'business_module', 'title', 'code', 'coupon_type', 'coupon_bearer', 'discount_type', 'discount', 'start_date', 'expire_date', 'status']);
    }

    public function getLifecycleCounts(CarbonInterface $at, ?string $businessModule = null, ?int $sellerId = null, ?string $addedBy = null): array
    {
        $row = $this->model->newQuery()
            ->when($businessModule !== null, fn (Builder $query) => $query->businessModule($businessModule))
            ->when($sellerId !== null, fn (Builder $query) => $query->where('added_by', 'seller')->where('seller_id', $sellerId))
            ->when($addedBy !== null, fn (Builder $query) => $query->where('added_by', $addedBy))
            ->selectRaw('SUM(status = 1 AND (start_date IS NULL OR start_date <= ?) AND (expire_date IS NULL OR expire_date >= ?)) AS active_count', [$at->toDateString(), $at->toDateString()])
            ->selectRaw('SUM(status = 1 AND start_date > ?) AS scheduled_count', [$at->toDateString()])
            ->selectRaw('SUM(expire_date < ?) AS ended_count', [$at->toDateString()])
            ->selectRaw('COUNT(*) AS all_count')
            ->toBase()
            ->first();

        return ['active' => (int) $row->active_count, 'scheduled' => (int) $row->scheduled_count, 'ended' => (int) $row->ended_count, 'all' => (int) $row->all_count];
    }
}
