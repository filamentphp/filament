import {
    Badge,
    builtInRenderers,
    type ComponentRenderer,
    registerComponents,
    Schema,
    type SchemaComponent,
    type TextColumnProps,
    UnorderedList,
    useSchemaVisibility,
} from '@filament-hq/ui/react'
import '@filament-hq/ui/theme.css'
import type { ReactNode } from 'react'
import { createRoot } from 'react-dom/client'

import {
    RatingField,
    type RatingFieldProps,
} from '../../../../laravel-php/demo/resources/js/filament/rating'
import { MethodsUrlContext } from '../../../react/call-method'
import { configureRealtime, type Realtime } from '../../../react/realtime'

declare global {
    interface Window {
        exampleSchema: SchemaComponent[]
        realtime?: Realtime
    }
}

configureRealtime(window.realtime)

function Card({ header = 'Overview' }: { header?: ReactNode }) {
    return <article>{header}</article>
}

function Summary({ schema }: { schema: SchemaComponent[] }) {
    const isVisible = useSchemaVisibility()
    return schema.some(isVisible) ? (
        <Schema schema={schema} />
    ) : (
        <p>No details</p>
    )
}

const summary: ComponentRenderer = (_props, { schema }) => (
    <Summary schema={schema} />
)
summary.layoutOnly = true

const group: ComponentRenderer = (_props, { children }) => <div>{children}</div>
group.hideWhenEmpty = true

const orderedList: ComponentRenderer = (_props, { schema, layout }) => (
    <Schema schema={schema} layout={layout} list="ol" />
)
orderedList.hideWhenEmpty = true

registerComponents({
    amount: builtInRenderers['text-input'],
    members: builtInRenderers.repeater,
    'office-image': builtInRenderers.image,
    summary,
    card: (_props, { slots }) => <Card {...slots} />,
    rating: (props: RatingFieldProps, { slots }) => (
        <RatingField {...props} slots={slots} />
    ),
    group,
    'ordered-list': orderedList,
    'direct-list': ({ items }: { items: SchemaComponent[] }) => (
        <UnorderedList schema={items} size={null} />
    ),
    metadata: () => <input type="hidden" name="source" value="profile" />,
    plain: ({ content }: { content: string | null }) =>
        content === null ? null : <span>{content}</span>,
    'status-column': ({ state }: TextColumnProps) => (
        <Badge>{state === 'open' ? 'Open' : 'Closed'}</Badge>
    ),
    embedded: ({ nodes, url }: { nodes: SchemaComponent[]; url: string }) => (
        <Schema schema={nodes} methodsUrl={url} />
    ),
    raw: (_props, { schema, layout }) => (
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
