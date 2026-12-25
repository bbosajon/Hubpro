<?php

namespace App\Http\Resources\V6\Vendor;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReportsLandingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'stock_attention_count' => $this->resource['stockAttentionCount'],
            'modules' => $this->resource['modules'],
        ];
    }
}
