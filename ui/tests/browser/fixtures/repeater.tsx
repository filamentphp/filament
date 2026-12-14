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
    tasks: (_props, children) => (
        <section aria-label="Tasks">{children}</section>
    ),
    task: (props: { done: boolean }, children) => (
        <fieldset>
            <legend>{props.done ? 'Done' : 'Pending'}</legend>
            {children}
        </fieldset>
    ),
})

createRoot(document.getElementById('root')!).render(
    <MethodsUrlContext.Provider value="/">
        <button>Before repeater</button>
        <Schema schema={window.exampleSchema} />
    </MethodsUrlContext.Provider>,
)
