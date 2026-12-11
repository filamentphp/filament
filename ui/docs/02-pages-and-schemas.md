---
title: Pages and schemas
---

## Introduction

Filament for Laravel PHP, Filament for Laravel Rust and Filament for Laravel Go send the same Inertia props to the same React components. `core/contract.ts` types them, and is the source of truth: when a backend changes what it sends, the contract changes with it.

## Rendering panel pages

Every panel page renders the Inertia page `filament/Page`, which [`createPageResolver()`](#resolving-filaments-pages) resolves. It receives two props:

- `panel` is the panel the page belongs to: its `id`, `path`, `brandName`, and its `navigation`, a list of `{ label, url, active }`.
- `page` is the page itself: its `title`, its `schema`, and the `methodsUrl` its components call [methods](custom-components#calling-methods-on-the-server) through.

The page and visible component nodes may also send `schemaColumns`, a positive integer configuring their immediate child grid. Omitted means one column. The configured count applies from 64rem; smaller viewports use one column. Nested schemas default independently. A repeater's template columns appear on its generated `repeater-item` nodes, so they arrange fields within each item rather than the item list.

Pages may also send `page.colors`, the [custom color registrations](06-colors.md) supplied to their schemas by Laravel Rust, Laravel Go or Laravel PHP.

Always use the server-advertised `page.methodsUrl`, which targets the page's POST route and preserves its query context. The same path's GET route renders the page. Do not substitute `window.location` or append `/methods`. Send form values and method arguments only in the JSON body, with `Accept: application/json` and the CSRF token, as the shared method client does. Do not send `X-Inertia`: method calls return JSON rather than an Inertia page, and a JSON method request carrying that header fails with `400`.

### Resolving Filament's pages

`createPageResolver()` creates the `resolve` option of `createInertiaApp()`. It resolves Filament's pages itself, and your app's through the function you pass:

```tsx
import { createPageResolver } from '@filament-hq/ui/pages'
import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react'

const pages = import.meta.glob<{ default: ResolvedComponent }>('./pages/**/*.tsx')

void createInertiaApp({
    resolve: createPageResolver(async (name) => (await pages[`./pages/${name}.tsx`]()).default),
})
```

Each panel page loads its panel's theme instead of your app's CSS, so a visit that crosses between your app's pages and a panel's, or between two panels, loads the new page in full.

## Rendering schemas

A page's `schema` is a tree of nodes. Each node has a `type`, which selects the React component that renders it, such as `section`, `form`, `text-input` or a [custom component](custom-components)'s own. It also has the props of that component, the component's absolute `key` when it has one, and the nodes of the components inside it. The schema renders each node with the component registered for its `type`, as [rendering a component](custom-components#rendering-a-component) explains.

`SchemaComponentProps` maps each built-in `type` to its props, such as `SectionProps`, `TextInputFieldProps` and `SelectFieldProps`. A hidden component renders nothing, but keeps its place, so it shows there again.

When rendering a schema directly, pass its count as `<Schema schema={nodes} columns={columns} />`. A replacement node without `schemaColumns` resets its child layout to one column. Form root columns remain fixed while full updates, partial updates and successful submissions replace its child nodes; those responses do not create a new form or layout boundary.

### Presenting sections

`SectionProps` accepts `heading` and nullable `description`, plus optional `headingLevel` (`h1` through `h6`, default `h2`) and `aside` (default `false`). Backends omit fixed default presentation props. Both settings use the normal schema expressions path; custom renderers receive the same resolved props as built-ins.

The heading level changes semantics, not typography. Choose it for the surrounding document hierarchy; nesting does not infer it. Unsupported browser heading levels fall back to `h2` rather than selecting arbitrary HTML elements.

An empty or whitespace heading renders no heading element. The header disappears when both heading and description are blank; the card and child schema remain. A visible heading labels its section, and a visible description describes it, using unique renderer-owned IDs.

With `aside`, header content appears before the content card in DOM order. A container query places it beside the card when the section's available width is at least `64rem` (1024px at the default root font size), and above it below that width. A narrow section stays stacked even in a wide viewport. Without header content, it remains a headerless card. Presentation changes retain the same child components and field state. Child column layout is independent of aside presentation.

### Keys and state paths

Two names locate a component, and the backend works out both, so the frontend never builds either:

- A node's `key` addresses the component: the browser uses it to call the component's methods and to render the component again on its own. It's the keys of the component's keyed ancestors and its own, joined with `.`, such as `settings.billing.city`.
- A field's `name` prop is its state path: where its value lives in its form's state, such as `address.city`. Fields read and write their values by it.

## Receiving field props

Every field's props extend `FieldProps`:

| Prop | Type | Description |
| --- | --- | --- |
| `name` | `string` | The field's state path. |
| `label` | `string` | The label shown above the field. |
| `helperText` | `string \| null` | The text shown under the field. |
| `required` | `boolean` | Whether the field requires a value. |
| `disabled` | `boolean` | Whether the user can't change the value. |
| `live` | `{ onBlur, debounce } \| null` | How a live field sends its changes at once, or `null` for a field that isn't live. `debounce` is in milliseconds. |

A field's value is a `FormValue`: any JSON value, such as text, a select's chosen values, a repeater's item keys or a custom field's number.

## Receiving text props

A `text` node's `TextProps` contains these required props:

| Prop | Type | Default |
| --- | --- | --- |
| `content` | `string`, rendered as escaped text | The builder's content |
| `color` | Built-in semantic or registered name (`string`) | `gray` |
| `size` | `xs \| sm \| md \| lg \| xl \| null` | `null` |
| `weight` | `normal \| medium \| semibold \| bold \| null` | `null` |
| `badge` | `boolean` | `false` |

All three backends send every prop. A `null` size or weight uses the shared typography defaults: body size and normal weight for ordinary text, caption size and medium weight for badges. Explicit sizes and weights apply in either presentation. Unregistered semantic colors keep the component's existing styling: gray uses the ordinary text color or shared neutral badge colors; primary, success, info, warning and danger use the corresponding theme palettes and tinted badge backgrounds. Registered names use the [shared measured rendering rules](06-colors.md#selecting-derived-roles-and-preserving-authored-roles) instead, without changing typography.

Like other component props, each setting may have an entry in the node's `expressions`; the generic schema renderer applies these as form values change. Custom components can use the exported `Color`, `TextSize`, and `TextWeight` types and the same expression mechanism.

A badge is a plain span inside the text's paragraph, without interactive roles, a tab stop or live-region semantics. It does not accept HTML content. Color alone does not convey a status accessibly: provide meaningful content, and preserve contrast when overriding theme palettes.
