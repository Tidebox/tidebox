<?php

namespace App\Http\Requests\Settings;

use App\Models\AppPassword;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Normalizer;

class AppPasswordStoreRequest extends FormRequest
{
    /** @var list<string>|null */
    private ?array $existingNames = null;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Tidy the name before it is validated: Unicode NFC, line breaks and
     * runs of white space become one space, no leading or trailing space.
     */
    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        if (! is_string($name)) {
            return;
        }

        if (class_exists(Normalizer::class) && mb_check_encoding($name, 'UTF-8')) {
            $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
        }

        $collapsed = preg_replace('/\s+/u', ' ', $name);

        $this->merge(['name' => trim($collapsed ?? $name)]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => [
                'bail',
                'required',
                'string',
                'max:'.AppPassword::NAME_MAX,
                // No control characters (white space was collapsed above).
                'not_regex:/[\x00-\x1F\x7F]/u',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (in_array(mb_strtolower((string) $value), $this->existingNames(), true)) {
                        $fail(__('connections.validation.name_taken'));
                    }
                },
            ],
        ];
    }

    /**
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (count($this->existingNames()) >= AppPassword::MAX_PER_USER) {
                    $validator->errors()->add('name', __('connections.validation.limit', [
                        'max' => AppPassword::MAX_PER_USER,
                    ]));
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => __('connections.validation.name_required'),
            'name.string' => __('connections.validation.name_required'),
            'name.max' => __('connections.validation.name_too_long', ['max' => AppPassword::NAME_MAX]),
            'name.not_regex' => __('connections.validation.name_invalid'),
        ];
    }

    /**
     * Lower-cased names of the user's app passwords, so "Laptop" and
     * "laptop" cannot both exist.
     *
     * @return list<string>
     */
    private function existingNames(): array
    {
        return $this->existingNames ??= $this->user()
            ->appPasswords()
            ->pluck('name')
            ->map(fn ($name): string => mb_strtolower((string) $name))
            ->values()
            ->all();
    }
}
