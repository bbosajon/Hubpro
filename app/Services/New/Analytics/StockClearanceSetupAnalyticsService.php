<?php

namespace App\Services\New\Analytics;

use App\Services\New\Clearance\StockClearanceSetupService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class StockClearanceSetupAnalyticsService extends StockClearanceSetupService
{
    public function getReportSetups(CarbonInterface $from, CarbonInterface $to): array
    {
        return $this->model->newQuery()
            ->where(fn (Builder $query) => $query->whereNull('duration_start_date')->orWhere('duration_start_date', '<=', $to))
            ->where(fn (Builder $query) => $query->whereNull('duration_end_date')->orWhere('duration_end_date', '>=', $from))
            ->orderByDesc('id')
            ->get(['id', 'setup_by', 'shop_id', 'is_active', 'duration_start_date', 'duration_end_date'])
            ->map(fn (Model $setup): array => [
                'id' => (int) $setup->id,
                'is_admin' => $setup->setup_by === self::SETUP_BY_ADMIN,
                'shop_id' => (int) $setup->shop_id,
                'is_on' => (bool) $setup->is_active,
                'start' => $setup->duration_start_date ? Carbon::parse($setup->duration_start_date) : null,
                'end' => $setup->duration_end_date ? Carbon::parse($setup->duration_end_date) : null,
            ])
            ->all();
    }

    public function countScheduled(CarbonInterface $at, ?bool $isAdmin = null): int
    {
        return $this->model->newQuery()
            ->when($isAdmin !== null, fn (Builder $query) => $isAdmin ? $query->where('setup_by', self::SETUP_BY_ADMIN) : $query->where('setup_by', '!=', self::SETUP_BY_ADMIN))
            ->where('is_active', 1)
            ->where('duration_start_date', '>', $at->toDateTimeString())
            ->count();
    }
}
