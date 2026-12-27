#!/usr/bin/env node

// Copies Filament's frontend, and that of the app's Filament packages, into
// `node_modules` from an app's `postinstall` script, because `npm install`
// and `npm ci` remove the previous copy. Pass the same packages as the Vite
// plugin's `packages` option, in the same order.
// Usage: filament-ui [--path <ui directory>] [--package <crate or module>]... [--package-path <ui directory>]...

import { parseArgs } from 'node:util'

import { copyPackages } from './index.js'

const { values } = parseArgs({
    options: {
        path: { type: 'string' },
        package: { type: 'string', multiple: true, default: [] },
        'package-path': { type: 'string', multiple: true, default: [] },
    },
})

copyPackages(process.cwd(), {
    path: values.path,
    packages: [
        ...values.package,
        ...values['package-path'].map((packagePath) => ({ path: packagePath })),
    ],
})
