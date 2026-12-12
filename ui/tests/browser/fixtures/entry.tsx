import { createRoot } from 'react-dom/client'

import {
    Entry,
    type EntryProps,
    registerComponents,
    Schema,
    type SchemaComponent,
    TextEntry,
    useComponentMethod,
} from '../../../react'
import { MethodsUrlContext } from '../../../react/call-method'

function Refresh({ componentKey }: { componentKey: string }) {
    const { write } = useComponentMethod(componentKey)

    return (
        <button type="button" onClick={() => void write('refresh', {})}>
            Refresh
        </button>
    )
}

registerComponents({
    summary: (props: EntryProps, children, _schema, key) => (
        <TextEntry {...props}>
            {children}
            <Refresh componentKey={key} />
        </TextEntry>
    ),
    score: (
        { maximum, ...props }: EntryProps & { maximum: number },
        children,
        _schema,
        _key,
        _layout,
        slots,
    ) => (
        <Entry
            {...props}
            slots={slots}
            renderValue={(value) => (
                <strong dir="ltr">{`${value} / ${maximum}`}</strong>
            )}
        >
            {children}
        </Entry>
    ),
})

declare global {
    interface Window {
        exampleSchema: SchemaComponent[]
    }
}

createRoot(document.getElementById('root')!).render(
    <MethodsUrlContext.Provider value="/">
        <main>
            <Schema schema={window.exampleSchema} />
        </main>
    </MethodsUrlContext.Provider>,
)
