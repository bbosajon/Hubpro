<?php

namespace App\Services\BusinessModule;

use App\Contracts\BusinessModuleServiceResolver;

class NullBusinessModuleServiceResolver implements BusinessModuleServiceResolver
{
    public function resolve(string $businessModule, string $service): ?object
    {
        return null;
    }
}
