<?php

namespace Tests\Feature\Cache\Concerns;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Event;

trait CountsGroupRotations
{
    /** @var array<string, int> */
    private array $groupRotationCounts = [];

    private bool $countingGroupRotations = false;

    /** @return array<string, int> */
    private function groupRotationCounts(): array
    {
        if (! $this->countingGroupRotations) {
            $this->startCountingGroupRotations();
        }

        return $this->groupRotationCounts;
    }

    private function startCountingGroupRotations(): void
    {
        $this->countingGroupRotations = true;

        $groupsByVersionKey = [];

        foreach (CacheGroup::ALL as $group) {
            $groupsByVersionKey[AppCache::PREFIX.'ver:'.$group] = $group;
            $this->groupRotationCounts[$group] = 0;
        }

        Event::listen(KeyWritten::class, function (KeyWritten $event) use ($groupsByVersionKey): void {
            if (isset($groupsByVersionKey[$event->key])) {
                $this->groupRotationCounts[$groupsByVersionKey[$event->key]]++;
            }
        });
    }
}
