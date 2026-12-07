---
title: Custom components
---

## Introduction

A custom component's backend half sends a node with its own `type` and props, as the [Rust](../../rust/docs/03-schemas/03-custom-components.md) and [Go](../../go/docs/03-schemas/03-custom-components.md) documentation explains. Its frontend half is a React component, registered under the same `type`. Pass your components to `createPageResolver()` with its `components` option:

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

Each registered function renders one node. It receives four arguments:

1. The node's `props`.
2. Its child components, already rendered, as `children`.
3. The child nodes themselves, as `schema`.
4. The node's absolute `key`, or `''` when it has none.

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

### Following conditions

A setting that the backend gives a condition, such as a heading that follows another field, changes as the user types without a request. The schema works out the condition from the form's values and passes your component the result as an ordinary prop, and it hides a component whose visibility condition is false. Your component only reads its props, so it follows conditions without code of its own. A prop that a condition can turn empty, such as a placeholder, should treat an empty value as absent.

## Calling methods on the server

A component calls its methods with `useComponentMethod()`, passing its absolute key. The function it returns posts the method's name and arguments, with the values of the form around the component, and resolves to the method's result:

```tsx
import { useComponentMethod } from '@filament-hq/ui/react'
import { useEffect, useState } from 'react'

export function MarkdownPreview({ componentKey, text }: { componentKey: string; text: string }) {
    const call = useComponentMethod(componentKey)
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

> [!NOTE]
> Writing methods, such as a repeater's `add`, go through the form's request queue, after the user's pending changes. Filament's repeater uses it, but there's no public hook yet for a custom component to call its own writing methods.

## Writing a custom field

A custom field binds to its form with `useField()`, exactly as Filament's own fields do. Its props extend `FieldProps`, which every field sends, with the props its backend half adds:

```tsx
import { type FieldProps, useField } from '@filament-hq/ui/react'

export interface RatingFieldProps extends FieldProps {
    stars: number
}

export function RatingField({ name, label, required, disabled, runsHooks, live, stars }: RatingFieldProps) {
    const field = useField({ name, runsHooks, live })
    const chosen = typeof field.value === 'number' ? field.value : 0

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
                        aria-invalid={star === 1 && field.error ? true : undefined}
                        aria-describedby={field.error ? `${name}-error` : undefined}
                    />
                    ★
                </label>
            ))}
            {field.error && (
                <p id={`${name}-error`} className="fi-fo-field-wrp-error-message">
                    {field.error}
                </p>
            )}
        </fieldset>
    )
}
```

`useField()` returns:

- `value`, the field's value at its state path, or `null`.
- `error`, its validation message, if any.
- `setValue()`, to call as the user types. A [live](forms#sending-changes-from-live-fields) field sends it once the user stops typing.
- `commit()`, to call when the user chooses a value. A live field sends it at once.
- `blurred()`, to call when the user leaves the field, for fields that are live on blur.

Reuse Filament's `fi-` classes, such as `fi-fo-field-label` and `fi-fo-field-wrp-error-message`, so your field looks like Filament's own.

With `data-required`, `fi-fo-field-label` marks the field as required. Screen readers skip the mark on a `<label>`, since the control announces it, and read it out on a `<legend>`, since a group has no required state of its own.
