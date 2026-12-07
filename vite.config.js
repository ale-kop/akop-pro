import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import {ViteImageOptimizer} from 'vite-plugin-image-optimizer';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/kit.js'],
            refresh: true,
        }),
        tailwindcss(),
        process.env.NODE_ENV === 'production' && ViteImageOptimizer({
            png: { quality: 70 },
            jpg: { quality: 70 },
            jpeg: { quality: 70 },
            webp: { quality: 75 },
            gif: { optimizationLevel: 3 },
        })
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
