<?php

namespace App\Services\New;

use App\Models\CustomerSearch;
use App\Services\BaseService;
use Carbon\CarbonInterface;

class CustomerSearchService extends BaseService
{
    public function __construct(CustomerSearch $customerSearch)
    {
        parent::__construct($customerSearch);
    }

    public function deleteSearchedBefore(CarbonInterface $cutoff): int
    {
        return $this->query()->where('searched_at', '<', $cutoff)->delete();
    }
}
