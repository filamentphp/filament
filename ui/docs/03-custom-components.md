---
title: Custom components
---

## Introduction

A custom component's backend half sends a node with its own `type` and props. Register a renderer under the same `type` in the `components` option of `createPageResolver()`. For example, the [Laravel PHP](../../laravel-php/docs/03-schemas/01-overview.md#building-custom-components) example sends `status-card` with a `status` prop. The [Laravel Rust](../../laravel-rust/docs/03-schemas/04-custom-components.md) and [Laravel Go](../../laravel-go/docs/03-schemas/04-custom-components.md) examples send `badge` with a `label` prop:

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

Filament's own components register through the same registry. Registering a built-in `type`, such as `text-input`, replaces Filament's component with yours.

An app page that renders a `Schema` itself, outside a panel, registers its components with `registerComponents()` before it renders.

For more than a few lines of JSX, put the React component in its own file, such as `resources/js/filament/badge.tsx`, and its CSS in the panel's [theme](themes). If you need React hooks, call them inside that component. Filament calls the renderer as a function, so don't call hooks directly in it.

## Rendering a component

Each registered function renders one node. It receives six arguments:

1. The node's `props`.
2. Its body `children`, as a React node.
3. The child nodes themselves, as `schema`.
4. The node's absolute `key`, or `''` when it has none.
5. The immediate child schema's `layout` (`SchemaLayout` or `undefined`).
6. Its named `slots`, a record of React nodes, separate from the body.

The parent grid applies your component's `columnSpan` automatically. `children` already includes its [layout](pages-and-schemas#laying-out-a-schema). If you render the raw child nodes yourself, pass both values to `<Schema schema={schema} layout={layout} />`. This is how forms retain their own layout while rendering children inside the form's state provider.

When the parent requires specific child elements, use `<Schema schema={schema} unwrapped />` to omit the grid and its item wrappers. The registry still resolves keys, visibility, slots and expressions. For example, use `RepeatableTable` from `@filament-hq/ui/react` with `label` and `columns` and render the unwrapped schema as its children. Register each row's type to return a `<tr>` containing `<RepeatableTableCells schema={schema} />` with the row's own child schema. The cells keep their positions when a component is hidden.

If you return text alongside hidden inputs, wrap the text in an element such as `<span>`. When every top-level element has the `hidden` attribute or is an `<input type="hidden">`, the grid leaves the cell out and cannot apply a span to bare text. Use the schema's visibility setting to hide a whole component.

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
    card: (props: { title: string }, children) => (
        <Card {...props}>{children}</Card>
    ),
})
```

### Rendering lists and hiding empty containers

Set `hideWhenEmpty` on a renderer that only wraps its body. If a section contains only this component, its toggle disappears when you hide the last item. Leave `hideWhenEmpty` unset to show an empty state or [named slots](#rendering-named-slots) without a body.

Pass `list="ul"` or `list="ol"` to `Schema` to render each visible body component in a `<li>`. The list uses the schema's columns, gaps and spans. Use `className` to style it:

```tsx
import { type ComponentRenderer, registerComponents, Schema } from '@filament-hq/ui/react'

const steps: ComponentRenderer = (_props, _children, schema, _key, layout) => (
    <Schema schema={schema} layout={layout} list="ol" className="app-steps" />
)
steps.hideWhenEmpty = true

registerComponents({ steps })
```

Filament checks [schema visibility](#following-expressions) without calling child renderers. Returning `null` from a child doesn't tell its parent that the child is hidden. A replacement renderer doesn't inherit `hideWhenEmpty` from the built-in renderer.

### Rendering named slots

Backend layout components configure named content with `slot()` in PHP, `slot()` in Rust and `Slot()` in Go. Sections use slots for their `header` and `footer` content.

The registry separates these nodes from body `children` and raw body `schema`, then passes them in the sixth argument. Slots without visible content are absent. Filament only calls child renderers for the `children` and slots you render:

```tsx
import { registerComponents } from '@filament-hq/ui/react'

registerComponents({
    card: (_props, children, _schema, _key, _layout, slots) => (
        <article className="app-card">
            {slots.header}
            {children}
            {slots.footer}
        </article>
    ),
})
```

Slot children use the normal component registry, expressions and form context. A slot name adds a level to both component keys and field state paths; it does not create a new form. Keep form state, validation and persistence on the enclosing form. Do not put interactive schema content inside a heading or a paragraph.

### Following expressions

A setting that the backend gives an expression, such as a heading that follows another field, changes as the user types without a request. The schema works out the expression from the form's values and passes your component the result as an ordinary prop. It also hides a component when its `hiddenWhen` expression evaluates to `true`. Your component only reads its props, so it follows expressions without code of its own. A prop that an expression can turn empty, such as a placeholder, should treat an empty value as absent.

## Calling methods on the server

A component calls its methods with `useComponentMethod()`, passing its absolute key. It returns two functions. `call()` runs a method that only reads: it posts the method's name and arguments, with the values of the form around the component, and resolves to the method's result:

```tsx
import { useComponentMethod } from '@filament-hq/ui/react'

// Inside your React component:
const { call } = useComponentMethod(componentKey)

async function renderPreview(text: string, signal: AbortSignal) {
    const result = await call<{ html: string }>('render', { text }, signal)

    return result.html
}
```

Use the key passed to your component's renderer. Your request handler can call `renderPreview()` with an `AbortController`'s signal. Abort the previous request when its input changes or the component unmounts, and handle failures in your preview UI. The result here is HTML, so sanitize it on the server before rendering it with `dangerouslySetInnerHTML`.

Read-only methods run alongside the form's other requests. They receive current values without marking the user's pending changes as sent.

### Changing the form's state from a method

`write()` runs a writing method, such as a template picker's `apply`. It runs in turn with the form's other requests, after the user's pending changes, and the form applies the values it changed and renders again. It resolves to the method's response, and the form shows a failure itself, so you only need to catch it:

```tsx
import { Button, useComponentMethod } from '@filament-hq/ui/react'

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
```

A writing method needs a form around the component. Outside one, `write()` rejects.

## Writing a custom field

A custom field binds to its form with `useField()`, exactly as Filament's own fields do. Its props extend `FieldProps` with the settings its backend sends. For example, the `rating` field in [Laravel PHP](../../laravel-php/docs/04-forms/01-overview.md#building-a-custom-field), [Laravel Rust](../../laravel-rust/docs/04-forms/06-custom-fields.md) and [Laravel Go](../../laravel-go/docs/04-forms/06-custom-fields.md) sends `stars` and expects an integer from 1 to that number. Save its React component in `resources/js/rating.tsx`:

```tsx
import { type FieldProps, useField } from '@filament-hq/ui/react'

export interface RatingFieldProps extends FieldProps {
    stars: number
}

export function RatingField({
    name,
    label,
    helperText,
    required,
    disabled,
    live,
    stars,
}: RatingFieldProps) {
    const field = useField({ name, live })
    const selectedRating = typeof field.value === 'number' ? field.value : 0

    // Each radio carries the description, since a fieldset can't take focus.
    const describedBy = [
        helperText && field.descriptionId,
        field.error && field.errorId,
    ]
        .filter(Boolean)
        .join(' ')

    return (
        <fieldset disabled={disabled} onBlur={field.blurred}>
            <legend
                className="fi-fo-field-label"
                data-required={required ? '' : undefined}
            >
                {label}
            </legend>
            {Array.from({ length: stars }, (_, index) => index + 1).map(
                (star) => (
                    <label key={star}>
                        <input
                            type="radio"
                            name={name}
                            checked={star === selectedRating}
                            onChange={() => field.commit(star)}
                            aria-label={`${star} of ${stars} stars`}
                            aria-invalid={field.error ? true : undefined}
                            aria-describedby={describedBy || undefined}
                        />
                        ★
                    </label>
                ),
            )}
            {helperText && (
                <p
                    id={field.descriptionId}
                    className="fi-fo-field-wrp-helper-text"
                >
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

In `resources/js/app.tsx`, pass this map as the `components` option of `createPageResolver()` [as shown above](#introduction), alongside any other renderers:

```tsx
import { RatingField, type RatingFieldProps } from './rating'

const components = {
    rating: (props: RatingFieldProps) => <RatingField {...props} />,
}
```

`useField()` returns:

- `id`, `descriptionId` and `errorId`, unique IDs for the field's control, its helper text and its error. Put `aria-invalid` and `aria-describedby` on the focusable control, so screen readers announce the error, and the form can move focus to the first invalid field after a failed submit.
- `value`, the field's value at its state path, or `null`. The browser reads JSON numbers as JavaScript numbers. Send IDs outside the safe integer range (±9007199254740991) as strings to preserve them exactly.
- `error`, its validation message, if any.
- `setValue()`, to call as the user types. A [live](forms#sending-changes-to-the-server) field sends the change after a typing pause or, with `live.onBlur`, when the user leaves the field.
- `commit()`, to call when the user chooses a value. A live field sends it at once, or after `live.debounce` when it's set, even when it's live on blur.
- `blurred()`, to call when the user leaves the field, for fields that are live on blur.

Reuse Filament's `fi-` classes, such as `fi-fo-field-label` and `fi-fo-field-wrp-error-message`, so your field looks like Filament's own.

With `data-required`, `fi-fo-field-label` marks the field as required. Screen readers skip the mark on a `<label>`, since the control announces it, and read it out on a `<legend>`, since a group has no required state of its own.

### Converting values when props change

If a field's dynamic props change the type of value it holds, attach a pure `convertValue(previousProps, nextProps, value)` function to its registered renderer. Return the existing value when no conversion is needed. Filament's text input uses this to switch between text and numbers.

Filament converts values before queued requests read them and marks the converted fields as changed, without scheduling another request. The function may run more than once as expressions settle, so it must not call `setValue()`, send requests or perform other side effects. Cyclic or excessively interdependent conversions cause a configuration error and leave the previous state in place.

Only fields with the same component type, key and name are converted. Initial values and newly added fields keep the representation supplied by the backend. A replacement renderer owns its conversion function too. See [handling failed requests](forms#handling-failed-requests) when a server response cannot be applied.

In the browser, a field hidden by an expression can still convert its value, for example when a select switches between one choice and a list. When fields share a state path, only visible fields can convert the shared value. If their converters disagree or all the fields are hidden, the browser leaves the value alone.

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
