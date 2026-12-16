import tailwindcss from '@tailwindcss/vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig, lazyPlugins } from 'vite-plus';

const dockerDev = process.env.AYDRA_VITE_DEV === '1';

export default defineConfig({
    plugins: lazyPlugins(() => [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/js/passkeys.js',
                'resources/js/storefront/product-selection.js',
            ],
            refresh: true,
            ...(dockerDev ? { hotFile: '/app/vite-state/hot' } : {}),
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
            ],
        }),
        tailwindcss(),
    ]),
    server: {
        ...(dockerDev ? {
            host: '0.0.0.0',
            port: 5173,
            strictPort: true,
            origin: 'http://localhost:5173',
            hmr: { host: 'localhost', clientPort: 5173 },
            cors: { origin: /^http:\/\/([a-z0-9-]+\.)*aydra-dev\.localhost:8080$/i },
        } : { cors: true }),
        watch: {
            ignored: [
                '**/.agents/**',
                '**/.claude/**',
                '**/.cursor/**',
                '**/.junie/**',
                '**/storage/framework/views/**',
                '**/vendor/**',
            ],
        },
    },
});
