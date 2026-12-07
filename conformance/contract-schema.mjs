// Writes contract.schema.json, the JSON Schema of the props and responses that
// the Rust and Go packages send to the shared frontend, from the types in
// ui/core/contract.ts. With `--check`, fails instead when the file is stale.

import { readFileSync, writeFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { createGenerator } from 'ts-json-schema-generator'

const contract = fileURLToPath(
    new URL('../ui/core/contract.ts', import.meta.url),
)
const output = fileURLToPath(new URL('contract.schema.json', import.meta.url))

const generate = (path, type) =>
    createGenerator({
        path,
        type,
        expose: 'export',
        skipTypeCheck: true,
    }).createSchema(type)

// Every exported type but the generic `MethodResponse`, which only an alias
// can start from.
const schema = generate(contract, '*')
schema.definitions.MethodResponse = generate(
    fileURLToPath(new URL('contract.ts', import.meta.url)),
    'MethodResponseRoot',
).definitions.MethodResponse

// TypeScript can't say "any text but a built-in type", so a malformed built-in
// component would still match `CustomSchemaComponent`. Keep custom components
// to the types that `SchemaComponentProps` doesn't name.
const builtIns = Object.keys(schema.definitions.SchemaComponentProps.properties)
schema.definitions.CustomSchemaComponent.properties.type.not = {
    enum: builtIns,
}

const json = `${JSON.stringify(schema, null, 4)}\n`

if (process.argv.includes('--check')) {
    if (readFileSync(output, 'utf8') !== json) {
        console.error(
            'conformance/contract.schema.json is stale. Run `npm run schema` in conformance/.',
        )
        process.exit(1)
    }
} else {
    writeFileSync(output, json)
}
