<?php

namespace App\Http\Requests\Vendor\CommissionDue;

use App\Http\Requests\BaseRequest;
use App\Services\New\VendorCommissionDuePaymentService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

use function App\Utils\getPaymentGateways;

class PayRequest extends BaseRequest
{
    protected function failedValidation(Validator $validator): void
    {
        if ($this->isApiRequest() || $this->wantsJsonErrorResponse()) {
            parent::failedValidation($validator);
        }

        foreach ($validator->errors()->all() as $error) {
            ToastMagic::error($error);
        }

        throw new HttpResponseException(back());
    }

    public function rules(): array
    {
        return [
            'payment_method' => ['required', 'string', Rule::in([...$this->activeGatewayKeys(), VendorCommissionDuePaymentService::METHOD_WALLET, VendorCommissionDuePaymentService::METHOD_OFFLINE])],
            'method_id' => ['required_if:payment_method,'.VendorCommissionDuePaymentService::METHOD_OFFLINE, 'nullable', 'integer', 'min:1'],
            'method_informations' => ['nullable', 'array'],
            'method_informations.*' => ['nullable', 'string', 'max:255'],
            'payment_note' => ['nullable', 'string', 'max:500'],
            'payment_platform' => ['nullable', 'string', Rule::in([VendorCommissionDuePaymentService::PLATFORM_WEB, VendorCommissionDuePaymentService::PLATFORM_APP])],
            'current_currency_code' => ['nullable', 'string', 'max:10'],
        ];
    }

    public function messages(): array
    {
        return [
            'payment_method.required' => translate(':field is required', ['field' => translate('Payment method')]),
            'payment_method.string' => translate('Please select a valid payment method'),
            'payment_method.in' => translate('Please select an active payment method'),
            'method_id.required_if' => translate('Please select an offline payment method'),
            'method_id.integer' => translate('Please select an offline payment method'),
            'method_id.min' => translate('Please select an offline payment method'),
            'method_informations.array' => translate('Please fill in the payment method details'),
            'method_informations.*.string' => translate('Please fill in the payment method details'),
            'method_informations.*.max' => translate('Each payment detail may not be longer than 255 characters'),
            'payment_note.string' => translate('Please enter a valid note'),
            'payment_note.max' => translate('The note may not be longer than 500 characters'),
            'payment_platform.string' => translate('Please select a valid payment platform'),
            'payment_platform.in' => translate('Please select a valid payment platform'),
            'current_currency_code.string' => translate('Please select a valid currency'),
            'current_currency_code.max' => translate('Please select a valid currency'),
        ];
    }

    public function isOfflinePayment(): bool
    {
        return $this['payment_method'] === VendorCommissionDuePaymentService::METHOD_OFFLINE;
    }

    public function isBalancePayment(): bool
    {
        return $this['payment_method'] === VendorCommissionDuePaymentService::METHOD_WALLET;
    }

    public function offlinePaymentInput(): array
    {
        return array_merge(['payment_note' => $this['payment_note']], (array) ($this['method_informations'] ?? []));
    }

    public function paymentPlatform(): string
    {
        return $this->isApiRequest()
            ? (string) ($this['payment_platform'] ?? VendorCommissionDuePaymentService::PLATFORM_APP)
            : VendorCommissionDuePaymentService::PLATFORM_WEB;
    }

    private function activeGatewayKeys(): array
    {
        return collect(getPaymentGateways())->pluck('key_name')->filter()->values()->all();
    }
}
