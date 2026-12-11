---
title: Custom components
---

## Introduction

A custom component's backend half sends a node with its own `type` and props, as the [Laravel PHP](../../laravel-php/docs/03-schemas/01-overview.md#building-custom-components), [Laravel Rust](../../laravel-rust/docs/03-schemas/04-custom-components.md) and [Laravel Go](../../laravel-go/docs/03-schemas/04-custom-components.md) documentation explains. Its frontend half is a React component, registered under the same `type`. Pass your components to `createPageResolver()` with its `components` option:

```tsx
import { createPageResolver } from '@filament-hq/ui/pages'
import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react'

import { Badge, type BadgeProps } from './filament/badge'

const pages = import.meta.glob<{ default: ResolvedComponent }>('./pages/**/*.tsx')

void createInertiaApp({
    resolve: createPageResolver(async (name) => (await pages[`./pages/${name}.tsx`]()).default, {
        components: { badge: (props: BadgeProps) => <Badge {...props} /> },
    }),
})
```

Filament's own components register through the same registry. Registering a built-in `type`, such as `text-input`, replaces Filament's component with yours.

An app page that renders a `Schema` itself, outside a panel, registers its components with `registerComponents()` before it renders.

Keep each component's React component in its own file, such as `resources/js/filament/badge.tsx`, and its CSS in the panel's [theme](themes).

## Rendering a component

Each registered function renders one node. It receives six arguments:

1. The node's `props`.
2. Its child components, already rendered, as `children`.
3. The child nodes themselves, as `schema`.
4. The node's absolute `key`, or `''` when it has none.
5. The immediate child schema's `columns`, normalized to one when omitted.
6. Its named `slots`, a record of already-rendered content, separate from the body.

Rendered `children` already include their layout. If you render the raw child nodes yourself, pass both values to `<Schema schema={schema} columns={columns} />`. This is how forms retain their own layout while rendering children inside the form's state provider.

```tsx
import type { ReactNode } from 'react'

export function Card({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="app-card">
            <h3>{title}</h3>
            {children}
        </div>
    )
}

// In `createPageResolver()`'s `components` option:
// card: (props: { title: string }, children) => <Card {...props}>{children}</Card>
```

### Rendering named slots

Backend layout components configure named child schemas with `slot()` / `Slot()`. Sections use this same path for `header` and `footer`. A slot travels as a `type: 'slot'` node in its owner's `schema`, with `props.slot`, its absolute key, and its own `schema` and optional `schemaColumns`. Normal recursive state collection and partial replacement apply to it and its children.

The registry separates these nodes from body `children` and raw body `schema`, then passes rendered content in the sixth argument. Empty or hidden content is absent. Render only positions your component supports:

```tsx
// In `createPageResolver()`'s `components` option:
// card: (props, children, _schema, _key, _columns, slots) => (
//     <article className="app-card">
//         {slots.header}
//         {children}
//         {slots.footer}
//     </article>
// )
```

Slot children use the normal component registry, expressions and form context. A slot name adds a level to both component keys and field state paths; it does not create a new form. Keep form state, validation and persistence on the enclosing form. Do not put interactive schema content inside a heading or a paragraph.

### Following expressions

A setting that the backend gives an expression, such as a heading that follows another field, changes as the user types without a request. The schema works out the expression from the form's values and passes your component the result as an ordinary prop. It also hides a component when its `hiddenWhen` expression evaluates to `true`. Your component only reads its props, so it follows expressions without code of its own. A prop that an expression can turn empty, such as a placeholder, should treat an empty value as absent.

## Calling methods on the server

A component calls its methods with `useComponentMethod()`, passing its absolute key. It returns two functions. `call()` runs a method that only reads: it posts the method's name and arguments, with the values of the form around the component, and resolves to the method's result:

```tsx
import { useComponentMethod } from '@filament-hq/ui/react'
import { useEffect, useState } from 'react'

export function MarkdownPreview({ componentKey, text }: { componentKey: string; text: string }) {
    const { call } = useComponentMethod(componentKey)
    const [html, setHtml] = useState('')

    useEffect(() => {
        const controller = new AbortController()

        call<{ html: string }>('render', { text }, controller.signal)
            .then((result) => setHtml(result.html))
            .catch(() => {})

        return () => controller.abort()
    }, [text])

    return <div dangerouslySetInnerHTML={{ __html: html }} />
}

// markdown-preview: (props: { text: string }, _children, _schema, key) => (
//     <MarkdownPreview componentKey={key} {...props} />
// )
```

The method's result here is HTML, so it must be sanitized on the server before React renders it.

These methods only read: they run alongside the form's other requests, and the user's pending changes stay pending.

### Changing the form's state from a method

`write()` runs a writing method, such as a template picker's `apply`. It runs in turn with the form's other requests, after the user's pending changes, and the form applies the values it changed and renders again. It resolves to the method's response, and the form shows a failure itself, so you only need to catch it:

```tsx
import { useComponentMethod } from '@filament-hq/ui/react'

export function TemplatePicker({ componentKey }: { componentKey: string }) {
    const { write } = useComponentMethod(componentKey)

    return (
        <button type="button" className="fi-btn" onClick={() => write('apply', {}).catch(() => {})}>
            Apply template
        </button>
    )
}
```

A writing method needs a form around the component. Outside one, `write()` rejects.

## Writing a custom field

A custom field binds to its form with `useField()`, exactly as Filament's own fields do. Its props extend `FieldProps`, which every field sends, with the props its backend half adds:

```tsx
import { type FieldProps, useField } from '@filament-hq/ui/react'

export interface RatingFieldProps extends FieldProps {
    stars: number
}

export function RatingField({ name, label, helperText, required, disabled, live, stars }: RatingFieldProps) {
    const field = useField({ name, live })
    const chosen = typeof field.value === 'number' ? field.value : 0
    // Each radio carries the description, since a fieldset can't take focus.
    const describedBy = [helperText && field.descriptionId, field.error && field.errorId].filter(Boolean).join(' ')

    return (
        <fieldset disabled={disabled} onBlur={field.blurred}>
            <legend className="fi-fo-field-label" data-required={required ? '' : undefined}>
                {label}
            </legend>
            {Array.from({ length: stars }, (_, index) => index + 1).map((star) => (
                <label key={star}>
                    <input
                        type="radio"
                        name={name}
                        checked={star === chosen}
                        onChange={() => field.commit(star)}
                        aria-label={`${star} of ${stars} stars`}
                        aria-invalid={field.error ? true : undefined}
                        aria-describedby={describedBy || undefined}
                    />
                    ★
                </label>
            ))}
            {helperText && (
                <p id={field.descriptionId} className="fi-fo-field-wrp-helper-text">
                    {helperText}
                </p>
            )}
            {field.error && (
                <p id={field.errorId} className="fi-fo-field-wrp-error-message">
                    {field.error}
                </p>
            )}
        </fieldset>
    )
}
```

`useField()` returns:

- `id`, `descriptionId` and `errorId`, unique IDs for the field's control, its helper text and its error. Put `aria-invalid` and `aria-describedby` on the focusable control, so screen readers announce the error, and the form can move focus to the first invalid field after a failed submit. To support the field's `autofocus` prop, pass it to `useField()` and put `id` on the control that should take focus. That element then takes focus when the field first renders, unless something else already has it.
- `value`, the field's value at its state path, or `null`. Values travel as JSON, which the browser reads as JavaScript numbers, so the backend must send an integer larger than 2^53, such as a large ID, as a string.
- `error`, its validation message, if any.
- `setValue()`, to call as the user types. A [live](forms#when-changes-are-sent) field sends it once the user stops typing.
- `commit()`, to call when the user chooses a value. A live field sends it at once, or after `live.debounce` when it's set, even when it's live on blur.
- `blurred()`, to call when the user leaves the field, for fields that are live on blur.

Reuse Filament's `fi-` classes, such as `fi-fo-field-label` and `fi-fo-field-wrp-error-message`, so your field looks like Filament's own.

With `data-required`, `fi-fo-field-label` marks the field as required. Screen readers skip the mark on a `<label>`, since the control announces it, and read it out on a `<legend>`, since a group has no required state of its own.

### Converting values when props change

If a field's dynamic props change the type of value it holds, attach a pure `convertValue(previousProps, nextProps, value)` function to its registered renderer. Return the existing value when no conversion is needed. Filament's text input uses this to switch between text and numbers.

The form calls the function synchronously when local values or a server response change a surviving field's effective props. It converts values before queued requests read them, records the converted fields as changed, and does not schedule a request. The function must not call `setValue()`, send requests or perform other side effects. It may run more than once as expressions settle. Cyclic or excessively interdependent conversions throw a configuration error and leave the previous state in place. The safety limit is 100 passes, or the combined count of convertible fields in the previous and next schemas plus one, whichever is larger.

If a server response cannot be applied, the form shows a reload message and blocks further writes. The server has already processed that request, so retrying against the old displayed schema would be unsafe.

Only fields with the same component type, key and name are converted. Initial values and newly added fields keep the representation supplied by the backend. A replacement renderer owns its conversion function too.

## Shipping components in a package

A Filament package, such as a Composer package, Rust crate or Go module with a custom field, ships the field's React half in a `ui` directory beside its code. The directory is an npm package that the app's Vite plugin copies, so its `package.json` needs:

- A `name`, under which the plugin copies it into `node_modules`.
- The `files` it ships.
- A `./components` export of a module that exports its components as a `components` map, by `type`.
- The `peerDependencies` its components import, each as an exact version or a caret range, which the plugin checks against the app's installed versions. Filament's own `@filament-hq/ui` is always there, so it needs no entry.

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
import { RatingField, type RatingFieldProps } from './rating'

export const components = {
    rating: (props: RatingFieldProps) => <RatingField {...props} />,
}
```

An app enables the package by listing it in the Vite plugin's [`packages` option](overview#copying-filament-packages), and in its `filament-ui` command. `createPageResolver()` then registers the package's components before the app's own, so the app may still replace one by registering the same `type`.

Ship the component's CSS in the package too, with its own export, and tell apps to import it from their panel's [theme](themes), such as `@import '@acme/filament-rating/rating.css';`.
