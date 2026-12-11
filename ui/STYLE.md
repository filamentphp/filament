# UI internal style

How code in `core/`, `react/`, `vite-plugin/` and `tests/`, and in the demos' `resources/js/filament/` and `resources/css/filament/`, is written, beyond what Prettier and the demos' linters enforce.

## TypeScript and React

- Spell names out in full: `methodArguments`, not `args` (`arguments` is reserved); no `e`, `el` or `cb`.
- Filament's own fields bind to their form with `useField()`, exactly as custom fields do.
- Declare types before their first use. Use `type` for unions, mapped and derived types (`Pick<…>`), and `interface` otherwise. Use named exports, except where a tool needs a default export.
- Imports: package imports, a blank line, then relative imports.

## JavaScript and TypeScript spacing

- Separate logical phases within a function with blank lines, such as validation, state resolution, persistence and the result. Keep closely related statements together.
- Leave wrapping to Prettier and follow the configured lint rules. Keep short functions compact rather than separating every statement with a blank line.

## Comments

- Documented exports and members use `/** */` JSDoc.
- Describe behaviour directly, without comparing it with Classic or Livewire, except where the code deliberately keeps Classic's names, such as hook classes and colors.

## CSS

### Design direction

- Build a calm, crisp, precise interface. Let content and custom themes carry the personality; use hierarchy, alignment and consistent states before decoration.
- Start with the corresponding Classic component: inspect its markup, CSS and rendered states to understand its spacing, hierarchy and interactions. Keep what works, then modernize details within the shared system. Classic's class names and incidental inconsistencies are not contracts here. Judge a departure next to neighboring components, not in isolation.
- Keep comfortable density rather than making everything compact. With the default foundations and density, controls are at least 36px high, label gaps are 8px, and card padding and schema gaps are 24px. Tighten a specific relationship when it improves clarity; don't shrink the whole interface to polish one component.
- Inputs, buttons and dropdowns share the corner baseline, currently 6px. Cards use twice that baseline. For closely inset shapes, such as options inside dropdowns or items inside navigation tracks, subtract the inset from the outer radius and clamp at zero to keep corners concentric. Independent components inside cards retain their own shape roles.
- Keep labels, buttons and metadata medium weight, headings semibold, and supporting text quieter than values. Pair font sizes with line heights, tighten heading tracking as size grows, and balance headings or pretty-wrap short descriptions. Use tabular numbers where values align or change in place.
- Use low-alpha neutral rings and soft elevation instead of heavy borders. Dividers and hover fills should adapt to the surface beneath them. Dark layers need their own contrast and faint inset highlights, not inverted light shadows. Solid buttons get a subtle inner edge and top highlight.
- Keep selected labels neutral and strong; put accent color in an icon or small indicator. Raise active items from recessed tracks. Fields use a 1px focus edge and soft 3px halo without changing size. Keep hover subtle, button press feedback small, and motion short with faster exits. Preserve visible focus and reduced-motion behavior.

### Writing and choosing tokens

- Share Tailwind foundations for ordinary dimensions, font family, font weights, text sizes, rounding and content width. `core/tokens.css` owns semantic roles and their standalone fallbacks, including elevation, surfaces, foregrounds, boundaries, states, motion and selective density. Start a component with existing decisions across all of these, not just its colors and rounding.
- Name foundations for their cross-component meaning, and role tokens for their purpose and actual consumers. For example, `--fi-corner-radius` serves controls and dropdowns, `--fi-muted-color` serves text and icons, and `--fi-button-press-offset` serves buttons only. If reuse makes a name misleading, rename the shared decision rather than adding an alias to preserve the old name.
- Reuse a token because its role matches, not because its current value happens to match. Add a role only when a theme needs to change that decision independently; derive related dimensions from the foundations. Keep optical details such as a chevron's rotation local instead of exposing one variable per declaration. A theme should restyle the interface by changing a small set of shared decisions.
- Use the five elevation roles: control, surface, raised, overlay and modal. The modal role is reserved for future modal components; don't invent extra levels for individual components. Keep elevation separate from focus halos and button edge treatments. Use `0 0 0 0 transparent`, not `none`, when flattening a shadow that participates in a composed shadow list.
- Design light and dark values together for every color and elevation role. Geometry and typography normally share values across modes. Derive hover, focus, invalid, disabled and selected states from their roles rather than introducing component-specific palettes.
- Use ordinary Tailwind `@apply` utilities for general dimensions (`size-5`, `gap-1`, `px-2`), and `var(--spacing, 0.25rem)` for native CSS calculations. Use ordinary Tailwind font-family and font-weight variables with standalone fallbacks. Semantic text sizes default to Tailwind's `--text-xs`, `--text-sm`, `--text-base`, `--text-lg` and `--text-2xl`; pair them with Filament's length-valued line-height roles, not Tailwind's unitless paired ratios.
- `core/utilities.css` maps semantic roles to Tailwind's `@theme inline` aliases (`gap-fi-field`, `text-fi-tight`, `rounded-fi`). Add aliases only for roles consumed by `@apply`, not numeric copies of Tailwind's scales. Use native CSS when it expresses composition or an optical detail more clearly.
- Read `--fi-control-density` and `--fi-layout-density` only in the approved role derivations in `tokens.css`, clamped to `0.5`–`1.5`, defaulting to `1`. Control density changes control padding/gaps and option padding; layout density changes field/schema/section/group/action spacing and page padding. Keep icons, badges, embedded clear/remove targets, the topbar shell, breakpoints, typography, focus, strokes and width limits outside density. Size the shared control minimum around text, icons and populated badges as well as control padding, so customized Tailwind spacing keeps single-line controls aligned. Preserve its `1.75rem` floor and the primary coarse pointer's `2.75rem` floor for outer controls, navigation, options and search. Center and inset embedded actions without adding block margins that force a taller outer row; they keep independent defaults, not a universal 44px target guarantee.
- Shared overrides belong on `:root`: derived variables resolve where declared, so overriding a foundation on a descendant doesn't recalculate inherited role values. For local customization, override the consumed role or hook. Keep the public token reference and theme recipes in [Themes](docs/04-themes.md) current rather than duplicating them here.

### Owning and composing styles

- Tailwind CSS, applied to semantic `fi-` hook classes with `@apply`, with child rules nested with `&`. Name hooks by the component and part they describe; reuse existing names only when they describe the same concept consistently. Keep utilities out of React markup.
- `core/components.css` owns the cascade order: UI SDK behavior, then `filament.tokens`, `filament.base` and `filament.components`. Import a component's stylesheet there in `filament.components`; keep React entry points free of CSS imports.
- The Vite plugin compiles Filament's CSS entry points separately in the copy in `node_modules`: application prefixes and compile-time theme settings don't change that compilation. Runtime host foundation variables intentionally affect Filament. Apps configure their own Tailwind pipeline and retain foundations used only by Filament with `@theme static`; prefixed apps bridge customized variables to the unprefixed foundations as documented in [Themes](docs/04-themes.md). Don't import Tailwind Preflight or scan app markup from Filament's CSS.
- `core/reset.css` normalizes box sizing only inside component roots, including popups. Add new standalone roots there when needed; reset a component's heading and paragraph margins in its own stylesheet. Only `core/base.css`, loaded by the panel theme, may reset the whole document.
- App themes and custom component CSS remain unlayered by default, so they override Filament without specificity escalation or `!important`.
- Use UI SDK's public state attributes for SDK components and semantic attributes for native controls. Order interaction rules hover, focus-visible, active, then disabled; invalid and selected combinations must retain their own focus and disabled treatments.

### Extending and reviewing the system

- Add each component to its owning stylesheet using the existing tokens and hooks first. If it needs a new shared decision, define the token in `tokens.css`, add an alias in `utilities.css` only if `@apply` needs one, and document its theming purpose. Check existing consumers when changing a shared role.
- Review a new component beside existing fields, buttons and surfaces in all three demos, in light and dark, at desktop and mobile widths and in RTL. Exercise applicable hover, keyboard focus, press, invalid, disabled, loading, selected, empty and open-overlay states. Check long labels, wrapped content and nested corners, not just the default screenshot.
- Check shared-token overrides as well as defaults: a different accent, font or corner baseline must still produce coherent controls, readable states and matching overlays. Component-only imports must leave the host page's styles alone; panel themes own document styles.
- Keep AST policy checks for stale/unknown variables, dependency cycles, semantic aliases, density boundaries and semantic focus/elevation/state rules. Browser tests verify runtime foundation propagation and density exclusions. These checks do not decide whether a token's role matches its consumers or whether the rendered interface looks coherent; review those decisions in context.
- Preserve the accepted density and hierarchy while adding components. Bring deliberate changes to the overall visual direction to review with rendered comparisons; don't hide a redesign inside a new component or token cleanup.

## Tests

- Test names put code in backticks, with `()` for functions.
