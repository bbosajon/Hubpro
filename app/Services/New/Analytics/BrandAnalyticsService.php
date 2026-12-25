<?php

namespace App\Services\New\Analytics;

use App\Services\New\BrandService;
use Illuminate\Database\Eloquent\Model;

class BrandAnalyticsService extends BrandService
{
    public function getNamesByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->model->newQuery()
            ->whereIn('id', $ids)
            ->get(['id', 'name'])
            ->mapWithKeys(fn (Model $brand): array => [$brand->id => $brand->name])
            ->all();
    }
}
