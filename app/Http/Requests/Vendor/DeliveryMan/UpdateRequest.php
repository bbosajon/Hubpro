<?php

namespace App\Http\Requests\Vendor\DeliveryMan;

use App\Http\Requests\BaseRequest;
use App\Rules\UniqueDeliveryManPhone;
use App\Services\New\DeliveryManService;
use Closure;

class UpdateRequest extends BaseRequest
{
    public function __construct(private readonly DeliveryManService $deliveryManService)
    {
        parent::__construct();
    }

    public function rules(): array
    {
        if ($this->isApiRequest()) {
            return $this->apiRules();
        }

        $rules = [
            'f_name' => 'required',
            'l_name' => 'required',
            'email' => [
                'required',
                'email',
                $this->uniqueEmailRule(exceptId: $this->routeDeliveryManId()),
            ],
            'phone' => ['required', 'max:20', 'min:4', 'regex:'.UniqueDeliveryManPhone::PHONE_PATTERN, $this->uniquePhoneRule(exceptId: $this->routeDeliveryManId())],
            'country_code' => ['required', 'regex:'.UniqueDeliveryManPhone::COUNTRY_CODE_PATTERN],
        ];
        if ($this['password']) {
            $rules['password'] = 'required|min:8|regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*\W)(?!.*\s).{8,}$/|same:confirm_password';
        }

        return $rules;
    }

    public function messages(): array
    {
        if ($this->isApiRequest()) {
            return $this->apiMessages();
        }

        return [
            'f_name.required' => translate('The first name field is required'),
            'l_name.required' => translate('The last name field is required'),
            'phone.required' => translate('The phone field is required'),
            'phone.max' => translate('Enter a valid phone number of up to 20 characters.'),
            'phone.min' => translate('Phone number with a minimum length requirement of 4 characters'),
            'phone.regex' => translate('Phone number may contain only digits, optionally starting with +'),
            'country_code.regex' => translate('Country code must be 1 to 4 digits, optionally starting with +'),
            'email.required' => translate('The email field is required'),
            'email.unique' => translate('Email has already been taken'),
            'country_code.required' => translate('The country code field is required'),
            'password.regex' => getPasswordComplexityMessage(),
        ];
    }

    private function apiRules(): array
    {
        $rules = [
            'f_name' => 'required',
            'l_name' => 'required',
            'email' => ['required', 'email', $this->uniqueEmailRule(exceptId: $this->routeDeliveryManId())],
            'phone' => ['required', 'regex:'.UniqueDeliveryManPhone::PHONE_PATTERN, $this->uniquePhoneRule(exceptId: $this->routeDeliveryManId())],
            'country_code' => ['required', 'regex:'.UniqueDeliveryManPhone::COUNTRY_CODE_PATTERN],
        ];

        if ($this->input('password')) {
            $rules['password'] = 'required|min:8|same:confirm_password';
        }

        return $rules;
    }

    private function apiMessages(): array
    {
        return [
            'f_name.required' => 'First name is required!',
            'l_name.required' => 'Last name is required!',
            'phone.regex' => translate('Phone number may contain only digits, optionally starting with +'),
            'country_code.regex' => translate('Country code must be 1 to 4 digits, optionally starting with +'),
        ];
    }

    private function uniqueEmailRule(?int $exceptId = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($exceptId): void {
            if (! is_scalar($value) || ! $this->deliveryManService->existsWithEmail(email: (string) $value, exceptId: $exceptId)) {
                return;
            }

            $message = $this->messages()[$attribute.'.unique'] ?? null;

            if ($message === null) {
                $fail('validation.unique')->translate();

                return;
            }

            $fail($message);
        };
    }

    private function routeDeliveryManId(): ?int
    {
        $id = $this->route('id');

        return is_numeric($id) ? (int) $id : null;
    }

    private function uniquePhoneRule(?int $exceptId = null): UniqueDeliveryManPhone
    {
        return new UniqueDeliveryManPhone(
            deliveryManService: $this->deliveryManService,
            countryCode: $this->input('country_code'),
            exceptId: $exceptId,
        );
    }
}
