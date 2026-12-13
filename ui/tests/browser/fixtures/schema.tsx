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
    metadata: () => <input type="hidden" name="source" value="profile" />,
    plain: ({ content }: { content: string | null }) =>
        content === null ? null : <span>{content}</span>,
    raw: (_props, _children, schema, _key, layout) => (
        <Schema schema={schema} layout={layout} />
    ),
})

createRoot(document.getElementById('root')!).render(
    <MethodsUrlContext.Provider value="/">
        <main>
            <h1>Workspace settings</h1>
            <Schema
                schema={window.exampleSchema}
                layout={{ columns: { lg: 2 } }}
            />
        </main>
    </MethodsUrlContext.Provider>,
)
