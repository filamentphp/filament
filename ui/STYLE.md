# UI internal style

How code in `core/`, `react/`, `vite-plugin/` and `tests/`, and in the demos' `resources/js/filament/` and `resources/css/filament/`, is written, beyond what Prettier and the demos' linters enforce.

## TypeScript and React

- Spell names out in full: `methodArguments`, not `args` (`arguments` is reserved); no `e`, `el` or `cb`.
- Filament's own fields bind to their form with `useField()`, exactly as custom fields do.
- Every tooltip goes through `withTooltip()` in `react/tooltip.tsx`, which renders the one `.fi-tooltip` card; lint rejects importing UI SDK's tooltip anywhere else. A hand-positioned hover card, such as a table cell's errors, takes the `.fi-tooltip` class too.
- Built-in icons render `<Icon alias=…>`, and the UI's alias table holds each alias's default icon. Backends send only icons the developer set. When only the server knows which built-in default applies, it sends the alias, never an icon name.
- Resolve configurable defaults on the backend in the request locale. For browser-only text, including screen reader labels, use `useTranslations()`. Ship English and Arabic together as described in [Translating every feature](../.agents/skills/designing-neo-apis/SKILL.md#translating-every-feature).
- Declare types before their first use. Use `type` for unions, mapped and derived types (`Pick<…>`), and `interface` otherwise. Use named exports, except where a tool needs a default export.
- Imports: package imports, a blank line, then relative imports.
- Build conditional class lists as an array joined with `.filter(Boolean).join(' ')`. The formatter's Tailwind plugin trims the leading space from a `className` template literal branch such as `${inline ? ' fi-inline' : ''}`, which glues the class names together.

## JavaScript and TypeScript spacing

- Separate logical phases within a function with blank lines, such as validation, state resolution, persistence and the result. Keep closely related statements together.
- Leave wrapping to Prettier and follow the configured lint rules. Keep short functions compact rather than separating every statement with a blank line.

## Comments

- Documented exports and members use `/** */` JSDoc.
- Describe behaviour directly, without comparing it with Classic or Livewire, except where the code deliberately keeps Classic's names, such as hook classes and colors.

## CSS

### Design direction

- Build a calm, crisp, precise interface. Let content and custom themes carry the personality; use hierarchy, alignment and consistent states before decoration.
- Keep comfortable density rather than making everything compact. With the default foundations and density, controls are at least 36px high, label gaps are 8px, and card padding and schema gaps are 24px. Tighten a specific relationship when it improves clarity; don't shrink the whole interface to polish one component.
- Inputs, buttons and dropdowns share the corner baseline, currently 6px. Cards use twice that baseline. For closely inset shapes, such as options inside dropdowns or items inside navigation tracks, subtract the inset from the outer radius and clamp at zero to keep corners concentric. Independent components inside cards retain their own shape roles.
- Keep labels, buttons and metadata medium weight, headings semibold, and supporting text quieter than values. Pair font sizes with line heights, tighten heading tracking as size grows, and balance headings or pretty-wrap short descriptions. Use tabular numbers where values align or change in place.
- Use low-alpha neutral rings and soft elevation instead of heavy borders. Dividers and hover fills should adapt to the surface beneath them. Dark layers need their own contrast and faint inset highlights, not inverted light shadows. Solid buttons get a subtle inner edge and top highlight.
- Keep selected labels neutral and strong; put accent color in an icon or small indicator. Raise active items from recessed tracks. Fields use a 1px focus edge and soft 3px halo without changing size. Keep hover subtle, button press feedback small, and motion short with faster exits. Preserve visible focus and reduced-motion behavior.
- When an edge alone shows a control or its state, such as an unchecked checkbox or radio, give it at least 3:1 contrast with the surface beneath, as the muted text color has.
- Align what the eye reads, not boxes. An icon's box is wider than its glyph, so an icon at a padded edge reaches about `0.25em` into the padding to line up with text in neighboring rows, while an icon alone stays centered. A checkbox, radio or hint icon beside text centers on the text's first line, and an unpadded link lines up with the text around it.
- Attached parts read as one control: they share the frame's outline and elevation, with square inner corners, one shared edge and a full-height divider before each separate action. The frame's own outline draws the shared edge, so its hover, focus and error colors show there. Key the joined treatment to the parts actually rendered, so a frame without visible attachments keeps its own corners.
- Buttons embedded in a control or an item header draw only their icon until hovered, fill with `--fi-hover-fill` on hover, keep their focus ring inside themselves and don't move on press. Square icon buttons take `--fi-inset-button-size` and `--fi-inset-button-radius`.
- Loading states stand in for the loaded component's parts at the same size, and spinners fade in only when loading takes a while, so a fast load neither flashes nor shifts the layout.
- A link or button never wraps block content, such as a table, a heading or a list, since a button hides its content's structure from screen readers. It covers the content as a sibling sized to it, named by the entry's label, like a clickable table row's button; `EntryValue`'s `cover` does this for built-in entries. Inline text stays inside its link or button.
- Show transient feedback and details revealed on hover, such as a copy result or a compact cell's errors, in a tooltip or popover anchored to its trigger. It opens on hover and keyboard focus and closes on Escape, blur and leaving, so no message stays pinned over content. Announce results through a visually hidden live region that is mounted from the start.

### Porting a Classic component

- Render the Classic component in each state in the Classic demo and read its Blade view and CSS. List its parts, hook classes, states and spacing relationships. Keep its hook names and what works, then modernize details within the shared system.
- Translate Classic's literal utilities into roles instead of copying values: the input frame's `ring-gray-950/10` becomes `--fi-control-ring-color`, `rounded-lg` the corner baseline, and its 2px `ring-primary-600` focus the 1px focus edge and halo.
- Judge each departure next to neighboring Neo components, not in isolation, and compare the result with Classic's rendered states.

### Writing and choosing tokens

- Tailwind foundations own ordinary dimensions, font family and weights, text sizes, rounding and content width. `core/tokens.css` owns semantic roles, such as elevation, surfaces, foregrounds, boundaries, states, motion and density, with standalone fallbacks. Start a component from these existing decisions, not just its colors and rounding.
- Name a role token for its purpose and consumers: `--fi-corner-radius` serves controls and dropdowns, `--fi-button-press-offset` only buttons. Reuse a token because its role matches, not its current value. Add a role only when a theme needs to change it independently, and keep optical details such as a chevron's rotation local. If reuse makes a name misleading, rename it instead of adding an alias.
- Use the five elevation roles: control, surface, raised, overlay and modal (reserved for modals). Keep elevation separate from focus halos and button edges. Flatten a shadow in a composed list with `0 0 0 0 transparent`, not `none`.
- Design light and dark values together for every color and elevation role. Derive hover, focus, invalid, disabled and selected states from roles, not component-specific palettes.
- Use Tailwind `@apply` utilities for general dimensions and `var(--spacing, 0.25rem)` in native calculations. Text sizes use Tailwind's `--text-*` with Filament's length-valued line-height roles, not Tailwind's unitless ratios. `core/utilities.css` adds `@theme inline` aliases (`gap-fi-field`, `rounded-fi`) only for roles that `@apply` consumes.
- `--fi-control-density` and `--fi-layout-density` (`0.5`–`1.5`, default `1`) are read only in `tokens.css`. Control density scales control and option padding and gaps; layout density scales field, schema, section, group, action and page spacing. Icons, badges, embedded clear/remove targets, the topbar, breakpoints, typography, focus, strokes and width limits stay outside density. Single-line controls keep a `1.75rem` floor, sized around their text, icons and badges, and a `2.75rem` floor for outer controls, navigation, options and search on a coarse pointer. Embedded actions are inset without block margins, so they never make the row taller.
- Override shared foundations on `:root`, since derived roles resolve where they're declared; for local changes, override the consumed role or hook. Document new tokens and foundations in [Themes](docs/08-themes.md). Give every public token a root default and every optional foundation a fallback so components work without an app theme.

### Owning and composing styles

- Tailwind CSS, applied to semantic `fi-` hook classes with `@apply`, with child rules nested with `&`. Reuse Classic's hook name for an element Classic has, and name new hooks by the component and part they describe. Keep utilities out of React markup.
- `core/components.css` owns the cascade order: UI SDK behavior, then `filament.tokens`, `filament.base` and `filament.components`. Import a component's stylesheet there in `filament.components`; keep React entry points free of CSS imports.
- The Vite plugin compiles Filament's CSS separately from the app's, so app prefixes and compile-time theme settings don't affect it, but runtime foundation variables do ([Themes](docs/08-themes.md)). Don't import Tailwind Preflight or scan app markup from Filament's CSS.
- `core/reset.css` normalizes box sizing only inside component roots, including popups; add new standalone roots there. Reset a component's heading and paragraph margins in its own stylesheet. Only `core/base.css`, loaded by the panel theme, may reset the whole document.
- App themes and custom component CSS stay unlayered, so they override Filament without specificity escalation or `!important`.
- Use UI SDK's public state attributes for SDK components and semantic attributes for native controls. Order interaction rules hover, focus-visible, active, then disabled; invalid and selected combinations keep their own hover, focus and disabled treatments.

### Extending and reviewing the system

- Build a component from existing tokens and hooks. A new shared decision gets a token in `tokens.css`, and an alias in `utilities.css` only if `@apply` needs one. Check existing consumers when changing a shared role.
- Review a new component beside existing fields, buttons and surfaces in all three demos: light and dark, desktop and mobile, RTL, each applicable state (hover, keyboard focus, press, invalid, disabled, loading, selected, empty, open overlay), long labels and nested corners. Check it with a different accent, font and corner baseline too.
- `tests/token-policy.test.mjs` checks variable references, cycles, root defaults, the public token list and clamped density reads. Update its density map when a role starts or stops scaling. `tests/css-build.js` compiles both CSS entries with Tailwind and checks runtime overrides and density in a browser.
- Review colors, type, spacing, shape, elevation and motion in context. Check that shared decisions respond to theme overrides and that local constants really are local details. A valid utility or variable name doesn't tell you whether the role fits.
- Bring changes to the overall visual direction for review with rendered comparisons; don't hide a redesign inside a component or token cleanup.

## Tests

- Test names put code in backticks, with `()` for functions.
