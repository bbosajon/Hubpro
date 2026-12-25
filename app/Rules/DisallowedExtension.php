<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

class DisallowedExtension implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            return;
        }

        if (isDisallowedFileExtension(extension: $value->getClientOriginalExtension())) {
            $fail(translate('This file type is not allowed'));
        }
    }
}
