<?php

namespace App\Rules;

use App\Services\New\DeliveryManService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class UniqueDeliveryManPhone implements ValidationRule
{
    public const PHONE_PATTERN = '/^\+?\d+$/';

    public const COUNTRY_CODE_PATTERN = '/^\+?\d{1,4}$/';

    public function __construct(
        private readonly DeliveryManService $deliveryManService,
        private readonly ?string $countryCode,
        private readonly ?int $exceptId = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_scalar($value) || blank($value)) {
            return;
        }

        if ($this->deliveryManService->existsWithPhone(phone: (string) $value, countryCode: $this->countryCode, exceptId: $this->exceptId)) {
            $fail(translate('This phone number is already used by another delivery man with the same country code'));
        }
    }
}
