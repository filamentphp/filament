import '../css/app.css';
import { resolvePage } from '@filament-hq/ui/react';
import { createInertiaApp, type ResolvedComponent, router } from '@inertiajs/react';

const pages = import.meta.glob<{ default: ResolvedComponent }>('./pages/**/*.tsx');

void createInertiaApp({
    // Filament's panel pages come from `@filament-hq/ui`, and the app's own from `./pages`.
    resolve: (name) => resolvePage(name, async (name) => (await pages[`./pages/${name}.tsx`]()).default),
    serverHead: true,
    progress: {
        color: '#F53003',
    },
});

if (import.meta.env.DEV && typeof document !== 'undefined') {
    document.addEventListener('laravel:restarted', (event) => {
        event.preventDefault();
        router.reload();
    });
}
