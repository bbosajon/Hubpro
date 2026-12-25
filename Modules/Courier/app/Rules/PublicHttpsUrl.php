<?php

namespace Modules\Courier\app\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Modules\Courier\app\Support\PublicUrlGuard;

class PublicHttpsUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! PublicUrlGuard::isSafe(url: $value)) {
            $fail(translate('The base URL must be an https address on the public internet.'));
        }
    }
}
