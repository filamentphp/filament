import {
    registerMasks,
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

registerMasks({
    cardNumber: (input) =>
        input.startsWith('34') || input.startsWith('37')
            ? '9999 999999 99999'
            : '9999 9999 9999 9999',
})

createRoot(document.getElementById('root')!).render(
    <MethodsUrlContext.Provider value="/">
        <Schema schema={window.exampleSchema} />
    </MethodsUrlContext.Provider>,
)
