import {
    registerComponents,
    Schema,
    type SchemaComponent,
} from '@filament-hq/ui/react'
import '@filament-hq/ui/theme.css'
import { createRoot } from 'react-dom/client'

import { MethodsUrlContext } from '../../../react/call-method'

declare global {
    interface Window {
        exampleSchema: SchemaComponent[]
    }
}

registerComponents({
    raw: (_props, _children, schema, _key, columns) => (
        <Schema schema={schema} columns={columns} />
    ),
})

createRoot(document.getElementById('root')!).render(
    <MethodsUrlContext.Provider value="/">
        <main>
            <h1>Workspace settings</h1>
            <Schema schema={window.exampleSchema} columns={2} />
        </main>
    </MethodsUrlContext.Provider>,
)
