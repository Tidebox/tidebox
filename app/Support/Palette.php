<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Validation\Rule;

/**
 * The colour palette of the app (users.palette): a preset or a custom seed
 * colour, with the Material 3 tokens the browser generated from it
 * (resources/js/lib/palette.ts) for the light and the dark theme. The
 * server never trusts those values as CSS: only the listed token names and
 * "#rrggbb" values are stored and written into the page head, so the
 * first paint already has the chosen colours.
 */
final class Palette
{
    /** @var list<string> */
    public const PRESETS = ['tide', 'ocean', 'forest', 'lavender', 'rose', 'amber'];

    /** CSS variables (without --cs-) a palette may set: the same list as lib/palette.ts. */
    public const TOKENS = [
        'primary', 'on-primary', 'primary-container', 'on-primary-container', 'inverse-primary',
        'surface-tint', 'primary-fixed', 'primary-fixed-dim', 'on-primary-fixed', 'on-primary-fixed-variant',
        'secondary', 'on-secondary', 'secondary-container', 'on-secondary-container',
        'secondary-fixed', 'secondary-fixed-dim', 'on-secondary-fixed', 'on-secondary-fixed-variant',
        'tertiary', 'on-tertiary', 'tertiary-container', 'on-tertiary-container',
        'tertiary-fixed', 'tertiary-fixed-dim', 'on-tertiary-fixed', 'on-tertiary-fixed-variant',
        'background', 'on-background', 'surface', 'surface-dim', 'surface-bright', 'surface-variant',
        'on-surface', 'on-surface-variant', 'surface-container-lowest', 'surface-container-low',
        'surface-container', 'surface-container-high', 'surface-container-highest',
        'inverse-surface', 'inverse-on-surface', 'outline', 'outline-variant',
    ];

    private const HEX = '/^#[0-9a-fA-F]{6}$/';

    /**
     * Validation rules; a null palette is the built-in one.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        $rules = [
            'palette' => ['nullable', 'array:name,seed,light,dark'],
            'palette.name' => ['required_with:palette', 'string', Rule::in([...self::PRESETS, 'custom'])],
            'palette.seed' => ['required_with:palette', 'string', 'regex:'.self::HEX],
            'palette.light' => ['required_with:palette', 'array:'.implode(',', self::TOKENS)],
            'palette.dark' => ['required_with:palette', 'array:'.implode(',', self::TOKENS)],
        ];

        foreach (['light', 'dark'] as $theme) {
            $rules["palette.{$theme}.*"] = ['required', 'string', 'regex:'.self::HEX];
        }

        return $rules;
    }

    /**
     * The validated palette as stored (null for the built-in one or the
     * plain "tide" preset).
     *
     * @param  array<string, mixed>|null  $palette
     * @return array{name: string, seed: string, light: array<string, string>, dark: array<string, string>}|null
     */
    public static function normalize(?array $palette): ?array
    {
        if ($palette === null || $palette['name'] === 'tide') {
            return null;
        }

        $tokens = fn (array $values): array => collect(self::TOKENS)
            ->filter(fn (string $token): bool => isset($values[$token]))
            ->mapWithKeys(fn (string $token): array => [$token => strtolower((string) $values[$token])])
            ->all();

        return [
            'name' => (string) $palette['name'],
            'seed' => strtolower((string) $palette['seed']),
            'light' => $tokens((array) $palette['light']),
            'dark' => $tokens((array) $palette['dark']),
        ];
    }

    /**
     * The palette's choice for the pages: name and seed.
     *
     * @return array{name: string, seed: string}|null
     */
    public static function choice(?User $user): ?array
    {
        $palette = self::stored($user);

        return $palette ? ['name' => $palette['name'], 'seed' => $palette['seed']] : null;
    }

    /** The <style> text for the page head ('' for the built-in palette). */
    public static function css(?User $user): string
    {
        $palette = self::stored($user);

        if ($palette === null) {
            return '';
        }

        $block = fn (array $values): string => collect($values)
            ->filter(fn ($value, $token): bool => in_array($token, self::TOKENS, true)
                && is_string($value) && preg_match(self::HEX, $value) === 1)
            ->map(fn (string $value, string $token): string => "--cs-{$token}:{$value};")
            ->implode('');

        return ':root{'.$block($palette['light'] ?? []).'}.dark{'.$block($palette['dark'] ?? []).'}';
    }

    /** @return array<string, mixed>|null */
    private static function stored(?User $user): ?array
    {
        $palette = $user?->palette;

        return is_array($palette) && isset($palette['name'], $palette['seed']) ? $palette : null;
    }
}
