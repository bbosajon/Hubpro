<?php

namespace Modules\AI\app\Http\Requests\Shared\AuctionProduct;

use App\Http\Requests\BaseRequest;
use Modules\AI\app\Rules\ActiveLanguageCode;

class InfoAutoFillRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'langCode' => ['nullable', 'string', new ActiveLanguageCode],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => translate('Auction product name is required to generate the auction information'),
            'name.string' => translate('Auction product name is required to generate the auction information'),
            'name.max' => translate('Auction product name cannot be longer than 255 characters'),
            'description.string' => translate('Auction product description must be text to generate the auction information'),
            'langCode.string' => translate('Please choose a valid language'),
        ];
    }
}
