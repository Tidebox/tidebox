<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-appearance="{{ $appearance ?? 'system' }}" @class(['dark' => ($appearance ?? 'system') === 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">

        {{-- Installable app (PWA). The manifest and the icons are static files
             in public/, generated from resources/brand/icon.svg by
             scripts/generate-icons.mjs. The theme colours match the surface
             colours below, so the status bar blends into the header; the
             script further down keeps them in step with the chosen theme.
             Not on public share pages: the app is the owner's, and the share
             host serves no manifest. --}}
        @unless (request()->routeIs('share.*') || \App\Http\Middleware\RestrictShareHost::isShareHost(request()))
            <link rel="manifest" href="/manifest.webmanifest">
        @endunless
        <meta name="application-name" content="Tidebox">
        <meta name="theme-color" content="#f4fbfb" media="(prefers-color-scheme: light)">
        <meta name="theme-color" content="#0e1415" media="(prefers-color-scheme: dark)">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-title" content="Tidebox">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">

        {{-- Theme, before the first paint. One mechanism for the whole app:
             the `appearance` cookie (light / dark / system, validated by
             HandleAppearance) lands in data-appearance on <html>; the `dark`
             class follows it, and for "system" the OS preference, also when
             that changes while the page is open. useAppearance() changes the
             attribute and the cookie together; everything themed (the design
             tokens in app.css, every `dark:` utility) reads only the class.
             The theme-color metas follow the class so the status bar of an
             installed app matches the header (surface colour). --}}
        <script @if (Vite::cspNonce()) nonce="{{ Vite::cspNonce() }}" @endif>
            (function () {
                var root = document.documentElement;
                var media = window.matchMedia('(prefers-color-scheme: dark)');

                root.dataset.appearance = @json($appearance ?? 'system');

                var apply = function () {
                    var appearance = root.dataset.appearance;
                    var dark = appearance === 'dark' || (appearance !== 'light' && media.matches);

                    root.classList.toggle('dark', dark);
                };

                var syncThemeColor = function () {
                    var color = root.classList.contains('dark') ? '#0e1415' : '#f4fbfb';

                    document.querySelectorAll('meta[name="theme-color"]').forEach(function (meta) {
                        if (meta.getAttribute('content') !== color) {
                            meta.setAttribute('content', color);
                        }
                    });
                };

                apply();
                syncThemeColor();

                if (media.addEventListener) {
                    media.addEventListener('change', apply);
                }

                if (window.MutationObserver) {
                    new MutationObserver(function (records) {
                        records.forEach(function (record) {
                            if (record.attributeName === 'data-appearance') {
                                apply();
                            }
                        });

                        syncThemeColor();
                    }).observe(root, {
                        attributes: true,
                        attributeFilter: ['class', 'data-appearance'],
                    });
                }
            })();
        </script>

        {{-- The page background before app.css arrives (the surface token). --}}
        <style>
            html {
                background-color: #f4fbfb;
            }

            html.dark {
                background-color: #0e1415;
            }

            /* viewport-fit=cover lets an installed app draw under a notch or
               a rounded corner in landscape: keep the content beside them.
               The shell header and sidebar pad themselves (top, bottom and
               the fixed off-canvas sidebar); the page scroller keeps its
               last row above a home indicator. */
            body {
                padding-left: env(safe-area-inset-left, 0px);
                padding-right: env(safe-area-inset-right, 0px);
            }

            #shell-main {
                padding-bottom: env(safe-area-inset-bottom, 0px);
            }
        </style>

        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        {{-- Geist is downloaded at build time by laravel-vite-plugin and served
             from /build; Outfit (titles) and the icon font are bundled through
             resources/css/app.css. --}}
        @fonts

        @vite(['resources/css/app.css', 'resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        {{-- The account's colour palette (App\Support\Palette): after app.css so
             its tokens win; the page swaps it live (resources/js/lib/palette.ts). --}}
        <style id="tidebox-palette">{!! \App\Support\Palette::css(auth()->user()) !!}</style>
        <x-inertia::head>
            <title>{{ config('app.name', 'Laravel') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
