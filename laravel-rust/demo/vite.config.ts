import filament from '@filament-hq/ui-vite-plugin';
import inertia from '@inertiajs/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig, lazyPlugins } from 'vite-plus';

import lint from '../../ui/lint.config';

export default defineConfig({
    lint: {
        extends: [lint],
        ignorePatterns: ['public/**', 'bootstrap/ssr/**', 'storage/**', 'target/**'],
        options: { denyWarnings: true, typeAware: true, typeCheck: true },
    },
    fmt: {
        printWidth: 120,
        tabWidth: 4,
        singleQuote: true,
        ignorePatterns: ['**/*.md', 'resources/views/**'],
    },
    plugins: lazyPlugins(() => [
        // Copies the monorepo's UI; apps leave out `path` to use the installed Filament package's.
        filament({ path: '../../ui', packages: [{ path: 'packages/billing/ui' }] }),
        laravel({
            input: ['resources/css/filament/admin/theme.css', 'resources/js/app.tsx'],
            refresh: ['resources/views/**'],
            // The Laravel Rust server uses HTTP by default.
            detectTls: false,
        }),
        inertia(),
        react(),
    ]),
    server: {
        host: 'localhost',
        // The app writes to storage/ and Cargo to target/: neither is a change to the frontend.
        watch: { ignored: ['**/storage/**', '**/target/**'] },
    },
});
