<?php

namespace App\Services\New\Analytics;

use App\Enums\CacheGroup;
use App\Services\New\CustomerService;
use App\Traits\AnalyticsFigureCacheTrait;
use App\Traits\ComparablePeriodTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class CustomerAnalyticsService extends CustomerService
{
    use AnalyticsFigureCacheTrait;
    use ComparablePeriodTrait;

    public function getSignupTrend(CarbonInterface $from, CarbonInterface $to, string $interval): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($from, $to, $interval): array {
            return $this->countByInterval(query: $this->excludeWalkingCustomer($this->query()->whereBetween('created_at', [$from, $to])), column: 'created_at', interval: $interval);
        }, adminGroup: CacheGroup::CUSTOMER_REPORTS);
    }

    private function countCustomers(): int
    {
        return $this->model->newQuery()->count() - $this->query()->whereNot(fn (Builder $walking) => $this->excludeWalkingCustomer($walking))->count();
    }

    public function countJoinedUntil(CarbonInterface|string $since, array $untils, ?int $customerCount = null): array
    {
        return $this->rememberFigures(figure: __FUNCTION__, arguments: get_defined_vars(), build: function () use ($since, $untils, $customerCount): array {
            if ($untils === []) {
                return [];
            }

            $latest = max(array_map(fn (CarbonInterface $until): CarbonInterface => $until, $untils));
            $joinedBetween = fn (CarbonInterface|string $from): int => $this->count(filters: [self::FILTER_EXCLUDE_WALKING_CUSTOMER => true, self::FILTER_JOINED_BETWEEN => [$from, $latest]]);
            $total = ($customerCount ?? $this->countCustomers()) - $this->excludeWalkingCustomer($this->query())
                ->where(fn (Builder $outside) => $outside->whereNull('created_at')->orWhere('created_at', '<', $since)->orWhere('created_at', '>', $latest))
                ->count();

            return array_map(
                fn (CarbonInterface $until): int => $until->eq($latest) ? $total : $total - $joinedBetween($until->copy()->startOfSecond()->addSecond()),
                $untils,
            );
        }, adminGroup: CacheGroup::CUSTOMER_REPORTS);
    }
}
