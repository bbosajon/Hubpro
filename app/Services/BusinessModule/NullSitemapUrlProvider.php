<?php

namespace App\Services\BusinessModule;

use App\Contracts\SitemapUrlProvider;

class NullSitemapUrlProvider implements SitemapUrlProvider
{
    public function urls(): iterable
    {
        return [];
    }
}
