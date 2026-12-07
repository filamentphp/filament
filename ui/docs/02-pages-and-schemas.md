---
title: Pages and schemas
---

## Introduction

Filament for Rust and Filament for Go send the same Inertia props to the same React components. `core/contract.ts` types them, and is the source of truth: when a backend changes what it sends, the contract changes with it.

## Rendering panel pages

Every panel page renders the Inertia page `filament/Page`, which [`createPageResolver()`](#resolving-filaments-pages) resolves. It receives two props:

- `panel` is the panel the page belongs to: its `id`, `path`, `brandName`, and its `navigation`, a list of `{ label, url, active }`.
- `page` is the page itself: its `title`, its `schema`, and the `methodsUrl` its components call [methods](custom-components#calling-methods-on-the-server) through.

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

A page's `schema` is a tree of nodes. Each node has:

- `type`, which selects the React component that renders it, such as `section`, `form`, `text-input` or a [custom component](custom-components)'s own.
- `key`, the component's absolute key, when it has one.
- `hidden`, when the component is hidden. It then renders nothing, and its `props` are empty, but it keeps its place so it shows there again.
- `props`, the props of its React component.
- `schema`, the nodes of the components inside it.

`SchemaComponentProps` maps each built-in `type` to its props, such as `SectionProps`, `TextInputFieldProps` and `SelectFieldProps`. A hidden node is a `HiddenSchemaComponent`, with `hidden: true`, empty `props` and no `schema`, so code that walks a schema checks `hidden` before reading a node's `schema`.

### Keys and state paths

Two names locate a component, and the backend works out both, so the frontend never builds either:

- A node's `key` addresses the component: the browser uses it to call the component's methods and to match the `nodes` of a partial render. It's the keys of the component's keyed ancestors and its own, joined with `.`, such as `settings.billing.city`.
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
| `runsHooks` | `boolean` | Whether the field, or a component around it, has a hook that runs on the server after the user changes it. |
| `live` | `{ onBlur, debounce } \| null` | How a live field sends its changes at once, or `null` for a field that isn't live. `debounce` is in milliseconds. |

A field's value is a `FormValue`: any JSON value, such as text, a select's chosen values, a repeater's item keys or a custom field's number.

## Handling method responses

A method call responds with a `MethodResponse`. A component's own methods return only their `result`. A form's `afterStateUpdated` and `submit`, and writing methods such as a repeater's `add`, may also return:

- `state`, the values the hooks changed, by state path.
- `schema`, the form's components rendered again, or `nodes`, only some of them, by absolute key.
- `errors`, validation messages by state path, from a `submit` that failed validation.
- `submitted`, the form's values and components as they load again, from a `submit` that succeeded.
