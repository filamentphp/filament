import { createPageResolver } from '@filament-hq/ui/pages';
import { registerMasks } from '@filament-hq/ui/react';
import { reverb } from '@filament-hq/ui/reverb';
import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react';

import { ProjectViews } from './filament/project-views';
import { RatingField, type RatingFieldProps } from './filament/rating';
import { StatusColumn } from './filament/status-column';

registerMasks({
    cardNumber: (input) =>
        input.startsWith('34') || input.startsWith('37') ? '9999 999999 99999' : '9999 9999 9999 9999',
});

const pages = import.meta.glob<{ default: ResolvedComponent }>('./pages/**/*.tsx');

void createInertiaApp({
    resolve: createPageResolver(async (name) => (await pages[`./pages/${name}.tsx`]()).default, {
        realtime: reverb(),
        components: {
            rating: (props: RatingFieldProps, { slots }) => <RatingField {...props} slots={slots} />,
            'status-column': StatusColumn,
            'project-views': ProjectViews,
        },
    }),
    progress: {
        color: 'var(--primary, var(--primary-500))',
    },
});
