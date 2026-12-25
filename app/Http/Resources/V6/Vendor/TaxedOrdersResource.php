<?php

namespace App\Http\Resources\V6\Vendor;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TaxedOrdersResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'type_counts' => $this->resource['typeCounts'],
            'orders' => $this->resource['orders'],
        ];
    }
}
