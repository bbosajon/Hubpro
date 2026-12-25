<?php

namespace App\Http\Resources\V6\Shared;

use App\Enums\LanguageList;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LanguageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $code = $this->resource['code'];

        return [
            'code' => $code,
            'name' => $this->resource['name'] ?? $code,
            'native_name' => LanguageList::find(code: normalizeLanguageCode($code))['native_name'] ?? null,
            'direction' => $this->resource['direction'] ?? LanguageList::DIRECTION_LTR,
            'default' => (bool) ($this->resource['default'] ?? false),
        ];
    }
}
