<?php

namespace App\Http\Resources\V6\Vendor;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TaxedOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return $this->resource;
    }
}
