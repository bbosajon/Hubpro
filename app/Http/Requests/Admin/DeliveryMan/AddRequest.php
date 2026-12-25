<?php

namespace App\Http\Requests\Admin\DeliveryMan;

use App\Http\Requests\BaseRequest;
use App\Rules\UniqueDeliveryManPhone;
use App\Services\New\DeliveryManService;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $f_name
 * @property string $l_name
 * @property string $phone
 * @property string $email
 * @property string $country_code
 * @property string $password
 * @property string $confirm_password
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AddRequest extends BaseRequest
{
    protected $stopOnFirstFailure = false;

    public function __construct(private readonly DeliveryManService $deliveryManService)
    {
        parent::__construct();
    }

    public function rules(): array
    {
        return [
            'f_name' => 'required',
            'l_name' => 'required',
            'phone' => ['required', 'max:20', 'min:4', 'regex:'.UniqueDeliveryManPhone::PHONE_PATTERN, $this->uniquePhoneRule()],
            'country_code' => ['required', 'regex:'.UniqueDeliveryManPhone::COUNTRY_CODE_PATTERN],
            'email' => 'required|unique:delivery_men',
            'image' => getRulesStringForImageValidation(
                rules: ['required', 'image'],
                skipMimes: ['.svg', '.gif'],
                maxSize: getFileUploadMaxSize(unit: 'kb'),
                isDisallowed: true
            ),
            'password' => 'required|min:8|regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*\W)(?!.*\s).{8,}$/|same:confirm_password',
        ];
    }

    public function messages(): array
    {
        return [
            'f_name.required' => translate('The first name field is required'),
            'l_name.required' => translate('The last name field is required'),
            'phone.required' => translate('The phone field is required'),
            'phone.max' => translate('Enter a valid phone number of up to 20 characters.'),
            'phone.min' => translate('Phone number with a minimum length requirement of 4 characters'),
            'phone.regex' => translate('Phone number may contain only digits, optionally starting with +'),
            'country_code.regex' => translate('Country code must be 1 to 4 digits, optionally starting with +'),
            'country_code.required' => translate('The country code field is required'),
            'email.required' => translate('The email field is required'),
            'email.unique' => translate('Email has already been taken'),
            'image.required' => translate('The delivery man image field is required'),
            'image.mimes' => translate('The image type must be').getFileUploadFormats(skip: ['.svg', '.gif'], asMessage: 'true'),
            'image.max' => translate('The image may not be greater than :size MB', ['size' => getFileUploadMaxSize()]),
            'password.required' => translate('The password field is required'),
            'password.same' => translate('The password and confirm password must match'),
            'password.regex' => getPasswordComplexityMessage(),
            'password.min' => translate('The password must be at least :min characters', ['min' => 8]),
        ];
    }

    private function uniquePhoneRule(): UniqueDeliveryManPhone
    {
        return new UniqueDeliveryManPhone(
            deliveryManService: $this->deliveryManService,
            countryCode: $this->input('country_code'),
        );
    }
}
