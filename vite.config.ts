import inertia from '@inertiajs/vite';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { readdirSync } from 'node:fs';
import { defineConfig } from 'vite';

/** One small stylesheet per website font (resources/css/fonts, from fonts.json): a page loads only the fonts it uses. */
const storefrontFonts = readdirSync('resources/css/fonts')
    .filter((file) => file.endsWith('.css'))
    .map((file) => `resources/css/fonts/${file}`);

export default defineConfig({
    plugins: [
        laravel({
            // The shop websites are their own small app (resources/js/storefront), uploaded to Netlify on their own.
            input: ['resources/css/app.css', 'resources/js/app.tsx', 'resources/js/storefront/main.tsx', ...storefrontFonts],
            refresh: true,
        }),
        inertia({ ssr: false }),
        react(),
        tailwindcss(),
    ],
    resolve: {
        alias: {
            '@': '/resources/js',
        },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
