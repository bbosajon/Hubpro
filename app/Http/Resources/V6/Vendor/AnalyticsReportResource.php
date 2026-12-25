<?php

namespace App\Http\Resources\V6\Vendor;

use App\Traits\AnalyticsPresentationTrait;
use Illuminate\Http\Resources\Json\JsonResource;

abstract class AnalyticsReportResource extends JsonResource
{
    use AnalyticsPresentationTrait;

    protected function periodBlock(array $period): array
    {
        return [
            'from' => $period['start']->format('Y-m-d'),
            'to' => $period['end']->format('Y-m-d'),
            'label' => $period['label'],
            'interval' => $period['interval'],
            'intervals' => $this->availableIntervals(start: $period['start'], end: $period['end']),
        ];
    }

    protected function kpi(string $key, string $label, float|int $value, bool $isMoney, ?array $growth = null, ?string $note = null, float|int|null $previous = null): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value, 'is_money' => $isMoney, 'previous' => $previous, 'growth' => $growth, 'note' => $note];
    }

    protected function peak(array $labels, array $values): ?array
    {
        $highest = $values === [] ? 0 : max($values);

        if ($highest <= 0) {
            return null;
        }

        $index = array_search($highest, $values, true);

        return ['index' => $index, 'label' => $labels[$index] ?? null, 'value' => $highest];
    }
}
