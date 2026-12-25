<?php

namespace App\Http\Requests\Vendor\Analytics;

use App\Http\Requests\BaseRequest;

class StockUpdateRequest extends BaseRequest
{
    protected function prepareForValidation(): void
    {
        $this->decodeJsonEncodedArrays(['variation']);
    }

    public function rules(): array
    {
        return [
            'current_stock' => ['nullable', 'integer', 'min:0'],
            'variation' => ['nullable', 'array'],
            'variation.*.type' => ['required', 'string'],
            'variation.*.qty' => ['required', 'integer', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'current_stock.integer' => translate('Stock quantity must be a whole number'),
            'current_stock.min' => translate('Stock quantity cannot be negative'),
            'variation.array' => translate('Variation stock must be a list of variations'),
            'variation.*.type.required' => translate('Each variation needs a type'),
            'variation.*.type.string' => translate('Each variation type must be text'),
            'variation.*.qty.required' => translate('Each variation needs a quantity'),
            'variation.*.qty.integer' => translate('Each variation quantity must be a whole number'),
            'variation.*.qty.min' => translate('Variation quantity cannot be negative'),
        ];
    }

    public function currentStock(): ?int
    {
        $currentStock = $this->validated('current_stock');

        return $currentStock === null ? null : (int) $currentStock;
    }

    public function variantQuantities(): array
    {
        $quantities = [];

        foreach ((array) ($this->validated('variation') ?? []) as $variation) {
            $quantities[(string) $variation['type']] = (int) $variation['qty'];
        }

        return $quantities;
    }
}
