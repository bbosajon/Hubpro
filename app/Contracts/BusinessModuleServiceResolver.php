<?php

namespace App\Contracts;

use App\Services\BusinessModule\NullBusinessModuleServiceResolver;
use Illuminate\Container\Attributes\Bind;

#[Bind(NullBusinessModuleServiceResolver::class)]
interface BusinessModuleServiceResolver
{
    /**
     * @template TService of object
     *
     * @param  class-string<TService>  $service
     * @return TService|null
     */
    public function resolve(string $businessModule, string $service): ?object;
}
