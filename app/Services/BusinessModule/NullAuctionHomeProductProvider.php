<?php

namespace App\Services\BusinessModule;

use App\Contracts\AuctionHomeProductProvider;
use Illuminate\Database\Eloquent\Collection;

class NullAuctionHomeProductProvider implements AuctionHomeProductProvider
{
    public function homeProducts(int $limit, bool $withCustomerActivity): ?Collection
    {
        return null;
    }
}
