<?php

namespace Tests\Feature\Concerns;

use App\Observers\AdvancedSearchRecordObserver;

trait IndexesAdvancedSearchRecords
{
    protected function indexAdvancedSearchRecord(string $modelClass, int $id): void
    {
        $model = $modelClass::query()->withoutGlobalScopes()->findOrFail($id);
        $model->wasRecentlyCreated = true;

        app(AdvancedSearchRecordObserver::class)->saved($model);
    }
}
