<?php

namespace Modules\TaxModule\app\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SystemTaxSetupUpdateRequest extends FormRequest
{
    protected $stopOnFirstFailure = true;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'tax_status' => ['nullable', 'in:include,exclude'],
            'country_code' => ['nullable', 'string', 'max:20'],
        ];

        if ($this['tax_status'] != 'include') {
            $rules['tax_type'] = ['nullable', 'string', 'max:50'];
            $rules['tax_ids'] = ['required_if:tax_type,order_wise', 'nullable', 'array'];
            $rules['tax_ids.*'] = ['integer'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'tax_status.in' => translate('Select a valid tax status'),
            'country_code.max' => translate('Country code must not exceed 20 characters!'),
            'tax_type.max' => translate('Select a valid tax type'),
            'tax_type.string' => translate('Select a valid tax type'),
            'tax_ids.required_if' => translate('Select at least one tax when the tax type is order-wise.'),
            'tax_ids.array' => translate('Select a valid tax'),
            'tax_ids.*.integer' => translate('Select a valid tax'),
        ];
    }
}
