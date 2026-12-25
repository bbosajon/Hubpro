<?php

namespace App\Contracts;

use App\Services\BusinessModule\NullWholesaleConfigurationProvider;
use Illuminate\Container\Attributes\Bind;

#[Bind(NullWholesaleConfigurationProvider::class)]
interface WholesaleConfigurationProvider
{
    /** @return array<string, mixed>|null */
    public function configuration(): ?array;
}
