---
title: Colors
---

## Introduction

Pass a color name to Text, Badge, Button or a schema action. The server sends only the name. Filament reads the CSS variables in scope on the element, so you can change a color for one section or an entire theme without changing your schema. Dialogs render under the document body. Define shared palettes on `:root` so the same names resolve inside and outside a dialog.

Use `gray`, `primary`, `success`, `info`, `warning` or `danger` for semantic colors. `gray` always uses a palette. Set numbered shades instead of `--gray`, `--gray-light` or `--gray-dark`, which Filament ignores. You can also choose Tailwind palettes directly, such as `indigo` or `emerald`.

For built-in and application-defined color types, see [Laravel PHP](../../laravel-php/docs/03-schemas/01-overview.md#using-custom-colors), [Laravel Rust](../../laravel-rust/docs/03-schemas/01-overview.md#using-custom-colors) or [Laravel Go](../../laravel-go/docs/03-schemas/01-overview.md#using-custom-colors).

## Choosing a color by name

Names must match `[a-z][a-z0-9-]*`. For `brand`, Filament checks the following sources in order:

| CSS variables | Result |
| --- | --- |
| `--brand-light` or `--brand-dark` | An exact color for the current mode |
| `--brand` | An exact color in either mode |
| `--brand-palette: indigo` | Tailwind's Indigo palette |
| `--brand-shades: 10 990` | The shades `--brand-10` and `--brand-990` |
| `--brand-50`, `--brand-500`, `--brand-900` | The available standard shades |

The standard shades are `50`, `100`, `200`, `300`, `400`, `500`, `600`, `700`, `800`, `900` and `950`. To use other shades, list distinct integers from 0 to 1000 separated by spaces and define every listed shade. Missing or unsupported colors leave ordinary styles in place and report `missing-or-unsupported-css` through `data-color-diagnostic` and a console warning.

If no custom definition matches a Tailwind name, Filament reads `--color-<palette>-<shade>` and falls back to the installed Tailwind palette for missing shades. To keep overrides that only Filament uses, [retain them with `@theme static`](04-themes.md#sharing-tailwind-foundations).

Plain semantic Text uses theme CSS unless you supply an exact color, alias or explicit shade list. An alias affects components that resolve the name, without rewriting theme variables for other controls. To change those too, [customize the theme](04-themes.md#changing-colors).

## Defining stylesheet values and surfaces

```css
:root {
    --navy: #1c398e;
    --status-light: #1e3a8a;
    --status-dark: #bfdbfe;
    --brand-50: #eff6ff;
    --brand-500: #3b82f6;
    --brand-900: #1e3a8a;
}

@supports (color: oklch(0.379 0.146 265.522)) {
    :root {
        --brand-900: oklch(0.379 0.146 265.522);
    }
}
```

Keep an authored sRGB base value before feature-gating newer color syntax. Selection uses browser-resolved sRGB and does not require `contrast-color()` or `color-mix()`. It does not invent a missing CSS fallback. The sRGB and enhanced definitions may resolve to slightly different colors, so test both.

Declare the actual opaque surface as `--fi-color-surface` on the container where it is painted. The shared page, Section and Modal styles declare their own surfaces. On a standalone host, set it yourself, together with `--fi-color-mode: light` or `dark`:

```css
.account-summary {
    --fi-color-surface: #ffffff;
    --fi-color-mode: light;
    background: var(--fi-color-surface);
}
```

Filament applies colors in the browser after hydration. Without JavaScript, components keep their ordinary CSS styles. Filament recalculates colors when you change the color or map, change `class`, `style` or `data-theme` on the element or an ancestor, or switch the system color scheme or forced colors. If you replace a stylesheet without one of these changes, remount the component. Filament doesn't track animated backgrounds.

## Selecting derived roles and preserving authored roles

When you specify an exact color, `Text` uses it for the text and `Badge` uses it for the background. A navy badge stays navy in dark mode unless you supply a separate dark color. Filament chooses black or white for the badge label.

For a palette, Text searches shades in ascending numeric order in light mode and descending order in dark mode. A badge uses the first shade in that order as its surface and searches the same list for its label. The first foreground reaching 4.5:1 wins. If none passes, the resolver checks black and white and uses the one with higher contrast. Shade numbers do not enforce luminance ordering.

The target is best-effort AA, 4.5:1 for normal text, against declared opaque sRGB surfaces. Known single-layer alpha colors composite over that surface for measurement; exact authored CSS values remain intact. Authored foregrounds below 4.5:1 report `authored-contrast-below-aa`, without being silently replaced. An unavailable surface reports `missing-or-unsupported-surface`; the renderer preserves supported exact values but cannot promise a readable derived label there.

Shadows, unknown ancestor opacity, images, gradients, blend modes, animated backgrounds, wide-gamut displays and glyph antialiasing are not covered. Browser forced-colors settings can override the final paint; these measurements do not establish contrast for that system palette. The surface declaration must match what your application paints. A diagnostic is not an accessibility fix; review authored conflicts yourself. Passive badges remain escaped text with no button role, keyboard stop or automatic live-region announcement.

## Coloring standalone buttons and badges

Import `Button` and `Badge` from the shared React package. These are frontend primitives for custom pages and components in all three implementations, not additional server-side schema builders. Load the panel theme or `@filament-hq/ui/components.css` as described in [Themes](04-themes.md).

```tsx
import { Badge, Button } from '@filament-hq/ui/react'

export function ProjectActions({ publishProject }: { publishProject: () => Promise<void> }) {
    return (
        <>
            <Badge color="success">Published</Badge>
            <Button color="navy" onClick={publishProject}>Publish project</Button>
            <Button color="gray" variant="outlined">Save draft</Button>
        </>
    )
}
```

`Button` defaults to `primary` and `Badge` defaults to `gray`. Solid buttons use your exact color for the background. Outlined buttons use it for the label and border, even when contrast is low. Check the result in both modes on each background where the button appears.

Solid buttons try complete background and label combinations in order:

| Treatment | Preferred backgrounds | Label |
| --- | --- | --- |
| Light | `600`, then `500` | `50`, `100`, `200`, then white |
| Light, when neither passes | `500`, `600`, `400`, `300`, then remaining conventional shades | Search from the highest shade down |
| Dark | `900`, `950`, `800`, then remaining conventional shades | Search from the lowest shade up |
| Gray | White in light mode, `900`, `950`, `800` in dark mode | Check both resting and hover backgrounds |

If no conventional combination passes, a colored button tries the lowest available background in light mode or highest in dark mode. It checks palette labels against that background before allowing black or white. For example, a palette with only `10` and `990` still works. Filament does not try every possible pair of nonstandard shades.

Outlined and gray buttons use `--fi-hover-fill` and keep their label stable. They skip the overlay if no derived label can pass against both backgrounds. Authored outlines report a diagnostic if they fail against either state. Colored solid buttons keep their fill and change elevation on hover. Both variants derive a separate focus ring targeting at least 3:1 against the declared surface.

Button accepts `variant="solid" | "outlined"` and `size="sm" | "md" | "lg"`. The default size is `md`; the small size retains the shared minimum control target. Pass icons as children with an accessible name for icon-only controls. Native button props and UI SDK's `render`, `className` and `children` state callbacks remain available. For example, `render={<a href="/projects" />}` preserves link semantics.

Return a Promise from `onClick` to keep the button pending until it settles. It keeps focus, reports `aria-busy`, suppresses repeat presses and announces `pendingAnnouncement` for slow operations. Use the children callback to show progress or an error; handle the application's failure message and retry policy yourself. `disabled` removes the control from keyboard navigation; add `focusableWhenDisabled` to keep it reachable. Button defaults to `type="button"`; use `type="submit"` explicitly in a form. Badge remains a passive span and accepts span props and children; use Text's existing size and weight configuration for schema badges.

## Defining component shade priorities

Custom React components can use `useColor()` with their own `ColorMap`. Each mode lists complete combinations in priority order. A combination names the CSS properties or custom properties to resolve together. This lets you prefer a pale surface with dark text before trying a darker treatment, rather than selecting the background and label independently.

```tsx
import { useColor, type ColorMap } from '@filament-hq/ui/react'

const statusColors: ColorMap = {
    authored: 'background-color',
    light: [
        {
            'background-color': { shades: [100] },
            color: { shades: [900, 800], against: 'background-color' },
            'outline-color': { shades: [500, 600], against: 'surface', minContrast: 3 },
        },
        {
            'background-color': { shades: [900] },
            color: { shades: [50, 100], against: 'background-color', fallback: 'neutral' },
            'outline-color': { shades: [500, 600], against: 'surface', minContrast: 3, fallback: 'neutral' },
        },
    ],
    dark: [
        {
            'background-color': { shades: [900] },
            color: { shades: [100, 50], against: 'background-color', fallback: 'neutral' },
            'outline-color': { shades: [400, 300], against: 'surface', minContrast: 3, fallback: 'neutral' },
        },
    ],
}

export function Status({ color, children }: { color: string; children: string }) {
    const reference = useColor(color, statusColors)

    return <span ref={reference} className="account-status">{children}</span>
}
```

Provide ordinary CSS for `.account-status`, including outline geometry. List the shade numbers your component prefers; unavailable numbers are skipped. You can also use `shades: 'ascending'` or `'descending'` to search all available shades numerically. Each slot takes its first passing shade; use separate combinations to try alternative backgrounds when other slots fail.

Include `'white'` or `'black'` in a shade list to try an explicit neutral at that position, such as `shades: [50, 100, 'white']` for a light label. These candidates still need to pass the slot's contrast threshold. Unlike `fallback: 'neutral'`, an explicit neutral can satisfy an earlier combination before the resolver tries other backgrounds.

Instead of `shades`, use `variable: '--fi-hover-fill'` to read a scoped CSS color variable. By default the resolver composites the overlay over the declared surface. To composite over another slot without requiring a contrasting fill, add `against: '--background', minContrast: 1`. A missing variable skips that combination and reports `missing-or-unsupported-css` if no alternative passes.

Palette shades and variable inputs containing `currentColor` use the parent's foreground so that a derived label cannot change its own inputs. Avoid `currentColor` in an authored background: it would follow the label chosen against that same background. Keep input variable names separate from component outputs such as `--fi-button-bg`. The resolver leaves ordinary styles in place and reports `self-dependent-color` for direct conflicts. A circular or unknown slot reference reports `invalid-map` on the affected element.

If your map publishes `--fi-color-surface` for its children, don't use that variable in the same element's palette, even indirectly through `var()` or `color-mix()`. The browser resolves those references before Filament reads them, so each update could reuse the previous result. Define the palette on the parent or use a separate input variable instead.

`against` names another slot in the same combination, or `surface` for the declared container surface. Use an array such as `against: ['surface', '--hover-background']` to require one stable foreground to pass against every listed background. Slots can reference properties declared later, but cannot form a cycle. Without `against`, a slot uses the first available shade without imposing a contrast threshold. With `against`, the default threshold is 4.5:1; set `minContrast` explicitly for other roles. Derived alpha shades composite over the first referenced background and render as an opaque color, checked against every background. Authored alpha foregrounds remain exact and are diagnosed using their actual composition over each background.

Filament uses the first combination that satisfies every slot. If none works, it retries the last combination, allowing black or white wherever you set `fallback: 'neutral'`. The same contrast thresholds apply. In the example, the outline needs this fallback too, since an exact color like `navy` has no numbered shades. If the retry fails, Filament keeps your exact color, leaves the remaining styles to CSS and reports `no-passing-combination`.

`authored` identifies the property that preserves a single or light/dark pair value. For example, `background-color` keeps an exact navy surface while derived labels still seek readable contrast. Include that property in your combinations. Keep the map outside the component, or memoize it when its rules depend on props. Do not mutate a map after passing it to `useColor()`.

Let `useColor()` manage the inline properties in your map. If you also need a dynamic fallback, set it through a separate CSS variable. For example, use `color: var(--status-label)` in your stylesheet and update `--status-label` from React. If React writes `color` directly, the hook can restore an outdated value when it stops managing the property.

For hover or other states, resolve additional custom-property slots such as `--status-hover-background` and `--status-hover-text`, with the text checked against that background. Consume them in your component's state selectors. The resolver does not add hover, focus or disabled behavior. Text's default maps retain its existing palette treatment; badge outlines remain theme-controlled unless a component's map explicitly owns them.

## Sharing browser work

Repeated components share bounded caches keyed by the resolved palette, mode and component map. Opaque badges reuse their background and label across containers without reading the surrounding surface. Solid buttons also reuse opaque fills and labels, but check their focus ring against each distinct surface. Text, outlined buttons and translucent backgrounds still depend on the declared surface. Context-dependent CSS expressions require local resolution; ordinary color literals let the browser share more work.

One observer and shared preferred-color-scheme and forced-colors listeners serve measured components in each document. Updates read scoped inputs before applying component styles. Plain semantic Text checks for overrides but skips palette measurement by default. Subscriptions are released on unmount; the last subscription releases the measurement canvas and caches. Every measured element still needs its scoped variables read and its styles applied, so large views should also use appropriate pagination or virtualization.
