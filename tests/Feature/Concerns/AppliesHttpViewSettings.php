<?php

namespace Tests\Feature\Concerns;

use App\Providers\AppServiceProvider;
use ReflectionMethod;

trait AppliesHttpViewSettings
{
    protected function applyHttpViewSettings(): void
    {
        $provider = app()->getProvider(AppServiceProvider::class);

        (new ReflectionMethod($provider, 'applyHttpSettings'))->invoke($provider);
    }
}
