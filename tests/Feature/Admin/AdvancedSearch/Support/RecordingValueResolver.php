<?php

namespace Tests\Feature\Admin\AdvancedSearch\Support;

use App\Contracts\AdvancedSearchValueResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class RecordingValueResolver implements AdvancedSearchValueResolver
{
    public const RESOLVED_WORD = 'zqxresolvedword';

    public const TRACKING_PREFIX = 'TRK-';

    public const TRACKING_SUFFIX = '-77';

    public static array $calls = [];

    public static function makeTrackingCode(int|string $id): string
    {
        return self::TRACKING_PREFIX.$id.self::TRACKING_SUFFIX;
    }

    public function resolveValues(Collection $models): array
    {
        $ids = $models->map(fn (Model $model): mixed => $model->getKey())->values()->all();
        self::$calls[] = $ids;
        $values = [];

        foreach ($ids as $id) {
            $values[$id] = [
                self::SEARCH => [self::RESOLVED_WORD],
                self::CODES => [self::makeTrackingCode(id: $id)],
            ];
        }

        return $values;
    }
}
