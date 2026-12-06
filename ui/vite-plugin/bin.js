#!/usr/bin/env node

// Copies Filament's frontend into `node_modules` from an app's `postinstall`
// script, because `npm install` and `npm ci` remove the previous copy.
// Usage: filament-ui [--path <ui directory>]

import { parseArgs } from 'node:util'

import { checkPeerDependencies, copyUi, resolveUi } from './index.js'

const { values } = parseArgs({ options: { path: { type: 'string' } } })
const root = process.cwd()

const source = resolveUi(root, values.path)

copyUi(source, root)
checkPeerDependencies(source, root)
