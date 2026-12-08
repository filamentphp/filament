import { Schema, type SchemaComponent } from '@filament-hq/ui/react'
import '@filament-hq/ui/theme.css'
import { createRoot } from 'react-dom/client'

import { MethodsUrlContext } from '../../../react/call-method'

declare global {
    interface Window {
        exampleSchema: SchemaComponent[]
    }
}

createRoot(document.getElementById('root')!).render(
    <MethodsUrlContext.Provider value="/methods">
        <button>Before repeater</button>
        <Schema schema={window.exampleSchema} />
    </MethodsUrlContext.Provider>,
)
