# UI internal style

How code in `core/`, `react/`, `vite-plugin/` and `tests/`, and in the demos' `resources/js/filament/` and `resources/css/filament/`, is written, beyond what Prettier and the demos' linters enforce.

## TypeScript and React

- Spell names out in full: `methodArguments`, not `args` (`arguments` is reserved); no `e`, `el` or `cb`.
- Filament's own fields bind to their form with `useField()`, exactly as custom fields do.
- Declare types before their first use. Use `type` for unions, mapped and derived types (`Pick<…>`), and `interface` otherwise. Use named exports, except where a tool needs a default export.
- Imports: package imports, a blank line, then relative imports.

## Comments

- Documented exports and members use `/** */` JSDoc.
- Describe behaviour directly, without comparing it with Filament PHP or Livewire, except where the code deliberately keeps PHP's names, such as hook classes and colors.

## CSS

### Design direction

- Build a calm, crisp, precise interface. Let content and custom themes carry the personality; use hierarchy, alignment and consistent states before decoration.
- Start with the corresponding Filament PHP component: inspect its markup, CSS and rendered states to understand its spacing, hierarchy and interactions. Keep what works, then modernize details within the shared system. PHP's class names and incidental inconsistencies are not contracts here. Judge a departure next to neighboring components, not in isolation.
- Keep comfortable density rather than making everything compact. At the default scale, controls are at least 36px high, label gaps are 8px, and card padding and schema gaps are 24px. Tighten a specific relationship when it improves clarity; don't shrink the whole interface to polish one component.
- Inputs, buttons and dropdowns share the corner baseline, currently 6px. Cards use twice that baseline. For closely inset shapes, such as options inside dropdowns or items inside navigation tracks, subtract the inset from the outer radius and clamp at zero to keep corners concentric. Independent components inside cards retain their own shape roles.
- Keep labels, buttons and metadata medium weight, headings semibold, and supporting text quieter than values. Pair font sizes with line heights, tighten heading tracking as size grows, and balance headings or pretty-wrap short descriptions. Use tabular numbers where values align or change in place.
- Use low-alpha neutral rings and soft elevation instead of heavy borders. Dividers and hover fills should adapt to the surface beneath them. Dark layers need their own contrast and faint inset highlights, not inverted light shadows. Solid buttons get a subtle inner edge and top highlight.
- Keep selected labels neutral and strong; put accent color in an icon or small indicator. Raise active items from recessed tracks. Fields use a 1px focus edge and soft 3px halo without changing size. Keep hover subtle, button press feedback small, and motion short with faster exits. Preserve visible focus and reduced-motion behavior.

### Writing and choosing tokens

- `core/tokens.css` owns shared foundations (spacing, corner radius, typography) and semantic roles (elevation, surfaces, foregrounds, boundaries, states and motion). Start a component with existing decisions across all of these, not just its colors and rounding.
- Name foundations for their cross-component meaning, and role tokens for their purpose and actual consumers. For example, `--fi-corner-radius` serves controls and dropdowns, `--fi-muted-color` serves text and icons, and `--fi-button-press-offset` serves buttons only. If reuse makes a name misleading, rename the shared decision rather than adding an alias to preserve the old name.
- Reuse a token because its role matches, not because its current value happens to match. Add a role only when a theme needs to change that decision independently; derive related dimensions from the foundations. Keep optical details such as a chevron's rotation local instead of exposing one variable per declaration. A theme should restyle the interface by changing a small set of shared decisions.
- Use the five elevation roles: control, surface, raised, overlay and modal. The modal role is reserved for future modal components; don't invent extra levels for individual components. Keep elevation separate from focus halos and button edge treatments. Use `0 0 0 0 transparent`, not `none`, when flattening a shadow that participates in a composed shadow list.
- Design light and dark values together for every color and elevation role. Geometry and typography normally share values across modes. Derive hover, focus, invalid, disabled and selected states from their roles rather than introducing component-specific palettes.
- `core/utilities.css` maps tokens to Tailwind's `@theme inline` aliases. Use `fi-` aliases for themed utilities (`gap-fi-6`, `text-fi-body`, `rounded-fi`); these are internal mappings, not a second token system. Use native CSS when it expresses composition or an optical detail more clearly than `@apply`.
- Shared overrides belong on `:root`: derived variables resolve where declared, so overriding a foundation on a descendant doesn't recalculate inherited role values. For local customization, override the consumed role or hook. Keep the public token reference and theme recipes in [Themes](docs/04-themes.md) current rather than duplicating them here.

### Owning and composing styles

- Tailwind CSS, applied to semantic `fi-` hook classes with `@apply`, with child rules nested with `&`. Name hooks by the component and part they describe; reuse existing names only when they describe the same concept consistently. Keep utilities out of React markup.
- `core/components.css` owns the cascade order: UI SDK behavior, then `filament.tokens`, `filament.base` and `filament.components`. Import a component's stylesheet there in `filament.components`; keep React entry points free of CSS imports.
- The Vite plugin compiles Filament's CSS entry points separately in the copy in `node_modules`, so application prefixes and theme settings don't affect them. Apps configure their own Tailwind pipeline for their own CSS. Don't import Tailwind Preflight or scan app markup from Filament's CSS.
- `core/reset.css` normalizes box sizing only inside component roots, including popups. Add new standalone roots there when needed; reset a component's heading and paragraph margins in its own stylesheet. Only `core/base.css`, loaded by the panel theme, may reset the whole document.
- App themes and custom component CSS remain unlayered by default, so they override Filament without specificity escalation or `!important`.
- Use UI SDK's public state attributes for SDK components and semantic attributes for native controls. Order interaction rules hover, focus-visible, active, then disabled; invalid and selected combinations must retain their own focus and disabled treatments.

### Extending and reviewing the system

- Add each component to its owning stylesheet using the existing tokens and hooks first. If it needs a new shared decision, define the token in `tokens.css`, add an alias in `utilities.css` only if `@apply` needs one, and document its theming purpose. Check existing consumers when changing a shared role.
- Review a new component beside existing fields, buttons and surfaces in both demos, in light and dark, at desktop and mobile widths and in RTL. Exercise applicable hover, keyboard focus, press, invalid, disabled, loading, selected, empty and open-overlay states. Check long labels, wrapped content and nested corners, not just the default screenshot.
- Check shared-token overrides as well as defaults: a different accent, font or corner baseline must still produce coherent controls, readable states and matching overlays. Component-only imports must leave the host page's styles alone; panel themes own document styles.
- Preserve the accepted density and hierarchy while adding components. Bring deliberate changes to the overall visual direction to review with rendered comparisons; don't hide a redesign inside a new component or token cleanup.

## Tests

- Test names put code in backticks, with `()` for functions.
