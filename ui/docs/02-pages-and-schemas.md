---
title: Pages and schemas
---

## Introduction

Filament for Laravel PHP, Filament for Laravel Rust and Filament for Laravel Go share the same React components and Inertia props. You can import the props' TypeScript types from `@filament-hq/ui/react` when building custom integrations.

## Rendering panel pages

Every panel page renders the Inertia page `filament/Page`, which [`createPageResolver()`](#resolving-filaments-pages) resolves. It receives two props:

- `panel` is the panel the page belongs to: its `id`, `path`, `brandName`, and its `navigation`, a list of `{ label, url, active }`.
- `page` is the page itself: its `title`, its `schema`, and the `methodsUrl` its components call [methods](custom-components#calling-methods-on-the-server) through.

The page and visible components may also send `schemaLayout` to [arrange their immediate children](#laying-out-a-schema).

Always use the server-advertised `page.methodsUrl`, which targets the page's POST route and preserves its query context. The same path's GET route renders the page. Do not substitute `window.location` or append `/methods`. Send form values and method arguments only in the JSON body, with `Accept: application/json` and the CSRF token, as the shared method client does. Do not send `X-Inertia`: method calls return JSON rather than an Inertia page, and a JSON method request carrying that header fails with `400`.

For a component inside a form, send the form's absolute key as `form` alongside the absolute `component` key. For example, `files.archive.photo` could mean a field keyed `archive.photo` in `files` or a field keyed `photo` in `files.archive`. The server looks up the component only in the specified form. The shared method and [upload](uploads) clients include the owning key automatically.

### Resolving Filament's pages

`createPageResolver()` creates the `resolve` option of `createInertiaApp()`. It resolves Filament's pages itself, and your app's through the function you pass:

```tsx
import { createPageResolver } from '@filament-hq/ui/pages'
import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react'

const pages = import.meta.glob<{ default: ResolvedComponent }>(
    './pages/**/*.tsx',
)

void createInertiaApp({
    resolve: createPageResolver(
        async (name) => (await pages[`./pages/${name}.tsx`]()).default,
    ),
})
```

Each panel page loads its panel's theme instead of your app's CSS, so a visit that crosses between your app's pages and a panel's, or between two panels, loads the new page in full.

## Rendering schemas

A page's `schema` is a tree of component nodes. Each node contains:

- `type`, such as `section`, `form`, `text-input` or a [custom component](custom-components)'s type.
- `props`, the component's settings.
- `key`, when the component has one, which addresses its server methods and partial renders.
- `schema`, when the component has children.

Filament renders each node using its [registered component](custom-components#rendering-a-component).

`SchemaComponentProps` maps each built-in `type` to its props, such as `SectionProps`, `TextInputFieldProps` and `SelectFieldProps`. A node's optional `expressions` map updates individual props as form values change.

Both kinds of hidden node keep their place in the schema. With `hidden: true`, the server sends empty `props` and no children. With `hiddenWhen`, the browser receives the props and children even when the expression hides them. Never use `hiddenWhen` to withhold private data.

### Laying out a schema

Pass the layout with the nodes when you render a schema directly:

```tsx
import { Schema, type Page } from '@filament-hq/ui/react'

export function Content({ page }: { page: Page }) {
    return <Schema schema={page.schema} layout={page.schemaLayout} />
}
```

`SchemaLayout` accepts `columns` and `gap`. For example, `{ columns: { md: 2 }, gap: 'compact' }` stacks children below 48rem and places two in each row from 48rem. Omit `gap` for the theme's normal schema spacing, use `compact` to halve it or `none` to remove it.

Each child can set `columnSpan` alongside `props`. For example, `{ default: 'full', xl: 2 }` uses the whole row below 80rem and two columns from 80rem. A span never exceeds the current grid width. Hidden children leave no empty cells. Put components in reading and keyboard order: Filament places them in that order, even when the next component needs a new row.

Both settings use a `Responsive` map. Counts and numeric spans are positive integers. Start with one at `default`, then override at `sm` (40rem), `md` (48rem), `lg` (64rem), `xl` (80rem) or `2xl` (96rem). Each value applies until the next breakpoint you specify.

Nested schemas, including section slots and the fields inside each repeater item, have independent grids. A replacement node without `schemaLayout` resets its child grid to one column and normal spacing. The form's own layout stays fixed when updates and submissions replace its children. Form actions stay outside the grid.

### Presenting sections

`SectionProps` accepts `heading` and nullable `description`, plus optional `headingLevel` (`h1` through `h6`, default `h2`) and `aside` (default `false`). Custom renderers receive the resolved values of any expressions, as built-in components do.

The heading level changes semantics, not typography. Choose it for the surrounding document hierarchy; nesting does not infer it. Unsupported browser heading levels fall back to `h2` rather than selecting arbitrary HTML elements.

An empty or whitespace heading renders no heading element. A visible heading labels its section, and a visible description describes it. Sections also accept `header` and `footer` content through [named slots](custom-components#rendering-named-slots). The header disappears only when its heading, description and custom content are all empty, unless the section is collapsible and needs a disclosure button.

With `aside`, the header appears beside the content when the section itself is at least 64rem wide, and above it otherwise. The header always precedes the content in reading order. Changing this presentation preserves field state and does not change child columns.

#### Collapsing sections

`SectionProps` also accepts `collapsible` and `collapsed` (both default `false`) and nullable `collapsePersistenceKey` (default `null`). These settings use the same callback and expression path as other props. `collapsible` enables the disclosure button independently of `collapsed`. Without it, the content stays visible. `collapsed` supplies the initial state until the user chooses a state or a stored preference exists; later initial-state expressions do not override that choice. Disabling collapsibility reveals the content without discarding the choice.

Set a nonempty `collapsePersistenceKey` and give the component a stable schema key to opt into `localStorage` persistence. Panel pages scope that identity by panel ID, page pathname and absolute component key. Query parameters and headings are not part of the identity. Preferences are browser-local, are not account preferences, and are best effort when storage is blocked or full. Use a different persistence key when query-selected contexts need separate preferences. Do not put secrets in these keys.

Inside a repeater, the absolute component key includes the item key. If item keys come from list positions, a different record may inherit the preference after you reorder and reload the list. Only persist a per-record preference when the item key stays with the record. Sections in disabled repeaters stay open so users can read their values.

The header, including header-slot controls, stays visible. The body and footer stay mounted while collapsed, retaining local field state and participating in validation and submission. Collapse does not authorize access, omit data or lazy-load content. Validation reveals enclosing disclosures before focusing an invalid field, without overwriting the stored preference.

### Reusing disclosure behavior

Custom renderers can use the same exported `Disclosure`, `DisclosureTrigger` and `DisclosurePanel` as sections. The primitive defaults to collapsible; pass `collapsible={false}` to keep its panel open. The trigger provides keyboard interaction, `aria-expanded` and `aria-controls`; give it an accessible name. The panel always stays mounted when closed. A bubbling `filament:reveal` event from a descendant opens every enclosing disclosure, which lets custom invalid controls use the form's reveal path. Invalid custom controls must expose `aria-invalid="true"` on their focusable element.

Panel pages provide `DisclosureScope` automatically. For app pages that render a schema or disclosure directly, supply a scope and the renderer's absolute component key to enable persistence:

```tsx
import { Disclosure, DisclosurePanel, DisclosureScope, DisclosureTrigger } from '@filament-hq/ui/react'

<DisclosureScope panelId="admin" pageUrl="/admin/settings">
    <Disclosure componentKey="settings.delivery" collapsed collapsePersistenceKey="delivery-options">
        <DisclosureTrigger>Delivery options</DisclosureTrigger>
        <DisclosurePanel>
            <input aria-label="Delivery note" />
        </DisclosurePanel>
    </Disclosure>
</DisclosureScope>
```

Without a scope, component key or nonempty persistence key, disclosure still works in memory and does not read or write storage. These primitives provide presentation only; keep your component in the normal schema, validation and submission lifecycle.

### Addressing components and field values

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
| `color` | Semantic, Tailwind or custom color name (`string`) | `gray` |
| `size` | `xs \| sm \| md \| lg \| xl \| null` | `null` |
| `weight` | `normal \| medium \| semibold \| bold \| null` | `null` |
| `badge` | `boolean` | `false` |

A `null` size or weight uses the defaults: body size and normal weight for ordinary text, caption size and medium weight for badges. Explicit sizes and weights apply to both. Gray uses neutral theme colors; other semantic colors use the corresponding theme palette. Tailwind and custom names use the [shared color rules](06-colors.md#selecting-derived-roles-and-preserving-authored-roles) without changing typography.

Like other component props, each setting may have an entry in the node's `expressions`; the generic schema renderer applies these as form values change. Custom components can use the exported `Color`, `TextSize`, and `TextWeight` types and the same expression mechanism.

Text and badges render escaped text, not HTML. Badges are noninteractive and do not announce updates as live regions. Give a status meaningful text rather than relying on color alone, and preserve contrast when overriding theme palettes.

## Rendering unordered lists

An `unordered-list` node uses its `schema` for items. `UnorderedListProps` contains `size` (`TextSize | null`), which sets the bullet size independently of the content. `null` uses the theme's body size.

When rendering the list yourself, pass `<UnorderedList schema={nodes} layout={layout} size={size} />`. The list renders a `<ul>` with one `<li>` per visible body component, using the same [layout](#laying-out-a-schema), registered renderers, expressions and keys as `Schema`. Give items stable keys so they keep their identity when reordered.

The built-in list doesn't display [named slots](custom-components#rendering-named-slots). The form can still validate and submit fields in those slots, so an empty required field can block submission. Put fields in the list body unless you register a renderer that displays the slot.

Filament omits the list if its schema is empty or you hide every item. To hide a custom item, use `hidden` or `hiddenWhen` on its schema node. If your renderer returns `<MyComponent />`, the `<li>` remains even when `MyComponent` returns `null`.

Use `text` for escaped strings. Only send data the user may see, and give custom content meaningful text and accessible names for any controls.
