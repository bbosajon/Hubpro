<?php

namespace App\Http\Resources\V6\Customer;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GuestIdentityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'guest_id' => $this->resource['guest']?->id,
            'guest_token' => $this->resource['token'],
        ];
    }
}
