import { readFileSync } from 'node:fs'

export function heroiconPath(file) {
    return readFileSync(`ui/node_modules/heroicons/${file}.svg`, 'utf8').match(
        / d="([^"]+)"/,
    )[1]
}
