<?php

namespace App\Concerns;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

trait ProfileValidationRules
{
    /**
     * Get the validation rules used to validate user profiles.
     *
     * @return array<string, array<int, ValidationRule|array<mixed>|string>>
     */
    protected function profileRules(?int $userId = null): array
    {
        return [
            'name' => $this->nameRules(),
            'email' => $this->emailRules($userId),
        ];
    }

    /**
     * Get the validation rules used to validate user names.
     *
     * @return array<int, ValidationRule|array<mixed>|string>
     */
    protected function nameRules(): array
    {
        return ['required', 'string', 'max:255'];
    }

    /**
     * Get the validation rules used to validate user emails. An address is
     * taken whatever its case (the users_email_lower_unique index); callers
     * store it lowercased (self::normalEmail()).
     *
     * @return array<int, ValidationRule|Closure|array<mixed>|string>
     */
    protected function emailRules(?int $userId = null): array
    {
        return [
            'required',
            'string',
            'email',
            'max:255',
            static function (string $attribute, mixed $value, Closure $fail) use ($userId): void {
                $taken = User::query()
                    ->whereRaw('lower(email) = ?', [self::normalEmail($value)])
                    ->when($userId !== null, fn ($query) => $query->whereKeyNot($userId))
                    ->exists();

                if ($taken) {
                    $fail(__('validation.unique'));
                }
            },
        ];
    }

    /** An e-mail address the way it is stored: trimmed, lowercase. */
    protected static function normalEmail(mixed $email): string
    {
        return is_string($email) ? Str::lower(trim($email)) : '';
    }
}
