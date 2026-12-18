import { createInertiaApp } from '@inertiajs/vue3';
import { createSSRApp, h } from 'vue';
import AppContextMenu from '@/components/shell/AppContextMenu.vue';
import { applyAppearance, initializeTheme } from '@/composables/useAppearance';
import type { Locale } from '@/i18n';
import { applyLocale, i18n } from '@/i18n';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import OnboardingLayout from '@/layouts/OnboardingLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { initializeFlashToast } from '@/lib/flashToast';
import type { Appearance } from '@/types';

const appName = import.meta.env.VITE_APP_NAME || 'Tidebox';

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case name.startsWith('share/'):
                return null;
            case name.startsWith('auth/'):
                return AuthLayout;
            case name.startsWith('onboarding/'):
                return OnboardingLayout;
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    setup({ el, App, props, plugin }) {
        const sharedProps = props.initialPage.props as {
            locale?: Locale;
            appearance?: Appearance;
        };

        applyLocale(sharedProps.locale === 'it' ? 'it' : 'en');

        const sharedAppearance = sharedProps.appearance;
        const appearance: Appearance =
            sharedAppearance === 'light' || sharedAppearance === 'dark'
                ? sharedAppearance
                : 'system';

        applyAppearance(appearance);
        initializeTheme(appearance);

        const app = createSSRApp({
            // The app-wide right-click menu sits beside every page.
            render: () => [h(App, props), h(AppContextMenu)],
        })
            .use(plugin)
            .use(i18n);

        if (el) {
            app.mount(el);
        }

        return app;
    },
    progress: {
        // The primary colour of the light theme (--cs-primary).
        color: '#006a71',
    },
});

// This will listen for flash toast data from the server...
initializeFlashToast();
