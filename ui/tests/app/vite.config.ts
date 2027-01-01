import filament from '@filament-hq/ui-vite-plugin'
import inertia from '@inertiajs/vite'
import react from '@vitejs/plugin-react'
import laravel from 'laravel-vite-plugin'
import { defineConfig, lazyPlugins } from 'vite-plus'

// Each backend's browser fixture serves this build from `public/build`.
export default defineConfig({
    plugins: lazyPlugins(() => [
        filament({ path: '../..' }),
        laravel({
            input: ['resources/js/app.tsx'],
            refresh: false,
            detectTls: false,
        }),
        inertia(),
        react(),
    ]),
})
