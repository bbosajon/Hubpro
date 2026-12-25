<?php

namespace App\Observers\Cache;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;

class CacheGroupObserver
{
    private static array $watchedModels = [];

    private static ?Dispatcher $observedDispatcher = null;

    public static function watch(string $model, array $groups, array $ignoring = [], array $onlyColumns = [], ?Closure $vendorIds = null, array $scopedGroups = []): void
    {
        if (self::$observedDispatcher !== Model::getEventDispatcher()) {
            self::$watchedModels = [];
            self::$observedDispatcher = Model::getEventDispatcher();
        }

        $isFirstRule = ! isset(self::$watchedModels[$model]);

        if ($vendorIds !== null) {
            $scopedGroups[CacheGroup::VENDOR_REPORTS] = fn (Model $record): array => self::vendorReportGroupsOf(vendorIds: $vendorIds($record));
        }

        foreach (array_keys($scopedGroups) as $family) {
            CacheGroup::assertKnown(group: $family);
        }

        self::$watchedModels[$model][] = [
            'groups' => array_values(array_unique($groups)),
            'ignoring' => array_values(array_unique($ignoring)),
            'only' => array_values(array_unique($onlyColumns)),
            'scoped_groups' => $scopedGroups,
        ];

        if ($isFirstRule) {
            $model::observe(self::class);
        }
    }

    public static function forgetGroupsOf(string $model, ?array $changedColumns = null): void
    {
        $groups = [];

        foreach (self::$watchedModels[$model] ?? [] as $rule) {
            if ($changedColumns !== null && ! self::isRuleTouchedBy(rule: $rule, changedColumns: $changedColumns)) {
                continue;
            }

            $groups = [...$groups, ...$rule['groups'], ...array_keys($rule['scoped_groups'])];
        }

        if ($groups !== []) {
            AppCache::forgetGroup(...array_unique($groups));
        }
    }

    public static function forgetGroupsOfVendors(string $model, array $vendorIds): void
    {
        self::forgetGroupsOfScopes(model: $model, scopedGroups: self::vendorReportGroupsOf(vendorIds: $vendorIds));
    }

    public static function forgetGroupsOfScopes(string $model, array $scopedGroups): void
    {
        $groups = [];

        foreach (self::$watchedModels[$model] ?? [] as $rule) {
            $groups = [...$groups, ...$rule['groups']];
        }

        foreach ($scopedGroups as $scopedGroup) {
            if (is_string($scopedGroup) && CacheGroup::isScoped(group: $scopedGroup)) {
                $groups[] = $scopedGroup;
            }
        }

        if ($groups !== []) {
            AppCache::forgetGroup(...array_unique($groups));
        }
    }

    public function created(Model $model): void
    {
        $this->forgetGroupsOfMatchingRules(model: $model, changedColumns: null);
    }

    public function updated(Model $model): void
    {
        $this->forgetGroupsOfMatchingRules(model: $model, changedColumns: array_keys($model->getChanges()));
    }

    public function deleted(Model $model): void
    {
        $this->forgetGroupsOfMatchingRules(model: $model, changedColumns: null);
    }

    public function restored(Model $model): void
    {
        $this->forgetGroupsOfMatchingRules(model: $model, changedColumns: null);
    }

    public function forceDeleted(Model $model): void
    {
        $this->forgetGroupsOfMatchingRules(model: $model, changedColumns: null);
    }

    private function forgetGroupsOfMatchingRules(Model $model, ?array $changedColumns): void
    {
        $groups = [];

        foreach (self::$watchedModels[$model::class] ?? [] as $rule) {
            $isSkipped = $changedColumns === null ? $rule['only'] !== [] : ! self::isRuleTouchedBy(rule: $rule, changedColumns: $changedColumns);

            if ($isSkipped) {
                continue;
            }

            $groups = [...$groups, ...$rule['groups'], ...$this->scopedGroupsOf(rule: $rule, model: $model)];
        }

        if ($groups !== []) {
            AppCache::forgetGroup(...array_unique($groups));
        }
    }

    private static function isRuleTouchedBy(array $rule, array $changedColumns): bool
    {
        $relevantColumns = array_diff($changedColumns, $rule['ignoring']);

        return $rule['only'] === [] ? $relevantColumns !== [] : array_intersect($relevantColumns, $rule['only']) !== [];
    }

    private function scopedGroupsOf(array $rule, Model $model): array
    {
        $groups = [];

        foreach ($rule['scoped_groups'] as $family => $resolveScopedGroups) {
            foreach ($resolveScopedGroups($model) as $scopedGroup) {
                if (is_string($scopedGroup) && CacheGroup::isScoped(group: $scopedGroup) && CacheGroup::family(group: $scopedGroup) === $family) {
                    $groups[] = $scopedGroup;
                }
            }
        }

        return $groups;
    }

    private static function vendorReportGroupsOf(array $vendorIds): array
    {
        $vendorIds = array_unique(array_filter(array_map(intval(...), $vendorIds)));

        return array_values(array_map(fn (int $vendorId): string => CacheGroup::vendorReports(vendorId: $vendorId), $vendorIds));
    }
}
