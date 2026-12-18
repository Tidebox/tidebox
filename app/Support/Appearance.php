<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The theme: light, dark or system (each device follows its own setting).
 * Chosen once for the account and shared by the web app and the Android
 * app; the `appearance` cookie only covers the first paint and the pages
 * before signing in.
 */
final class Appearance
{
    public const VALUES = ['light', 'dark', 'system'];

    /** The account's choice, or null when it never chose one. */
    public static function of(?User $user): ?string
    {
        $value = $user?->appearance;

        return in_array($value, self::VALUES, true) ? $value : null;
    }

    /** What to render: the account's choice, else the cookie, else system. */
    public static function resolve(Request $request): string
    {
        $user = $request->user();
        $cookie = $request->cookie('appearance');

        return self::of($user instanceof User ? $user : null)
            ?? (in_array($cookie, self::VALUES, true) ? $cookie : 'system');
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return ['appearance' => ['required', 'string', Rule::in(self::VALUES)]];
    }

    public static function save(User $user, string $value): void
    {
        $user->forceFill(['appearance' => $value])->save();
    }
}
