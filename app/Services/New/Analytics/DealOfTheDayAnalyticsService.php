<?php

namespace App\Services\New\Analytics;

use App\Services\New\Deal\DealOfTheDayService;
use Illuminate\Database\Eloquent\Model;

class DealOfTheDayAnalyticsService extends DealOfTheDayService
{
    public function getReportDeals(): array
    {
        return $this->model->newQuery()
            ->orderByDesc('id')
            ->get(['id', 'title', 'product_id', 'status'])
            ->map(fn (Model $deal): array => ['id' => (int) $deal->id, 'title' => $deal->title, 'is_on' => (bool) $deal->status, 'product_ids' => $deal->product_id ? [(int) $deal->product_id] : []])
            ->all();
    }
}
