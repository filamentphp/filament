import { createPageResolver } from '@filament-hq/ui/pages'
import { createInertiaApp } from '@inertiajs/react'

// The browser fixtures serve only Filament's panel pages.
void createInertiaApp({
    resolve: createPageResolver(async (name) => {
        throw new Error(`The test app has no page named ${name}.`)
    }),
})
