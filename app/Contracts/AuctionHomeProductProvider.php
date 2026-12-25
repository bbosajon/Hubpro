<?php

namespace App\Contracts;

use App\Services\BusinessModule\NullAuctionHomeProductProvider;
use Illuminate\Container\Attributes\Bind;
use Illuminate\Database\Eloquent\Collection;

#[Bind(NullAuctionHomeProductProvider::class)]
interface AuctionHomeProductProvider
{
    public function homeProducts(int $limit, bool $withCustomerActivity): ?Collection;
}
