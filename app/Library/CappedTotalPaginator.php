<?php

namespace App\Library;

use Illuminate\Pagination\LengthAwarePaginator;

class CappedTotalPaginator extends LengthAwarePaginator
{
    public function __construct(
        mixed $items,
        int $total,
        int $perPage,
        int $currentPage,
        array $options,
        private readonly bool $isTotalCapped,
        private readonly array $matchFigures = [],
    ) {
        parent::__construct(items: $items, total: $total, perPage: $perPage, currentPage: $currentPage, options: $options);
    }

    public function isTotalCapped(): bool
    {
        return $this->isTotalCapped;
    }

    public function getMatchFigures(): array
    {
        return $this->matchFigures;
    }
}
