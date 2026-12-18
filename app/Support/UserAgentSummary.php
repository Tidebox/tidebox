<?php

namespace App\Support;

/**
 * A short, human description of a browser User-Agent header ("Firefox",
 * "Windows"), good enough to recognise one's own computer on the quick
 * sign-in approval screen. Not a full parser: anything unknown is reported
 * as null and the raw header is shown next to it.
 */
final class UserAgentSummary
{
    /** Most specific first: Edge and Opera also announce Chrome, Chrome announces Safari. */
    private const BROWSERS = [
        '/\bEdg(?:e|A|iOS)?\/(\d+)/' => 'Edge',
        '/\b(?:OPR|Opera)\/(\d+)/' => 'Opera',
        '/\bSamsungBrowser\/(\d+)/' => 'Samsung Internet',
        '/\bVivaldi\/(\d+)/' => 'Vivaldi',
        '/\bYaBrowser\/(\d+)/' => 'Yandex Browser',
        '/\b(?:Firefox|FxiOS)\/(\d+)/' => 'Firefox',
        '/\b(?:Chrome|CriOS|Chromium)\/(\d+)/' => 'Chrome',
        '/\bVersion\/(\d+)[\d.]* (?:Mobile\/\S+ )?Safari\//' => 'Safari',
        '/\bcurl\/(\d+)/' => 'curl',
    ];

    private const SYSTEMS = [
        '/\bWindows NT 1\d\.\d/' => 'Windows',
        '/\bWindows\b/' => 'Windows',
        '/\b(?:iPhone|iPod)\b/' => 'iOS',
        '/\biPad\b/' => 'iPadOS',
        '/\bAndroid\b/' => 'Android',
        '/\bCrOS\b/' => 'ChromeOS',
        '/\bMac OS X\b|\bMacintosh\b/' => 'macOS',
        '/\bLinux\b|\bX11\b/' => 'Linux',
    ];

    /** A client-supplied header: printable, valid UTF-8, at most 255 characters. */
    public static function clean(?string $userAgent): ?string
    {
        if ($userAgent === null) {
            return null;
        }

        $userAgent = mb_scrub($userAgent, 'UTF-8');
        $userAgent = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $userAgent);
        $userAgent = mb_substr(trim($userAgent), 0, 255);

        return $userAgent === '' ? null : $userAgent;
    }

    /** "Firefox 133", or null when the browser is not recognised. */
    public static function browser(?string $userAgent): ?string
    {
        if ($userAgent === null || $userAgent === '') {
            return null;
        }

        foreach (self::BROWSERS as $pattern => $label) {
            if (preg_match($pattern, $userAgent, $match) === 1) {
                return isset($match[1]) ? $label.' '.$match[1] : $label;
            }
        }

        return null;
    }

    /**
     * "Firefox", "Chrome", ... without the version: the approximate hint
     * the app may see about a request before it proved it is allowed to
     * see more (the full header and the IP need the secret or the correct
     * match number). Null when the browser is not recognised.
     */
    public static function family(?string $userAgent): ?string
    {
        if ($userAgent === null || $userAgent === '') {
            return null;
        }

        foreach (self::BROWSERS as $pattern => $label) {
            if (preg_match($pattern, $userAgent) === 1) {
                return $label;
            }
        }

        return null;
    }

    /** "Windows", "Android", ... or null. */
    public static function system(?string $userAgent): ?string
    {
        if ($userAgent === null || $userAgent === '') {
            return null;
        }

        foreach (self::SYSTEMS as $pattern => $label) {
            if (preg_match($pattern, $userAgent) === 1) {
                return $label;
            }
        }

        return null;
    }
}
