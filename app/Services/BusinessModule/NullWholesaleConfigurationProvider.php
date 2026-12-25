<?php

namespace App\Services\BusinessModule;

use App\Contracts\WholesaleConfigurationProvider;

class NullWholesaleConfigurationProvider implements WholesaleConfigurationProvider
{
    public function configuration(): ?array
    {
        return null;
    }
}
