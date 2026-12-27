import filament from '@filament-hq/ui-vite-plugin';
import inertia from '@inertiajs/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig, lazyPlugins } from 'vite-plus';

import lint from '../../ui/lint.config';

export default defineConfig({
    lint: {
        extends: [lint],
        ignorePatterns: ['public/**', 'storage/**', 'vendor/**'],
        options: { denyWarnings: true, typeAware: true, typeCheck: true },
    },
    fmt: {
        printWidth: 120,
        tabWidth: 4,
        singleQuote: true,
        ignorePatterns: ['**/*.md', 'resources/views/**'],
    },
    plugins: lazyPlugins(() => [
        // Copies the monorepo's UI; Composer apps must also set `path` explicitly.
        filament({ path: '../../ui', packages: [{ path: 'packages/billing/ui' }] }),
        laravel({
            input: ['resources/css/app.css', 'resources/css/filament/admin/theme.css', 'resources/js/app.tsx'],
            refresh: false,
            detectTls: false,
        }),
        inertia(),
        react(),
    ]),
    server: {
        host: 'localhost',
        watch: { ignored: ['**/storage/**'] },
    },
});
