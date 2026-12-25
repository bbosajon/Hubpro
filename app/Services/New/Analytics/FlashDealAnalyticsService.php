<?php

namespace App\Services\New\Analytics;

use App\Services\New\Deal\FlashDealService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

class FlashDealAnalyticsService extends FlashDealService
{
    public function getActiveProductWindows(CarbonInterface $from, CarbonInterface $to): array
    {
        return $this->model->newQuery()
            ->with('products:id,flash_deal_id,product_id')
            ->where('status', 1)
            ->whereDate('start_date', '<=', $to)
            ->whereDate('end_date', '>=', $from)
            ->get(['id', 'start_date', 'end_date'])
            ->map(fn (Model $deal): array => [
                'product_ids' => $deal->products->pluck('product_id')->all(),
                'start' => Carbon::parse($deal->start_date)->startOfDay()->max($from),
                'end' => Carbon::parse($deal->end_date)->endOfDay()->min($to),
            ])
            ->filter(fn (array $window): bool => $window['product_ids'] !== [])
            ->values()
            ->all();
    }

    public function countRunning(): int
    {
        return $this->model->newQuery()
            ->where('status', 1)
            ->whereDate('start_date', '<=', now())
            ->whereDate('end_date', '>=', now())
            ->count();
    }

    public function getReportDeals(CarbonInterface $from, CarbonInterface $to, string $dealType): array
    {
        return $this->model->newQuery()
            ->withoutGlobalScopes()
            ->dealType($dealType)
            ->with('products:id,flash_deal_id,product_id')
            ->whereDate('start_date', '<=', $to)
            ->whereDate('end_date', '>=', $from)
            ->orderByDesc('id')
            ->get(['id', 'title', 'status', 'start_date', 'end_date'])
            ->map(fn (Model $deal): array => [
                'id' => (int) $deal->id,
                'title' => $deal->title,
                'is_on' => (bool) $deal->status,
                'start' => Carbon::parse($deal->start_date)->startOfDay(),
                'end' => Carbon::parse($deal->end_date)->endOfDay(),
                'product_ids' => $deal->products->pluck('product_id')->map(fn (mixed $id): int => (int) $id)->all(),
            ])
            ->all();
    }

    public function countScheduled(CarbonInterface $at, string $dealType): int
    {
        return $this->model->newQuery()
            ->withoutGlobalScopes()
            ->dealType($dealType)
            ->where('status', 1)
            ->whereDate('start_date', '>', $at->toDateString())
            ->count();
    }
}
