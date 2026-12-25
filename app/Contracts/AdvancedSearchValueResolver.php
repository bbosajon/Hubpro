<?php

namespace App\Contracts;

use Illuminate\Support\Collection;

interface AdvancedSearchValueResolver
{
    public const SEARCH = 'search';

    public const CODES = 'codes';

    public const PHONES = 'phones';

    /** @return array<int|string, array<string, array<int, string>>> */
    public function resolveValues(Collection $models): array;
}
