<?php

namespace App\Contracts;

use App\Services\BusinessModule\NullSitemapUrlProvider;
use Illuminate\Container\Attributes\Bind;

#[Bind(NullSitemapUrlProvider::class)]
interface SitemapUrlProvider
{
    /** @return iterable<int, array{loc: string, lastmod?: mixed}> */
    public function urls(): iterable;
}
