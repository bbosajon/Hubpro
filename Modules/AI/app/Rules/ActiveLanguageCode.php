<?php

namespace Modules\AI\app\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ActiveLanguageCode implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! in_array($value, $this->acceptedCodes(), true)) {
            $fail(translate('Please choose a valid language'));
        }
    }

    private function acceptedCodes(): array
    {
        $activeCodes = getActiveLanguageCodes();

        return array_values(array_unique([
            ...$activeCodes,
            ...array_map(fn (string $code): string => getLanguageCode(country_code: $code), $activeCodes),
        ]));
    }
}
