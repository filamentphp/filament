---
title: Pages and schemas
---

## Introduction

Filament for Laravel PHP, Laravel Rust and Laravel Go send the same Inertia props to the same React components. You may import the props' TypeScript types from `@filament-hq/ui/react` when you build your own components.

## Rendering panel pages

An ordinary panel page renders the Inertia page `filament/Page`. It receives two props:

- `panel`: the panel's `id`, `path`, `brandName` and `navigation`, a list of groups. Each group has an optional `label` and its `items`, each `{ label, url, icon?, active }`.
- `page`: the page's `title`, `heading`, optional `subheading`, `schema`, optional `schemaLayout`, and the `methodsUrl` its components [call methods](custom-components#calling-methods-on-the-server) through.

### Rendering simple pages

When `page.simple` is `true`, `filament/Page` renders the schema without the topbar or page header. Forms and actions still use `page.methodsUrl`.

The `center` component centers its child schema in the available space and accepts an optional `maxWidth` from the `Width` scale. Use `simple-header` to place a heading inside the schema.

### Rendering authentication pages

The Inertia page `filament/Auth` receives `panel` with empty navigation and `authPage` of type `AuthPage`. It renders `title`, `schema` and optional `schemaLayout`. A `simple-header` displays its `heading`, optional `logo` text and a child schema for the subheading. A `checkbox` binds a boolean value using `CheckboxFieldProps`.

On these pages, [`useField()`](custom-fields#binding-a-field-to-its-state) keeps changes local. Live updates and component methods aren't available.

The page's form sends named controls in an Inertia POST to `submitUrl`. When replacing a field, give its input the field's full `name`, including any dots in the state path.

An enabled named checkbox sends `true` or `false`, even when unchecked. Filament clears password fields bound to `useField()` when submission starts.

The server validates the form before running its submission handler. The `resetPassword` screen includes `token` in the submission, and `status` displays a message from the server.

When the panel provides `panel.logoutUrl`, the sign-out button submits a POST to that URL.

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

Each panel page loads its panel's [theme](themes) instead of your app's CSS. A visit between your app's pages and a panel's, or between two panels, loads the new page in full.

An Inertia visit with `preserveState: true` keeps a mounted form's draft while `page.methodsUrl` stays the same. Changing the URL, including its query string, resets the page's schema and drafts.

## Rendering schemas

A page's `schema` is a list of component nodes. Each node has:

- `type`, such as `section`, `text-input` or a [custom component](custom-components)'s type.
- `props`, the component's settings. `SchemaComponentProps` maps each built-in `type` to its props type, such as `SectionProps` or `SelectFieldProps`.
- `key`, when the component has one.
- `schema`, when the component has children.
- `expressions`, when some props [follow other fields](custom-components#following-expressions).

Filament renders each node with the component [registered](custom-components#rendering-a-component) for its `type`.

A node hidden on the server keeps its place with `hidden: true`, empty `props` and no children. A node with `hiddenWhen` receives its props and children even while the expression hides it, so never use `hiddenWhen` to withhold private data.

### Laying out a schema

Outside a Filament page, use `<Schema>` for display only. Forms, uploads and actions that call server methods need the page's method URL. Pass the layout with the nodes:

```tsx
import { Schema, type Page } from '@filament-hq/ui/react'

export function Content({ page }: { page: Page }) {
    return <Schema schema={page.schema} layout={page.schemaLayout} />
}
```

`SchemaLayout` has `columns`, `gap` and `alignment`. `columns` is a `Responsive` map of column counts, such as `{ default: 1, md: 2 }`. `gap` is `compact` when the backend calls `dense()` (`dense(true)` in Laravel Rust, `Dense(true)` in Laravel Go), and `none` when it calls `gap(false)` (`Gap(false)` in Laravel Go). Omit it for normal spacing.

`alignment` positions components in a row using `start`, `center`, `end` or `between`. To center a child schema on both axes, use the `center` component.

Each child node may set `columnSpan`, such as `{ default: 'full', xl: 2 }`. `Responsive` maps take the breakpoints `default`, `sm` (40rem), `md` (48rem), `lg` (64rem), `xl` (80rem) and `2xl` (96rem). Each value applies until the next breakpoint you set.

### Addressing components and field values

The backend works out two names for each component, so the frontend never builds either:

- A node's `key` addresses the component, such as `settings.billing.city`. Pass it to [`useComponentMethod()`](custom-components#calling-methods-on-the-server), [`useSurface()`](actions-and-modals#opening-a-modal-from-a-custom-component) and [`useUpload()`](uploads#uploading-from-your-own-control).
- A field's `name` prop is its state path in the form, such as `address.city`. [`useField()`](custom-fields#binding-a-field-to-its-state) reads and writes the value there.
