<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The single place that decides which language a request is served in.
 *
 * The client stores an explicit choice in the plain (unencrypted) cookie
 * "locale"; without one the browser's Accept-Language header decides. The
 * same value is used for server messages (validation, mails, flashes) and
 * is shared with the client as the "locale" prop.
 */
final class Locale
{
    public const COOKIE = 'locale';

    public const DEFAULT = 'en';

    /** @var list<string> */
    public const SUPPORTED = ['en', 'it'];

    public static function isSupported(mixed $locale): bool
    {
        return is_string($locale) && in_array($locale, self::SUPPORTED, true);
    }

    public static function resolve(Request $request): string
    {
        $cookie = $request->cookies->get(self::COOKIE);

        if (self::isSupported($cookie)) {
            return $cookie;
        }

        return $request->getPreferredLanguage(self::SUPPORTED) ?? self::DEFAULT;
    }

    /** Resolve the locale and make it the application locale. */
    public static function apply(Request $request): string
    {
        $locale = self::resolve($request);

        if (app()->getLocale() !== $locale) {
            app()->setLocale($locale);
        }

        return $locale;
    }
}
