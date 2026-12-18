<?php

namespace App\Support;

use Illuminate\Validation\Rule;

/**
 * The colour and icon a folder can be given (files.color, files.icon).
 *
 * Both are names, never raw values: a colour is one of the folder colour
 * roles of the design system (--cs-folder-<name> in resources/css/app.css,
 * with a light and a dark tone), an icon one of the Material Symbols listed
 * here. Null means the default look (the primary colour, the plain folder
 * glyph). The browser keeps the same lists in resources/js/lib/folderAppearance.ts
 * and the Android app in its theme; add a value to all of them together.
 */
final class FolderAppearance
{
    /** @var list<string> */
    public const COLORS = [
        'red',
        'orange',
        'amber',
        'green',
        'teal',
        'blue',
        'indigo',
        'purple',
        'pink',
        'grey',
    ];

    /** @var list<string> */
    public const ICONS = [
        'work',
        'school',
        'home',
        'favorite',
        'star',
        'photo_camera',
        'music_note',
        'movie',
        'description',
        'receipt_long',
        'account_balance',
        'savings',
        'code',
        'sports_esports',
        'flight',
        'pets',
        'lock',
        'inventory_2',
    ];

    /**
     * Validation rules for the two fields of a request; null (or absent)
     * resets to the default look.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'color' => ['sometimes', 'nullable', 'string', Rule::in(self::COLORS)],
            'icon' => ['sometimes', 'nullable', 'string', Rule::in(self::ICONS)],
        ];
    }

    /**
     * The appearance fields a validated request sent (absent ones are left
     * out, so they stay as they are; null resets one to the default).
     *
     * @param  array<string, mixed>  $data
     * @return array{color?: string|null, icon?: string|null}
     */
    public static function from(array $data): array
    {
        $appearance = [];

        foreach (['color', 'icon'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field];
                $appearance[$field] = is_string($value) && $value !== '' ? $value : null;
            }
        }

        return $appearance;
    }
}
