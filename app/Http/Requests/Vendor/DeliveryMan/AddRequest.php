<?php

namespace App\Http\Requests\Vendor\DeliveryMan;

use App\Http\Requests\BaseRequest;
use App\Rules\UniqueDeliveryManPhone;
use App\Services\New\DeliveryManService;

class AddRequest extends BaseRequest
{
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
            'email' => 'required|unique:delivery_men,email',
            'country_code' => ['required', 'regex:'.UniqueDeliveryManPhone::COUNTRY_CODE_PATTERN],
            'identity_image' => 'required|array',
            'identity_image.*' => 'mimes:jpg,jpeg,png,webp,gif,bmp,tif,tiff',
            'image' => 'required|mimes:jpg,jpeg,png,webp,gif,bmp,tif,tiff',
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
            'image.required' => translate('The image field is required'),
            'image.mimes' => translate('The image type must be').'.jpg, .png, .jpeg, .gif, .bmp, .tif, .tiff,.webp',
            'identity_image.required' => translate('The identity image is required'),
            'identity_image.array' => translate('The identity image type must be').'.jpg, .png, .jpeg, .gif, .bmp, .tif, .tiff,.webp',
            'identity_image.*.mimes' => translate('The identity image type must be').'.jpg, .png, .jpeg, .gif, .bmp, .tif, .tiff,.webp',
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
