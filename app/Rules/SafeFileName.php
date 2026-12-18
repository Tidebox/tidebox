<?php

namespace App\Rules;

use App\Support\FileName;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The value can be the name of a file or folder (see App\Support\FileName).
 * The rule validates the NFC form; store FileName::normalize($value).
 */
class SafeFileName implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail(__('files.name.invalid'));

            return;
        }

        if ($reason = FileName::invalidReason(FileName::normalize($value))) {
            $fail(__('files.name.'.$reason));
        }
    }
}
