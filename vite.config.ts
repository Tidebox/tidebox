import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig, loadEnv } from 'vite';

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');
    const devHost = env.VITE_DEV_HOST || 'localhost';
    const devOrigin = env.VITE_DEV_ORIGIN;
    const originUrl = devOrigin ? new URL(devOrigin) : null;

    return {
    server: {
        host: devHost,
        port: 5173,
        origin: devOrigin,
        cors: true,
        hmr: originUrl
            ? {
                  protocol: originUrl.protocol === 'https:' ? 'wss' : 'ws',
                  host: originUrl.hostname,
                  clientPort: Number(originUrl.port) || (originUrl.protocol === 'https:' ? 443 : 80),
              }
            : undefined,
    },
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts'],
            refresh: true,
            fonts: [
                bunny('Geist', {
                    weights: [400, 500, 600, 700],
                }),
            ],
        }),
        inertia(),
        tailwindcss(),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        wayfinder({
            formVariants: true,
        }),
    ],
    };
});
