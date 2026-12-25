<?php

namespace App\Traits;

use App\Observers\AdvancedSearchRecordObserver;

trait AdvancedSearchRecordTrait
{
    public static function bootAdvancedSearchRecordTrait(): void
    {
        static::whenBooted(fn () => static::observe(AdvancedSearchRecordObserver::class));
    }

    abstract public static function getAdvancedSearchDefinition(): array;
}
