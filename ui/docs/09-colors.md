---
title: Colors
---

## Introduction

Text, badges, buttons and actions take a color name. Use `gray`, `primary`, `success`, `info`, `warning` or `danger`, a Tailwind palette such as `indigo`, or a name you [define in your stylesheet](#defining-stylesheet-values-and-surfaces). The backend sends only the name, as configured in [Laravel PHP](../../laravel-php/docs/03-schemas/04-primes.md#using-custom-colors), [Laravel Rust](../../laravel-rust/docs/03-schemas/04-primes.md#using-custom-colors) or [Laravel Go](../../laravel-go/docs/03-schemas/04-primes.md#using-custom-colors).

Filament reads the color's CSS variables in the browser and picks shades that contrast with the surface behind the component. To change the semantic colors for every component, [customize the theme](themes#changing-colors).

## Defining stylesheet values and surfaces

Define a color by name on `:root`, as one exact value, a light and dark pair, or numbered shades:

```css
:root {
    --navy: #1c398e;
    --status-light: #1e3a8a;
    --status-dark: #bfdbfe;
    --brand-50: #eff6ff;
    --brand-500: #3b82f6;
    --brand-900: #1e3a8a;
}
```

Names match `[a-z][a-z0-9-]*`. For `brand`, Filament checks these variables in order:

| CSS variables | Result |
| --- | --- |
| `--brand-light` or `--brand-dark` | An exact color for the current mode |
| `--brand` | An exact color in both modes |
| `--brand-palette: indigo` | Tailwind's Indigo palette |
| `--brand-shades: 10 990` | Only the listed shades, `--brand-10` and `--brand-990`, which must all be defined |
| `--brand-50` to `--brand-950` | The standard shades you define |

An undefined color keeps the component's normal styles and logs a warning.

A component on your own background needs to know that background to pick readable shades. Set `--fi-color-surface` to its opaque color and `--fi-color-mode` to `light` or `dark`:

```css
.account-summary {
    --fi-color-surface: #ffffff;
    --fi-color-mode: light;
    background: var(--fi-color-surface);
}
```

Pages, sections and modals already set their own surface.

## Coloring standalone buttons and badges

`Button` and `Badge` take the same color names in your own React components:

```tsx
import { Badge, Button } from '@filament-hq/ui/react'

export function ProjectActions({ publishProject }: { publishProject: () => Promise<void> }) {
    return (
        <>
            <Badge color="success">Published</Badge>
            <Button color="navy" onClick={publishProject}>Publish project</Button>
            <Button color="gray" variant="outlined">Save draft</Button>
            <Button color="warning" variant="badge">Change status</Button>
        </>
    )
}
```

`Button` defaults to `primary` and `Badge` to `gray`. An exact color, like `navy`, is used as the solid button's background or the badge's background, and Filament picks a readable label.

`Button` accepts `variant` (`solid`, `outlined` or `badge`) and `size` (`xs`, `sm`, `md`, `lg` or `xl`). Use `variant="badge"` for a button with the same tinted background and label colors as `Badge`.

`Button` defaults to `type="button"`, so set `type="submit"` in a form. Pass `render={<a href="/projects" />}` to render a link.

When `onClick` returns a promise, the button stays pending until it settles and ignores repeat presses.

## Defining component shade priorities

Your own components can pick shades with `useColor()` and a `ColorMap`. Each mode lists combinations in priority order, and Filament uses the first in which every slot passes its contrast check against the slot named in `against`:

```tsx
import { useColor, type ColorMap } from '@filament-hq/ui/react'

const statusColors: ColorMap = {
    authored: 'background-color',
    light: [
        {
            'background-color': { shades: [100] },
            color: { shades: [900, 800], against: 'background-color' },
        },
        {
            'background-color': { shades: [900] },
            color: { shades: [50, 100], against: 'background-color', fallback: 'neutral' },
        },
    ],
    dark: [
        {
            'background-color': { shades: [900] },
            color: { shades: [100, 50], against: 'background-color', fallback: 'neutral' },
        },
    ],
}

export function Status({ color, children }: { color: string; children: string }) {
    const reference = useColor(color, statusColors)

    return <span ref={reference} className="account-status">{children}</span>
}
```

- `shades` lists the shades to try, `'ascending'` or `'descending'` for all of them, or `'white'` and `'black'` at any position.
- `against` names another slot or `surface`. The default contrast is 4.5:1, and `minContrast` changes it.
- `fallback: 'neutral'` lets the last combination use black or white when no shade passes.
- `authored` names the property that takes an exact color, such as `navy`, unchanged.

Define the map outside the component, or memoize it, and don't set the same properties from React.
