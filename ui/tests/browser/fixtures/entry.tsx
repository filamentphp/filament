import { createRoot } from 'react-dom/client'

import {
    Entry,
    type EntryProps,
    registerComponents,
    RepeatableTableCells,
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
    office: ({ region }: { region: string }, _children, schema) => (
        <tr aria-label={region}>
            <RepeatableTableCells schema={schema} />
        </tr>
    ),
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
            renderState={(state) => (
                <strong dir="ltr">{`${state} / ${maximum}`}</strong>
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
