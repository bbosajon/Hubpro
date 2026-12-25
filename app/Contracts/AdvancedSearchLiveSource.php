<?php

namespace App\Contracts;

use Illuminate\Support\Collection;

interface AdvancedSearchLiveSource
{
    public function getKeywordMatches(string $keyword, int $limit, array $relations = [], array $filters = []): Collection;
}
