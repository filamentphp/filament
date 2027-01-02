---
title: Custom components
---

## Introduction

A custom component's backend sends a node with its own `type` and props. Register a React renderer for that `type` in the `components` option of `createPageResolver()`. For example, the [Laravel PHP](../../laravel-php/docs/03-schemas/05-custom-components.md#building-custom-components) example sends `status-card` with a `status` prop, and the [Laravel Rust](../../laravel-rust/docs/03-schemas/05-custom-components.md) and [Laravel Go](../../laravel-go/docs/03-schemas/05-custom-components.md) examples send `badge` with a `label` prop:

```tsx
import { createPageResolver } from '@filament-hq/ui/pages'
import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react'

const pages = import.meta.glob<{ default: ResolvedComponent }>(
    './pages/**/*.tsx',
)

void createInertiaApp({
    resolve: createPageResolver(
        async (name) => (await pages[`./pages/${name}.tsx`]()).default,
        {
            components: {
                'status-card': ({ status }: { status: string }) => <p>{status}</p>,
                badge: ({ label }: { label: string }) => <span>{label}</span>,
            },
        },
    ),
})
```

Registering a built-in `type`, such as `text-input`, replaces Filament's renderer with yours. A new renderer doesn't inherit the original renderer's settings.

An app page that renders a `Schema` itself, outside a panel, calls `registerComponents()` with the same map before it renders.

When the browser receives a `type` with no renderer, such as when a package's frontend isn't built, Filament shows "Unable to load." in its place and, in development, logs the `type` to the console. A renderer that throws shows the same message, and the rest of the page keeps working.

You may use Filament's [dropdowns, links, pagination and loading indicators](shared-controls) in your renderer or on an application page.

Filament calls the renderer as a function, so don't call React hooks in it directly. Put the component in its own file, such as `resources/js/filament/status-card.tsx`, call hooks there, and put its CSS in the panel's [theme](themes#styling-custom-components).

## Replacing a component for one panel

Pass `panelComponents` to `createPageResolver()`, keyed by panel ID. Filament ignores unknown panel IDs and falls back to the application's renderer for types you don't replace:

```tsx
import { createPageResolver } from '@filament-hq/ui/pages'
import type { ResolvedComponent } from '@inertiajs/react'

const pages = import.meta.glob<{ default: ResolvedComponent }>('./pages/**/*.tsx')

export const resolve = createPageResolver(
    async (name) => (await pages[`./pages/${name}.tsx`]()).default,
    {
        components: {
            badge: ({ label }: { label: string }) => <span>{label}</span>,
        },
        panelComponents: {
            admin: {
                badge: ({ label }: { label: string }) => <strong>{label}</strong>,
            },
        },
    },
)
```

If you register components directly, pass the panel ID as the second argument before `createInertiaApp()`. Without a panel ID, `registerComponents()` also applies to schemas outside a panel:

```tsx
import { registerComponents } from '@filament-hq/ui/react'

registerComponents({
    badge: ({ label }: { label: string }) => <strong>{label}</strong>,
}, 'admin')
```

## Reusing a built-in renderer

If your component sends the same props and child schemas as a built-in, register its original renderer under your own `type`. `builtInRenderers` includes the settings Filament uses for [value conversion](custom-fields#converting-values-when-props-change), cloning, slots, repeated IDs and visibility:

```tsx
import { builtInRenderers, registerComponents } from '@filament-hq/ui/react'

registerComponents({
    amount: builtInRenderers['text-input'],
    members: builtInRenderers.repeater,
})
```

Your backend still supplies the component's methods and state. For example, a repeater needs item keys, item schemas and the methods for the edits you enable. Keep the original `type` for structural nodes such as `slot` and `form` so Filament can find named slots and fill modal forms.

An alias shares the original function, so change settings only on a new wrapper. Pass it the original context and copy the built-in settings onto it, even when replacing the same `type`:

```tsx
import { builtInRenderers, type ComponentRenderer, registerComponents, type SelectFieldProps } from '@filament-hq/ui/react'

const select: ComponentRenderer<SelectFieldProps> = (props, context) => (
    <div className="app-select">{builtInRenderers.select(props, context)}</div>
)

registerComponents({ select: Object.assign(select, builtInRenderers.select) })
```

### Reusing standalone images

Use the exported `Image` and `ImageProps` in a custom renderer, or register `builtInRenderers.image` under your component's type:

```tsx
import { Image, type ImageProps, registerComponents } from '@filament-hq/ui/react'

registerComponents({
    'office-image': (props: ImageProps) => <Image {...props} />,
})
```

Send `url`, `alt`, `imageWidth`, `imageHeight`, `alignment`, `tooltip` and `circular`, with optional `extraAttributes`. Dimensions accept numbers in pixels or CSS lengths; the defaults are automatic width, `8rem` height, `start` alignment, no tooltip and `false` for `circular`.

Provide meaningful `alt` for informative images or an empty string for decoration. Decorative images are hidden from assistive technology and ignore tooltips; informative tooltips describe the image on hover and focus, and an identical tooltip is omitted to avoid repeating the alt text. Relative, HTTP(S), `blob:` and `data:image/` URLs are accepted, and image-serving endpoints must authorize private-file access regardless of visibility.

Expressions and hidden state use the same schema rendering APIs as other components. Extra attributes cannot replace the image's source, dimensions or accessible name, or add event handlers. They may add `srcset` and `sizes` for responsive images.

## Rendering a component

A renderer receives the node's `props` and a `ComponentRendererContext` object. Destructure the properties you need:

- `children`, its rendered child components.
- `schema`, its child nodes.
- `key`, its absolute key, or `''` when it has none.
- `layout`, its child schema's `SchemaLayout`.
- `gridContainer`, whether descendants measure their breakpoints against this component. Filament applies `fi-grid-ctn` to the wrapper automatically. When rendering an unwrapped schema, apply it to your own container if `gridContainer` is true.
- `slots`, its rendered [named slots](#rendering-named-slots).
- `surfaces`, its [modal definitions](actions-and-modals#opening-a-modal-from-a-custom-component), if any.

Render `children` to show the component's children in their [layout](pages-and-schemas#laying-out-a-schema):

```tsx
import { registerComponents } from '@filament-hq/ui/react'
import type { ReactNode } from 'react'

interface CardProps {
    title: string
    children: ReactNode
}

export function Card({ title, children }: CardProps) {
    return (
        <div className="app-card">
            <h3>{title}</h3>
            {children}
        </div>
    )
}

registerComponents({
    card: (props: { title: string }, { children }) => (
        <Card {...props}>{children}</Card>
    ),
})
```

To follow the surrounding schema's heading level instead of always using `<h3>`, use [`useHeading()`](pages-and-schemas#nesting-headings-in-a-custom-layout).

To wrap the children yourself, render `<Schema schema={schema} layout={layout} />` instead. Pass `list="ul"` or `list="ol"` to render each visible child in a `<li>`.

When the backend defers your component, `Schema` shows the loading indicator and handles retries before calling your renderer. When it defers only the child schema, your renderer runs immediately. Render `children` or pass the child nodes to `Schema` as usual so Filament can detect when they come into view.

### Checking for visible children

Use `useSchemaVisibility()` inside your React component to show a placeholder when no child is visible. It checks `hidden`, `hiddenWhen` and the renderer's `hideWhenEmpty` setting against the surrounding form:

```tsx
import { type ComponentRenderer, Schema, type SchemaComponent, useSchemaVisibility } from '@filament-hq/ui/react'

function Summary({ schema }: { schema: SchemaComponent[] }) {
    const isVisible = useSchemaVisibility()

    return schema.some(isVisible) ? <Schema schema={schema} /> : <p>No details</p>
}

export const summary: ComponentRenderer = (_props, { schema }) => <Summary schema={schema} />
summary.layoutOnly = true
```

Set `layoutOnly` on a layout that shares the surrounding state. This keeps actions without triggers registered outside the layout so they don't count as visible children.

When your layout reads a visible child's props directly, use `const resolveProps = useSchemaProps()` and call `resolveProps(child)`. This evaluates expressions against the form's current values and scopes HTML IDs to the repeated item.

### Keeping inactive panels mounted

Use `SchemaPanel` inside a custom layout to keep fields and errors mounted while a panel is closed. Set `active` on the open panel and open it in `onReveal` so validation can focus an invalid field. Deferred children wait until their panel is active.

```tsx
import { SchemaPanel, type SchemaComponent, Schema } from '@filament-hq/ui/react'

export function BillingPanel({ active, open, schema }: {
    active: boolean
    open: () => void
    schema: SchemaComponent[]
}) {
    return (
        <SchemaPanel active={active} onReveal={open}>
            <Schema schema={schema} />
        </SchemaPanel>
    )
}
```

For a tab list, use the built-in `tabs` renderer with keyed `tab` children. `TabsProps` configures the group and `TabProps` configures each header. Each tab's `schema` contains its panel content.

Set `tabQueryStringKey` to the query parameter that stores the selected tab. Set `tabQueryStringHistory` to `true` to add a browser history entry when the user selects a tab.

If you set `lazyLoadedBadge` on a tab, provide a `getBadge` method on that tab. Return `PreparedProps<TabBadgeProps>` with `props` and any `expressions` the browser should follow.

### Arranging children with flex

Use the built-in `flex` renderer, or pass the child schema and layout to `Flex` from your own renderer:

```tsx
import { type ComponentRenderer, Flex, type FlexProps } from '@filament-hq/ui/react'

export const split: ComponentRenderer<FlexProps> = (props, { schema, layout }) => (
    <Flex {...props} schema={schema} layout={layout} />
)
split.layoutOnly = true
```

`FlexProps` supplies `from` (`default`, `sm`, `md`, `lg`, `xl`, `2xl`), `alignment` and `verticalAlignment`. `default` keeps a row at every width; the other breakpoints stack children below the same widths as the schema grid. Horizontal alignment defaults to `start`, and vertical alignment defaults to `start`.

Each child node may set top-level `grow: false` to keep its natural width. Omission enables equal growth; `growWhen` supplies a boolean expression against the surrounding form state. `Schema` applies growth to custom components, fields and entries without passing these settings to their renderers.

Flex uses the child schema's gap, ignores its grid columns and immediate child spans, and preserves the schema's reading and keyboard order in left-to-right and right-to-left pages. It does not add a form or state scope.

### Rendering formatted content

For a prop that accepts ordinary strings and explicit HTML, use `TextContent`. In [Laravel PHP](../../laravel-php/docs/03-schemas/04-primes.md#rendering-html), send the result of `Filament\Html::content()`. In Laravel Rust and Laravel Go, pass `HtmlString` or `HTMLString` directly.

Render a string as a React child. Explicit HTML arrives as an object with `html` and `plain`. Sanitize `html` before rendering it. If you render on the server, keep the plain text until React hydrates the component:

```tsx
import { sanitizeRichContent, type TextContent } from '@filament-hq/ui/react'
import { useSyncExternalStore } from 'react'

const subscribe = () => () => {}

export function OrderNotes({ content }: { content: TextContent }) {
    const source = useSyncExternalStore(
        subscribe,
        () => typeof content === 'string' ? null : content.html,
        () => null,
    )
    const plain = typeof content === 'string' ? content : content.plain

    if (!source) {
        return <p>{plain}</p>
    }

    const { html } = sanitizeRichContent(source, { inline: true, applicationHtml: true })

    return html ? <p dangerouslySetInnerHTML={{ __html: html }} /> : <p>{plain}</p>
}
```

The browser filters HTML with DOMPurify. For Markdown sources, `markdown: true` converts Markdown to HTML with `marked` first. It preserves list numbering, shows task states as `[x]` and `[ ]`, and shows image descriptions instead of loading images.

By default, `inline: true` keeps `a`, `b`, `br`, `code`, `em`, `i` and `strong`. The only attribute kept by default is `href` on relative, HTTP(S), `mailto:` and `tel:` links. Use `links: false` inside a control to keep the text without nesting interactive elements.

Use `applicationHtml: true` only for explicit HTML from your application, such as a view with escaped values. It keeps CSS classes on supported elements and allows inline formatting such as `span`, `mark` and `kbd`. Block content also supports images, table headers and `data-*` attributes. Never enable this option for a stored string or from a value the browser sends.

For HTML from the backend's [rich editor](custom-fields#reusing-the-rich-editor) renderer, use `sanitizeRichContent(source, { richContent: true })` to preserve supported colors, alignment, grids, table spans, images and new-tab links. This option has no effect with `inline: true` or `markdown: true`.

Pass the renderer's output, never the stored document. Only the server can authorize attachment IDs. The browser keeps relative and HTTP(S) image URLs, alternative text and a display width, and includes alternative text in `plain`.

For plugins and [custom blocks](custom-fields#registering-custom-blocks), the rich editor also supports `details`, `summary`, `aside`, `section`, `article`, `figure`, `figcaption`, `mark`, `small`, `ins`, `kbd`, `abbr`, `time`, `cite` and `q`. To keep classes and data attributes, pass `applicationHtml: true` on the server renderer's output as `TextEntry` does. Treat the values of document attributes as untrusted data, even after filtering.

Your app must authorize the content, escape interpolated data and decide which destinations to allow.

Use `content.plain` for a copy button's label and clipboard value. `sanitizeRichContent()` also returns `plain` for sources such as Markdown, joining blocks and line breaks with spaces and collapsing whitespace. Without browser DOM support, the function returns two empty strings, so you can fall back to `content.plain`.

### Hiding a component when its children are hidden

Set `hideWhenEmpty` on a renderer that only wraps its children. Filament then hides the component when every child is hidden:

```tsx
import { type ComponentRenderer, registerComponents, Schema } from '@filament-hq/ui/react'

const steps: ComponentRenderer = (_props, { schema, layout }) => (
    <Schema schema={schema} layout={layout} list="ol" className="app-steps" />
)
steps.hideWhenEmpty = true

registerComponents({ steps })
```

Returning `null` from a child renderer doesn't hide the child's grid cell. Hide a component with `hidden()` or a `hiddenWhen` expression on the backend.

### Rendering named slots

The backend adds named slots with `slot()` in Laravel PHP and Laravel Rust, or `Slot()` in Laravel Go. A renderer receives them by name, such as `afterHeader` and `footer` on a section:

```tsx
import { registerComponents } from '@filament-hq/ui/react'

registerComponents({
    card: (_props, { children, slots }) => (
        <article className="app-card">
            {slots.afterHeader}
            {children}
            {slots.footer}
        </article>
    ),
})
```

By default, a slot with nothing visible is absent from `slots`. Set `preserveEmptySlots` on a renderer to receive `null` for an empty slot and use `Object.hasOwn(slots, name)` to distinguish it from a missing slot. For example, an empty `addButton` slot suppresses a repeater's default Add button.

Fields in a slot belong to the enclosing form, so a required field in a slot you don't render can still block submission.

### Following expressions

When the backend gives a setting an expression, such as a heading that follows another field, Filament evaluates it as the user types and passes your renderer the result as an ordinary prop. Your component needs no code of its own to follow it.

### Reusing the disclosure

`Disclosure`, `DisclosureTrigger` and `DisclosurePanel` are the collapsible parts that sections use. Give the trigger an accessible name:

```tsx
import { Disclosure, DisclosurePanel, DisclosureTrigger } from '@filament-hq/ui/react'

export function DeliveryOptions() {
    return (
        <Disclosure collapsed>
            <DisclosureTrigger>Delivery options</DisclosureTrigger>
            <DisclosurePanel>
                <p>Delivery takes 3–5 working days.</p>
            </DisclosurePanel>
        </Disclosure>
    )
}
```

The panel stays mounted while collapsed, so its fields keep their values and still validate. When a field inside is invalid, the form opens the disclosure before focusing the field.

## Calling methods on the server

`useComponentMethod()` calls the component's server methods. Pass it the renderer's `key`. `call()` runs a method that only reads, with the current form values, and resolves to its result:

```tsx
import { useComponentMethod } from '@filament-hq/ui/react'

// Inside your React component:
const { call } = useComponentMethod(componentKey)

async function renderPreview(text: string, signal: AbortSignal) {
    const result = await call<{ html: string }>('render', { text }, signal)

    return result.html
}
```

Each call also sends the page's applied [filters](pages-and-schemas#filtering-a-pages-data). Abort the previous call when its input changes or the component unmounts. This example returns HTML, so sanitize it on the server before rendering it with `dangerouslySetInnerHTML`.

### Changing the form's state from a method

`write()` runs a method that changes the form's state. The template picker in [Laravel PHP](../../laravel-php/docs/03-schemas/05-custom-components.md#changing-the-forms-state-from-a-method), [Laravel Go](../../laravel-go/docs/03-schemas/05-custom-components.md#changing-the-forms-state-from-a-method) and [Laravel Rust](../../laravel-rust/docs/03-schemas/05-custom-components.md#changing-the-forms-state-from-a-method) has an `apply` method that sets `site_name` to `Acme Inc.`.

Register the renderer under `template-picker` and pass its absolute `key` to the React component:

```tsx
import { Button, registerComponents, useComponentMethod } from '@filament-hq/ui/react'

interface TemplatePickerProps {
    componentKey: string
}

export function TemplatePicker({ componentKey }: TemplatePickerProps) {
    const { write } = useComponentMethod(componentKey)

    return (
        <Button onClick={() => write('apply', {}).catch(() => {})}>
            Apply template
        </Button>
    )
}

registerComponents({
    'template-picker': (_props, { key }) => <TemplatePicker componentKey={key} />,
})
```

The method runs after the user's pending changes, then the form applies the new values and renders again. The form shows failures itself, so you only need to catch them.

Outside a form, `write()` sends empty state and doesn't update other components, so handle its errors in your component.

## Rendering conversation views

Use `registerAgentViews()` to render the views you offer in [Laravel PHP](../../laravel-php/docs/02-panels/10-agents.md#offering-views), [Laravel Rust](../../laravel-rust/docs/02-panels/10-agents.md#offering-views) or [Laravel Go](../../laravel-go/docs/02-panels/10-agents.md#offering-views). Return a [browser-built schema](02-pages-and-schemas.md#building-a-schema-in-the-browser) with built-in or custom components:

```tsx
import { registerAgentViews, registerComponents } from '@filament-hq/ui/react'

registerComponents({
    'project-summary': ({ text }: { text: string }) => <p dir="auto">{text}</p>,
})

registerAgentViews({
    projects: ({ direction }) => ({
        schema: [{
            type: 'table',
            key: 'projects',
            lazyLoaded: { target: 'component' },
            props: {
                columns: [{ name: 'name', label: 'Project', sortable: true }],
                searchable: true,
                searchPlaceholder: 'Search projects',
                records: [],
                filters: [],
                sort: 'name',
                direction: direction === 'desc' ? 'desc' : 'asc',
                page: 1,
                perPage: 5,
                paginationPageOptions: [5, 10],
                total: 0,
                hasRecordUrl: false,
            },
        }],
        bindings: { projects: { url: '/admin/_data/projects' } },
    }),
    summary: ({ text }) => ({
        schema: [{ type: 'project-summary', props: { text } }],
    }),
})
```

Publish a searchable list with a sortable `name` attribute. On a tenant panel, pass the current tenant's data source path from your server, such as `/workspace/north/_data/projects`, instead of `/admin/_data/projects`. See how to generate the path in [Laravel PHP](../../laravel-php/docs/08-resources/04-data-sources.md), [Laravel Rust](../../laravel-rust/docs/08-resources/04-data-sources.md) or [Laravel Go](../../laravel-go/docs/08-resources/04-data-sources.md).

Use `bindings` for live reads. Filament checks the saved view before each read. Authorize every request at the data source.

In a custom component, use the [bound method](02-pages-and-schemas.md#building-a-schema-in-the-browser) `call('readData', …)`. Calling `readData()` directly skips the conversation check.

Treat inputs as untrusted data. Choose the component, attributes and data source in your application. Never run code, render HTML or fetch a URL supplied by the model.

Omit `bindings` for an assistant result. Filament displays it separately because it can't refresh from the records. Keep renderers read-only: reopening a conversation can mount them again.

## Replacing the assistant

Register `agent` to replace the topbar assistant. You may wrap the built-in `Agent` to add help text or supply your own interface:

```tsx
import { Agent, type AgentProps, registerComponents } from '@filament-hq/ui/react'

registerComponents({
    agent: (props: AgentProps) => (
        <aside aria-label="Project help">
            <Agent {...props} />
        </aside>
    ),
}, 'admin')
```

In a custom interface, read `AgentWorkspaceContext` from `@filament-hq/ui/react` with `useContext()`. `selected` holds the conversation ID chosen in the collaboration center. Call `open(undefined)` to close it.

Use `useComponentMethod('filament:agent')` in the topbar. Pass the current `scope` from `AgentProps` with every request:

- `call<AgentConversationList>('list', { scope, page }, signal)` returns up to 25 conversations and `hasMore`. Pages start at `1`. Each item includes `id`, `title`, `preview`, `shared` and `updatedAt`. A delegated task also includes `taskStatus`.
- `call<AgentConversation>('open', { scope, id }, signal)` checks access and returns the conversation without prompting the agent. Reopen it before displaying messages or applying a suggestion.
- `call('view', { scope, id, message, view }, signal)` must return `{ available: true }` before each live read. Pass the zero-based positions in `messages` and `views`. Hide the view if the check fails or the entry is `null`. An entry with `result: true` is a saved analysis, not a live view.
- `write('send', { scope, source: source.key, question })` starts a private conversation. To continue, include its `id` and `revision`. Use the returned `result` as the next `AgentConversation`. Never resend automatically after an error.

`source` is optional. Without it, users can still open history and continue an accessible conversation by omitting `source`, but can't start one or add context from the current page.

For a new private conversation, preselect available `source.choices` whose keys appear in `source.defaults`. Show these items before sending and let users remove them. When resuming, use the conversation's `attached` items instead.

Send only the user's selected keys in `choices`, with current-page draft values in `draft` keyed by choice key. Keep values out of `question`. The agent can request them with `readContext`. Show each answer's `coverage`, excluding tools with `ran: false`.

Only offer tools and tables from the original page. A tool with `changes: true` saves records as soon as the agent calls it, so tell users before they select it. For a selected table on that page, pass `tables[choice.key]` from `workspace.tables.get(choice.component)?.read()` when available. This includes applied filters and sorting, never rows or pending edits.

Before reading or changing a draft, match the attachment's `key` or suggestion's `choice` to a current `source.choices` entry. The same form and field names may refer to a different record.

Identify `editable` fields in the access picker. Only a fresh private `send` result may include `edits`, a list of choice keys for the last answer's draft suggestions. Apply each edit once, only on the original page, to a selected editable field whose form session and original value still match. Otherwise, show the suggestion for review.

Show the change with **Undo**. Restore the original value only in the same unsaved form while the field still holds the agent's value. Never submit the form or replay edits from history.

To start a shared conversation, send `audience: source.audience.key` with a new question and no choices or private history. Never send choices on subsequent shared turns.

Treat conversations with `readOnly` or a `revision` of `0` as read-only. Apply a suggestion only if the reopened conversation's `revision` matches the one reviewed and its `origin` matches the current `source.key`. If the page value changed, ask the user to review and confirm again.

### Delegating tasks

When `source.tasks` is present, offer **Delegate task** separately from chat. Start a private task with `write('delegate', { scope, source: source.key, question, choices, actions })` and use the response's `result` as the next `AgentConversation`.

Send up to 50 distinct `page`, `record`, `selection` and `tool` keys selected from `source.choices`. Exclude `askUser` and `requestAction`, draft values and table state. Let the user select up to 50 distinct actions from `source.tasks.actions`.

For shared tasks, show `source.tasks.audience.names` before the user types. Send `audience: source.tasks.audience.key` with empty `choices` and `actions`. Everyone listed can see the whole request, questions, replies and results, not just the assistant's answers.

When `AgentConversation.task` is present, display its `request`, `requester`, `status`, `questions` and `result` instead of chat messages. Show the other participants from `audience`. Refresh with `open`, never by repeating a write.

For each write, pass `scope` from `AgentProps` and `id` and `revision` from the current conversation. Use the response's `result` as the next `AgentConversation`:

- While `waiting`, send `answer` with the user's `answer` only when `task.canAnswer` is true, even if `readOnly` is true. The requester can use `assign` with an `assignee` key from `task.assignees`.
- While `confirming`, show the requester `task.confirmation.action`, `target` and `input` before offering `confirm` or `decline`. Display each field's JSON text verbatim to preserve large numbers. Don't send the inputs back.
- While awaiting `review`, the requester can use `resume` to check the decision. This doesn't approve the action.
- The requester can use `cancel` to request a stop. Show `cancelling` as pending until the server reports `stopped` or another final status.

Show `task.operations` separately. An `accepted` action can continue after the task stops. An `unknown` or `unavailable` outcome isn't evidence that the action failed.

## Shipping components in a package

A Filament package, such as a Composer package, Rust crate or Go module with a custom field, ships its React components in a `ui` directory beside its code. The directory is an npm package with:

- A `name`, under which the Vite plugin copies it into `node_modules`.
- The `files` it ships.
- A `./components` export of a module that exports a `components` map by `type`.
- The `peerDependencies` its components import, each as an exact version or a caret range. `@filament-hq/ui` needs no entry.

```json
{
    "name": "@acme/filament-rating",
    "type": "module",
    "files": ["components.tsx", "rating.css", "rating.tsx"],
    "exports": {
        "./components": "./components.tsx",
        "./rating.css": "./rating.css"
    },
    "peerDependencies": {
        "react": "^19.0.0"
    }
}
```

```tsx
import { rating } from './rating'

export const components = { rating }
```

Apps list the package in the Vite plugin's [`packages` option](overview#copying-filament-packages). `createPageResolver()` registers its components before the app's, so an app may still replace one by registering the same `type`.

Export the package's CSS too, and tell apps to import it in their [theme](themes#styling-custom-components), such as `@import '@acme/filament-rating/rating.css';`.
