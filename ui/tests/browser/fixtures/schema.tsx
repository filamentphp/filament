import {
    type ComponentRenderer,
    registerComponents,
    Schema,
    type SchemaComponent,
    UnorderedList,
} from '@filament-hq/ui/react'
import '@filament-hq/ui/theme.css'
import type { ReactNode } from 'react'
import { createRoot } from 'react-dom/client'

import { MethodsUrlContext } from '../../../react/call-method'

declare global {
    interface Window {
        exampleSchema: SchemaComponent[]
    }
}

function Card({ header = 'Overview' }: { header?: ReactNode }) {
    return <article>{header}</article>
}

const group: ComponentRenderer = (_props, children) => <div>{children}</div>
group.hideWhenEmpty = true

const orderedList: ComponentRenderer = (
    _props,
    _children,
    schema,
    _key,
    layout,
) => <Schema schema={schema} layout={layout} list="ol" />
orderedList.hideWhenEmpty = true

registerComponents({
    card: (_props, _children, _schema, _key, _layout, slots) => (
        <Card {...slots} />
    ),
    group,
    'ordered-list': orderedList,
    'direct-list': ({ items }: { items: SchemaComponent[] }) => (
        <UnorderedList schema={items} size={null} />
    ),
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
