<?php

namespace App\Services\New\Analytics;

use App\Services\New\CategoryService;
use Illuminate\Database\Eloquent\Model;

class CategoryAnalyticsService extends CategoryService
{
    public function getNamesByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->model->newQuery()
            ->whereIn('id', $ids)
            ->get(['id', 'name'])
            ->mapWithKeys(fn (Model $category): array => [$category->id => $category->name])
            ->all();
    }

    public function getIconsByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->model->newQuery()
            ->whereIn('id', $ids)
            ->get(['id', 'icon', 'icon_storage_type'])
            ->mapWithKeys(fn (Model $category): array => [$category->id => $category->icon_full_url])
            ->all();
    }
}
