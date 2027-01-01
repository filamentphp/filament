import { createPageResolver } from '@filament-hq/ui/pages';
import { registerMasks } from '@filament-hq/ui/react';
import { reverb } from '@filament-hq/ui/reverb';
import { createInertiaApp, type ResolvedComponent, router } from '@inertiajs/react';

import { ProjectViews } from './filament/project-views';
import { RatingField, type RatingFieldProps } from './filament/rating';
import { StatusColumn } from './filament/status-column';

registerMasks({
    cardNumber: (input) =>
        input.startsWith('34') || input.startsWith('37') ? '9999 999999 99999' : '9999 9999 9999 9999',
});

const pages = import.meta.glob<{ default: ResolvedComponent }>('./pages/**/*.tsx');

void createInertiaApp({
    // Filament's panel pages come from `@filament-hq/ui`, and the app's own from `./pages`.
    // Custom schema components register by the `type` the backend sends.
    resolve: createPageResolver(async (name) => (await pages[`./pages/${name}.tsx`]()).default, {
        realtime: reverb(),
        components: {
            rating: (props: RatingFieldProps, { slots }) => <RatingField {...props} slots={slots} />,
            'status-column': StatusColumn,
            'project-views': ProjectViews,
        },
    }),
    serverHead: true,
    progress: {
        color: 'var(--primary, var(--primary-500))',
    },
});

if (import.meta.env.DEV && typeof document !== 'undefined') {
    document.addEventListener('laravel:restarted', (event) => {
        event.preventDefault();
        router.reload();
    });
}
