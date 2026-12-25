<?php

namespace App\Http\Resources\V6\Vendor;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WithdrawalHistoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'status_counts' => $this->resource['statusCounts'],
            'requests' => $this->resource['requests'],
        ];
    }
}
