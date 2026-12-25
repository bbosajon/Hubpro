<?php

namespace App\Traits;

use App\Enums\CacheGroup;
use Closure;

trait ReportFigureCacheTrait
{
    use AnalyticsFigureCacheTrait;

    abstract protected function businessModule(): string;

    protected function rememberReportFigures(string $key, array $period, Closure $build, array $params = [], array $alsoReadGroups = [], string $adminGroup = CacheGroup::REPORTS): mixed
    {
        return $this->rememberFigures(
            figure: $key,
            arguments: [
                'business_module' => $this->businessModule(),
                'start' => $period['start'],
                'end' => $period['end'],
                'granularity' => $period['granularity'] ?? null,
                ...$params,
            ],
            build: $build,
            alsoReading: $alsoReadGroups,
            adminGroup: $adminGroup,
        );
    }
}
