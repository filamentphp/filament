#!/usr/bin/env node

// Copies Filament's frontend into `node_modules` from an app's `postinstall`
// script, because `npm install` and `npm ci` remove the previous copy.
// Usage: filament-ui [--path <ui directory>]

import { parseArgs } from 'node:util'

import { copyUi, resolveUi } from './index.js'

const { values } = parseArgs({ options: { path: { type: 'string' } } })
const root = process.cwd()

copyUi(resolveUi(root, values.path), root)
