<?php

namespace App\Events;

use App\Enums\CacheGroup;
use Closure;
use Illuminate\Foundation\Events\Dispatchable;

class AppCacheWarmRequestedEvent
{
    use Dispatchable;

    private const REPORT_GROUPS = [CacheGroup::REPORTS, CacheGroup::VENDOR_REPORTS];

    /** @var array<string, Closure> */
    public array $warmers = [];

    private array $reportWarmerNames = [];

    public function __construct(public readonly ?string $group = null) {}

    public function addWarmer(string $name, Closure $warm, array $groups = []): void
    {
        if ($this->group !== null && ! in_array($this->group, $groups, true)) {
            return;
        }

        $this->warmers[$name] = $warm;

        if (array_intersect($groups, self::REPORT_GROUPS) !== []) {
            $this->reportWarmerNames[$name] = true;
        }
    }

    /** @return array<string, Closure> */
    public function getWarmersStorefrontFirst(): array
    {
        return [
            ...array_diff_key($this->warmers, $this->reportWarmerNames),
            ...array_intersect_key($this->warmers, $this->reportWarmerNames),
        ];
    }
}
