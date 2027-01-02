---
title: Icons
---

## Introduction

Use the same icon name in your schema and in React. Filament includes [Heroicons](https://heroicons.com). Add `heroicon-` to the icon's name, for example `heroicon-trash`. After [setting up Filament](overview#introduction), you don't need to install an icon package or connect to an icon service.

```tsx
import { Button, Icon } from '@filament-hq/ui/react'

export function DownloadReport() {
    return (
        <Button render={<a href="/reports/download" />}>
            <Icon name="heroicon-arrow-down-tray" size="sm" className="fi-icon-before" />
            Download report
        </Button>
    )
}
```

`Icon` is decorative and hidden from screen readers. Give every control a meaningful label, including icon-only buttons. If you use the components outside a panel, [import the component styles](overview#importing-components-and-styles).

## Showing a standalone icon

Use `SchemaIcon` in a custom component to display a named icon without a button. It accepts the same [colors](colors) and sizes as a standalone icon in a schema:

```tsx
import { SchemaIcon } from '@filament-hq/ui/react'

export function VerificationStatus() {
    return (
        <SchemaIcon
            icon="heroicon-check-circle"
            color="success"
            size="lg"
            extraAttributes={{ 'aria-label': 'Verified account' }}
            tooltip="Email confirmed yesterday"
        />
    )
}
```

The tooltip appears on hover and keyboard focus. It names the image for screen readers unless `extraAttributes` supplies `aria-label` or `aria-labelledby`. Without a label or tooltip, the icon is decorative.

## Choosing a Heroicon

The icon's `size` selects both its display size and the matching solid artwork. `md` is the default. Schema buttons use `sm` icons beside a label, or `md` in `lg` and `xl` buttons, and an icon-only button passes its own size to the icon. When using `Button` and `Icon` directly, set the size on each component.

| Size | Default display size | Solid artwork |
| --- | --- | --- |
| `xs` | 12px | Micro (16px) |
| `sm` | 16px | Micro (16px) |
| `md` | 20px | Mini (20px) |
| `lg` | 24px | Solid (24px) |
| `xl` | 28px | Solid (24px) |
| `2xl` | 32px | Solid (24px) |

Use `heroicon-o-trash` for the 24px outline. To choose specific solid artwork regardless of display size, use `heroicon-c-trash` (micro), `heroicon-m-trash` (mini) or `heroicon-s-trash` (24px). If there's no micro version, Filament uses the mini version instead.

## Placing icons beside text

An icon at the edge of a `Button` or `Badge` reaches slightly into its padding, so it looks as far from the edge as the text on the other side. Add `fi-icon-before` to an icon before the text, or `fi-icon-after` to one after it, as in the [first example](#introduction). Schema components add these classes themselves.

## Using dynamic names

`hasIcon(name)` checks whether the name is registered without loading any artwork. For an unknown name, Filament warns during development. Icon-only schema buttons display their label while artwork loads or if it's unavailable. For your own controls, pass `fallback` to `Icon` to show text in those cases:

```tsx
import { Button, Icon } from '@filament-hq/ui/react'

export function OpenProject({ icon }: { icon: string }) {
    return (
        <Button aria-label="Open project" render={<a href="/project" />}>
            <Icon name={icon} size="sm" className="project-icon" fallback="Open project" />
        </Button>
    )
}
```

Filament includes its own controls' icons and any [bundled icons](#bundling-icons) in the initial bundle. For other icons, the browser loads a small group of icons from your application's assets the first time it renders one of them. All controls that need the same group share the download. For example, showing the same delete icon on 100 rows needs at most one request for artwork.

You can return an icon name from a callback or expression without listing it ahead of time. During server rendering, lazy icons show their fallback or reserve space until the browser loads the artwork after hydration. Deploy all the JavaScript chunks the [Vite plugin](overview#configuring-the-vite-plugin) builds, including when using an asset CDN.

## Adding SVG files

> [!WARNING]
> Use only trusted, reviewed sources for icons, including packages and Iconify collections. Filament inserts their SVG markup directly into the page without sanitizing it. Never point the plugin at user uploads. Pass names, not SVG, URLs or paths, to `Icon`.

Put `invoice.svg` in `resources/svg` under the Vite root and use `app-invoice`. Use lowercase letters and digits separated by single hyphens in filenames. Filament reads `.svg` files directly in the directory, not subdirectories. Include a `viewBox` and use `currentColor` to inherit the surrounding text color.

Keep the artwork self-contained. Filament gives each copy of an icon unique IDs and updates local references such as `url(#gradient)` and `href="#shape"`. Use inline SVG attributes for styles. The plugin rejects embedded `<style>` elements in files and icon sets because their selectors can break when IDs change or affect the rest of the page.

```svg
<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
    <path d="M5 3h14v18l-4-2-3 2-3-2-4 2zM8 8h8M8 12h5" />
</svg>
```

## Registering icon sets

In your Vite configuration, pass `icons` to `filament()`. Each key is a unique prefix starting with a lowercase letter and containing only lowercase letters and digits. Filament reserves the `heroicon` prefix. Values are SVG directory paths relative to the Vite root or Iconify JSON collections. For example, install `@iconify-json/lucide` as a development dependency and register it alongside your own brand icons:

```js
import filament from '@filament-hq/ui-vite-plugin'
import { icons as lucide } from '@iconify-json/lucide'

filament({
    path: '../filament/ui',
    icons: {
        lucide,
        brand: './resources/brand',
    },
})
```

Use `lucide-calendar` or `brand-logo` for `resources/brand/logo.svg`. Providing an `app` entry replaces the default `resources/svg` directory. Check the licenses of any icon sets you distribute.

Filament includes `fi-` icons for the rich editor. If you register a set with the `fi` prefix, its icons replace only the built-in icons with matching names.

### Shipping icons in a package

In a [Filament package](custom-components#shipping-components-in-a-package), include the icon directory in `files` and map its prefix to that directory in `filamentIcons` in `ui/package.json`:

```json
{
    "name": "@acme/filament-rating",
    "files": ["icons"],
    "filamentIcons": { "rating": "./icons" }
}
```

When the app lists your package in the plugin's `packages` option, `icons/star.svg` becomes `rating-star`.

## Replacing the default icons

Each icon that Filament draws by default has an alias, such as `modal.close-button`. Pass `iconAliases` to `filament()` to replace one with a built-in icon or an icon from a [registered set](#registering-icon-sets):

```js
import filament from '@filament-hq/ui-vite-plugin'
import { icons as lucide } from '@iconify-json/lucide'

filament({
    path: '../filament/ui',
    icons: { lucide },
    iconAliases: {
        'modal.close-button': 'heroicon-o-x-circle',
        'section.collapse-button': 'lucide-chevron-up',
    },
})
```

The build fails if neither Filament nor a package defines the alias, or if no registered set or Heroicon provides the icon name. `iconAliases` applies to every panel by default.

To draw a built-in icon in your own component, so that it follows the app's replacements, pass `Icon` its alias instead of a name:

```tsx
import { Icon } from '@filament-hq/ui/react'

export function CloseIcon() {
    return <Icon alias="modal.close-button" />
}
```

### Replacing icons for one panel

Pass `panelIconAliases` to `filament()`, keyed by panel ID. Filament ignores unknown panel IDs. Each panel uses its own replacements first, then `iconAliases`, then the default icons:

```ts
import filament from '@filament-hq/ui-vite-plugin'

filament({
    path: '../filament/ui',
    iconAliases: { 'modal.close-button': 'heroicon-o-x-circle' },
    panelIconAliases: {
        admin: { 'modal.close-button': 'heroicon-m-x-circle' },
    },
})
```

### Defining icon aliases in a package

A [Filament package](custom-components#shipping-components-in-a-package) gives apps a way to replace its icons by defining aliases and their default icons in `filamentIconAliases` in `ui/package.json`. Prefix each alias with your package's name:

```json
{
    "name": "@acme/filament-rating",
    "files": ["icons"],
    "filamentIcons": { "rating": "./icons" },
    "filamentIconAliases": { "rating::star": "rating-star" }
}
```

Declare the aliases in TypeScript, then pass them to `Icon`. Apps replace them with `iconAliases`, like Filament's own:

```tsx
import { Icon } from '@filament-hq/ui/react'

declare module '@filament-hq/ui/react' {
    interface IconAliases {
        'rating::star': true
    }
}

export function StarIcon() {
    return <Icon alias="rating::star" />
}
```

The build fails if an alias is already defined. Components in your app pass icon names to `Icon` directly.

### Available icon aliases

| Alias | Default icon | Icon of |
| --- | --- | --- |
| `actions::action-group` | `heroicon-m-ellipsis-vertical` | Trigger of an action group without its own icon |
| `actions::action-group.dropdown-indicator` | `heroicon-c-chevron-down` | Indicator on the trigger button of an action group's dropdown |
| `actions::action-group.submenu-indicator` | `heroicon-c-chevron-right` | Indicator on the trigger of a nested action group |
| `async-component.error` | `heroicon-m-exclamation-circle` | A component the browser couldn't display |
| `badge.delete-button` | `heroicon-c-x-mark` | Button to remove a badge, such as a chosen option of a multiple select |
| `forms::components.builder.actions.clone` | `heroicon-m-square-2-stack` | Button to clone a block, rule or group of rules |
| `forms::components.builder.actions.collapse` | `heroicon-m-chevron-up` | Button to collapse a block |
| `forms::components.builder.actions.delete` | `heroicon-m-trash` | Button to delete a block, rule or group of rules |
| `forms::components.builder.actions.edit` | `heroicon-m-pencil-square` | Button to edit a block |
| `forms::components.builder.actions.expand` | `heroicon-m-chevron-down` | Button to expand a block |
| `forms::components.builder.actions.move-down` | `heroicon-m-arrow-down` | Button to move a block down |
| `forms::components.builder.actions.move-up` | `heroicon-m-arrow-up` | Button to move a block up |
| `forms::components.builder.actions.reorder` | `heroicon-m-arrows-up-down` | Handle to reorder a block |
| `forms::components.checkbox-list.search-field` | `heroicon-m-magnifying-glass` | Search input in a checkbox list |
| `forms::components.date-time-picker.calendar` | `heroicon-m-calendar` | Button to open the calendar in a date or date-time picker |
| `forms::components.date-time-picker.clock` | `heroicon-m-clock` | Button to open the time controls in a time picker |
| `forms::components.date-time-picker.previous-month` | `heroicon-m-chevron-left` | Button to show the previous month in a date picker |
| `forms::components.date-time-picker.next-month` | `heroicon-m-chevron-right` | Button to show the next month in a date picker |
| `forms::components.date-time-picker.clear` | `heroicon-c-x-mark` | Button to clear a date or time picker |
| `forms::components.file-upload.actions.download` | `heroicon-o-arrow-down-tray` | Button to download a file in a file upload field |
| `forms::components.file-upload.actions.edit` | `heroicon-o-pencil-square` | Button to edit an image in a file upload field |
| `forms::components.file-upload.actions.open` | `heroicon-o-arrow-top-right-on-square` | Button to open a file in a file upload field |
| `forms::components.file-upload.actions.remove` | `heroicon-o-trash` | Button to remove a file from a file upload field |
| `forms::components.file-upload.actions.reorder` | `heroicon-o-arrows-up-down` | Button to reorder a file in a file upload field |
| `forms::components.file-upload.editor.actions.drag-crop` | `heroicon-o-scissors` | Button to drag the crop box in the image editor |
| `forms::components.file-upload.editor.actions.drag-move` | `heroicon-o-arrows-pointing-out` | Button to drag the image in the image editor |
| `forms::components.file-upload.editor.actions.flip-horizontal` | `heroicon-o-arrows-right-left` | Button to flip the image horizontally in the image editor |
| `forms::components.file-upload.editor.actions.flip-vertical` | `heroicon-o-arrows-up-down` | Button to flip the image vertically in the image editor |
| `forms::components.file-upload.editor.actions.move-down` | `heroicon-o-arrow-down-circle` | Button to move the image or crop box down in the image editor |
| `forms::components.file-upload.editor.actions.move-left` | `heroicon-o-arrow-left-circle` | Button to move the image or crop box left in the image editor |
| `forms::components.file-upload.editor.actions.move-right` | `heroicon-o-arrow-right-circle` | Button to move the image or crop box right in the image editor |
| `forms::components.file-upload.editor.actions.move-up` | `heroicon-o-arrow-up-circle` | Button to move the image or crop box up in the image editor |
| `forms::components.file-upload.editor.actions.precision` | `heroicon-o-chevron-down` | Button to show the precise values in the image editor |
| `forms::components.file-upload.editor.actions.reset` | `heroicon-o-arrow-path` | Button to reset the image editor |
| `forms::components.file-upload.editor.actions.rotate-left` | `heroicon-o-arrow-uturn-left` | Button to rotate the image left in the image editor |
| `forms::components.file-upload.editor.actions.rotate-right` | `heroicon-o-arrow-uturn-right` | Button to rotate the image right in the image editor |
| `forms::components.file-upload.editor.actions.zoom-in` | `heroicon-o-magnifying-glass-plus` | Button to zoom in in the image editor |
| `forms::components.file-upload.editor.actions.zoom-out` | `heroicon-o-magnifying-glass-minus` | Button to zoom out in the image editor |
| `forms::components.file-upload.file` | `heroicon-o-document-text` | A file without a preview in a file upload field |
| `forms::components.file-upload.placeholder` | `heroicon-o-arrow-up-tray` | Drop zone of an empty file upload field |
| `forms::components.file-upload.placeholder.avatar` | `heroicon-o-user` | Drop zone of an empty avatar file upload field |
| `forms::components.repeater.actions.clone` | `heroicon-m-document-duplicate` | Button to clone a repeater item |
| `forms::components.repeater.actions.delete` | `heroicon-m-trash` | Button to delete a repeater item |
| `forms::components.repeater.actions.move-down` | `heroicon-m-arrow-down` | Button to move a repeater item down |
| `forms::components.repeater.actions.move-up` | `heroicon-m-arrow-up` | Button to move a repeater item up |
| `forms::components.rich-editor.panels.custom-block.delete-button` | `heroicon-m-trash` | Delete a custom block |
| `forms::components.rich-editor.panels.custom-block.edit-button` | `heroicon-m-pencil-square` | Edit a custom block |
| `forms::components.rich-editor.panels.custom-block.move-down-button` | `heroicon-m-arrow-down` | Move a custom block down |
| `forms::components.rich-editor.panels.custom-block.move-up-button` | `heroicon-m-arrow-up` | Move a custom block up |
| `forms::components.rich-editor.panels.custom-blocks.clear-search` | `heroicon-m-x-mark` | Clear the block search |
| `forms::components.rich-editor.panels.custom-blocks.close-button` | `heroicon-m-x-mark` | Close the blocks panel |
| `forms::components.rich-editor.panels.custom-blocks.search` | `heroicon-m-magnifying-glass` | Search for blocks |
| `forms::components.rich-editor.panels.merge-tags.close-button` | `heroicon-m-x-mark` | Close the merge tags panel |
| `forms::components.rich-editor.toolbar.align-center` | `fi-o-align-center` | Rich editor `alignCenter` tool |
| `forms::components.rich-editor.toolbar.align-end` | `fi-o-align-end` | Rich editor `alignEnd` tool |
| `forms::components.rich-editor.toolbar.align-justify` | `fi-o-align-justify` | Rich editor `alignJustify` tool |
| `forms::components.rich-editor.toolbar.align-start` | `fi-o-align-start` | Rich editor `alignStart` tool |
| `forms::components.rich-editor.toolbar.attach-files` | `heroicon-m-paper-clip` | Rich editor `attachFiles` tool |
| `forms::components.rich-editor.toolbar.blockquote` | `heroicon-m-chat-bubble-bottom-center-text` | Rich editor `blockquote` tool |
| `forms::components.rich-editor.toolbar.bold` | `heroicon-m-bold` | Rich editor `bold` tool |
| `forms::components.rich-editor.toolbar.bullet-list` | `heroicon-m-list-bullet` | Rich editor `bulletList` tool |
| `forms::components.rich-editor.toolbar.clear-formatting` | `fi-o-clear-formatting` | Rich editor `clearFormatting` tool |
| `forms::components.rich-editor.toolbar.code` | `fi-o-code` | Rich editor `code` tool |
| `forms::components.rich-editor.toolbar.code-block` | `fi-o-code-block` | Rich editor `codeBlock` tool |
| `forms::components.rich-editor.toolbar.custom-blocks` | `heroicon-m-squares-plus` | Rich editor `customBlocks` tool |
| `forms::components.rich-editor.toolbar.details` | `fi-o-details` | Rich editor `details` tool |
| `forms::components.rich-editor.toolbar.edit-image` | `heroicon-m-pencil-square` | Edit an image |
| `forms::components.rich-editor.toolbar.grid` | `fi-o-columns` | Rich editor `grid` tool |
| `forms::components.rich-editor.toolbar.grid-add-column-after` | `fi-o-table-add-column-after` | Rich editor `gridAddColumnAfter` tool |
| `forms::components.rich-editor.toolbar.grid-add-column-before` | `fi-o-table-add-column-before` | Rich editor `gridAddColumnBefore` tool |
| `forms::components.rich-editor.toolbar.grid-delete` | `fi-o-columns-delete` | Rich editor `gridDelete` tool |
| `forms::components.rich-editor.toolbar.grid-delete-column` | `fi-o-table-delete-column` | Rich editor `gridDeleteColumn` tool |
| `forms::components.rich-editor.toolbar.h1` | `fi-o-h1` | Rich editor `h1` tool |
| `forms::components.rich-editor.toolbar.h2` | `fi-o-h2` | Rich editor `h2` tool |
| `forms::components.rich-editor.toolbar.h3` | `fi-o-h3` | Rich editor `h3` tool |
| `forms::components.rich-editor.toolbar.h4` | `fi-o-h4` | Rich editor `h4` tool |
| `forms::components.rich-editor.toolbar.h5` | `fi-o-h5` | Rich editor `h5` tool |
| `forms::components.rich-editor.toolbar.h6` | `fi-o-h6` | Rich editor `h6` tool |
| `forms::components.rich-editor.toolbar.highlight` | `fi-o-highlight` | Rich editor `highlight` tool |
| `forms::components.rich-editor.toolbar.horizontal-rule` | `heroicon-m-minus` | Rich editor `horizontalRule` tool |
| `forms::components.rich-editor.toolbar.italic` | `heroicon-m-italic` | Rich editor `italic` tool |
| `forms::components.rich-editor.toolbar.lead` | `fi-o-lead` | Rich editor `lead` tool |
| `forms::components.rich-editor.toolbar.link` | `heroicon-m-link` | Rich editor `link` tool |
| `forms::components.rich-editor.toolbar.merge-tags` | `fi-o-merge-tag` | Rich editor `mergeTags` tool |
| `forms::components.rich-editor.toolbar.ordered-list` | `heroicon-m-numbered-list` | Rich editor `orderedList` tool |
| `forms::components.rich-editor.toolbar.paragraph` | `fi-o-paragraph` | Rich editor `paragraph` tool |
| `forms::components.rich-editor.toolbar.redo` | `heroicon-m-arrow-uturn-right` | Rich editor `redo` tool |
| `forms::components.rich-editor.toolbar.replace-image` | `heroicon-m-photo` | Replace an image |
| `forms::components.rich-editor.toolbar.small` | `fi-o-small` | Rich editor `small` tool |
| `forms::components.rich-editor.toolbar.strike` | `heroicon-m-strikethrough` | Rich editor `strike` tool |
| `forms::components.rich-editor.toolbar.subscript` | `fi-o-subscript` | Rich editor `subscript` tool |
| `forms::components.rich-editor.toolbar.superscript` | `fi-o-superscript` | Rich editor `superscript` tool |
| `forms::components.rich-editor.toolbar.table` | `fi-o-table` | Rich editor `table` tool |
| `forms::components.rich-editor.toolbar.table-add-column-after` | `fi-o-table-add-column-after` | Rich editor `tableAddColumnAfter` tool |
| `forms::components.rich-editor.toolbar.table-add-column-before` | `fi-o-table-add-column-before` | Rich editor `tableAddColumnBefore` tool |
| `forms::components.rich-editor.toolbar.table-add-row-after` | `fi-o-table-add-row-after` | Rich editor `tableAddRowAfter` tool |
| `forms::components.rich-editor.toolbar.table-add-row-before` | `fi-o-table-add-row-before` | Rich editor `tableAddRowBefore` tool |
| `forms::components.rich-editor.toolbar.table-delete` | `fi-o-table-delete` | Rich editor `tableDelete` tool |
| `forms::components.rich-editor.toolbar.table-delete-column` | `fi-o-table-delete-column` | Rich editor `tableDeleteColumn` tool |
| `forms::components.rich-editor.toolbar.table-delete-row` | `fi-o-table-delete-row` | Rich editor `tableDeleteRow` tool |
| `forms::components.rich-editor.toolbar.table-merge-cells` | `fi-o-table-merge-cells` | Rich editor `tableMergeCells` tool |
| `forms::components.rich-editor.toolbar.table-split-cell` | `fi-o-table-split-cell` | Rich editor `tableSplitCell` tool |
| `forms::components.rich-editor.toolbar.table-toggle-header-cell` | `fi-o-table-toggle-header-cell` | Rich editor `tableToggleHeaderCell` tool |
| `forms::components.rich-editor.toolbar.table-toggle-header-row` | `fi-o-table-toggle-header-row` | Rich editor `tableToggleHeaderRow` tool |
| `forms::components.rich-editor.toolbar.text-color` | `heroicon-m-swatch` | Rich editor `textColor` tool |
| `forms::components.rich-editor.toolbar.underline` | `heroicon-m-underline` | Rich editor `underline` tool |
| `forms::components.rich-editor.toolbar.undo` | `heroicon-m-arrow-uturn-left` | Rich editor `undo` tool |
| `forms::components.select.actions.clear` | `heroicon-c-x-mark` | Button to clear a select |
| `forms::components.select.actions.create-option` | `heroicon-m-plus` | Button to create an option |
| `forms::components.select.actions.edit-option` | `heroicon-m-pencil-square` | Button to edit the selected option |
| `forms::components.text-input.actions.copy` | `heroicon-c-clipboard-document-list` | Button to copy the value of a text input |
| `forms::components.text-input.actions.decrement` | `heroicon-c-minus` | Button to decrease the value of a numeric text input |
| `forms::components.text-input.actions.hide-password` | `heroicon-c-eye-slash` | Button to hide the password in a text input |
| `forms::components.text-input.actions.increment` | `heroicon-c-plus` | Button to increase the value of a numeric text input |
| `forms::components.text-input.actions.show-password` | `heroicon-c-eye` | Button to show the password in a text input |
| `forms::components.toggle-buttons.boolean.false` | `heroicon-m-x-mark` | False option of boolean toggle buttons |
| `forms::components.toggle-buttons.boolean.true` | `heroicon-m-check` | True option of boolean toggle buttons |
| `forms::review` | `heroicon-o-arrows-right-left` | Heading when reviewing changes to a form |
| `infolists::components.icon-entry.false` | `heroicon-o-x-circle` | False value in a boolean icon entry |
| `infolists::components.icon-entry.true` | `heroicon-o-check-circle` | True value in a boolean icon entry |
| `lazy-loaded-state.error` | `heroicon-m-exclamation-circle` | An entry whose value failed to load |
| `modal.close-button` | `heroicon-m-x-mark` | Button to close a modal |
| `pagination.next-button` | `heroicon-m-chevron-right` | Button to go to the next page |
| `pagination.previous-button` | `heroicon-m-chevron-left` | Button to go to the previous page |
| `panels::sidebar.collapse-button` | `heroicon-o-chevron-left` | Button to collapse the sidebar on desktop |
| `panels::sidebar.collapse-button.rtl` | `heroicon-o-chevron-right` | Button to collapse the sidebar in right-to-left layouts |
| `panels::sidebar.expand-button` | `heroicon-o-chevron-right` | Button to expand the sidebar on desktop |
| `panels::sidebar.expand-button.rtl` | `heroicon-o-chevron-left` | Button to expand the sidebar in right-to-left layouts |
| `panels::sidebar.group.collapse-button` | `heroicon-m-chevron-up` | Button to toggle a sidebar group |
| `panels::tenant-menu.toggle-button` | `heroicon-m-chevron-down` | Button to open the tenant menu |
| `panels::topbar.close-sidebar-button` | `heroicon-o-x-mark` | Button to close the navigation drawer |
| `panels::topbar.group.toggle-button` | `heroicon-m-chevron-down` | Button to open a navigation group in the topbar |
| `panels::topbar.open-sidebar-button` | `heroicon-o-bars-3` | Button to open the navigation drawer |
| `query-builder::add-rule-action` | `heroicon-m-plus` | Button to add a rule |
| `query-builder::constraints.boolean` | `heroicon-m-check-circle` | Boolean constraint in the query builder |
| `query-builder::constraints.date` | `heroicon-m-calendar` | Date constraint in the query builder |
| `query-builder::constraints.number` | `heroicon-m-variable` | Number constraint in the query builder |
| `query-builder::constraints.text` | `heroicon-m-language` | Text constraint in the query builder |
| `query-builder::or-group.add-group-action` | `heroicon-m-rectangle-stack` | Button to add a group of rules |
| `schema::components.callout.danger` | `heroicon-o-x-circle` | Danger callout |
| `schema::components.callout.info` | `heroicon-o-information-circle` | Info callout |
| `schema::components.callout.success` | `heroicon-o-check-circle` | Success callout |
| `schema::components.callout.warning` | `heroicon-o-exclamation-circle` | Warning callout |
| `section.collapse-button` | `heroicon-m-chevron-down` | Button to collapse a section |
| `tables::actions.column-manager` | `heroicon-m-view-columns` | Button to manage table columns |
| `tables::actions.disable-reordering` | `heroicon-m-check` | Button to finish reordering records |
| `tables::actions.enable-reordering` | `heroicon-m-arrows-up-down` | Button to reorder records |
| `tables::actions.filter` | `heroicon-m-funnel` | Button to open table filters |
| `tables::actions.group` | `heroicon-m-rectangle-stack` | Button to open grouping settings |
| `tables::column-manager.move-down` | `heroicon-m-chevron-down` | Button to move a column down |
| `tables::column-manager.move-up` | `heroicon-m-chevron-up` | Button to move a column up |
| `tables::columns.icon-column.false` | `heroicon-o-x-circle` | False value in a boolean icon column |
| `tables::columns.icon-column.true` | `heroicon-o-check-circle` | True value in a boolean icon column |
| `tables::empty-state` | `heroicon-o-inbox` | Empty table |
| `tables::grouping.collapse-button` | `heroicon-m-chevron-up` | Button to toggle a group of rows |
| `tables::header-cell.sort-asc-button` | `heroicon-m-chevron-up` | Table column sorted in ascending order |
| `tables::header-cell.sort-button` | `heroicon-m-chevron-down` | Sortable table column with no active sort |
| `tables::header-cell.sort-desc-button` | `heroicon-m-chevron-down` | Table column sorted in descending order |
| `tables::reorder.handle` | `heroicon-m-bars-2` | Handle to drag a table column or record |

## Bundling icons

The initial bundle includes each alias's application-wide replacement or default, plus all panel replacements. Other icons load the first time the browser renders one. Pass `bundledIcons` to `filament()` to include more icons in the initial bundle, such as navigation icons that every page shows:

```js
import filament from '@filament-hq/ui-vite-plugin'
import { icons as lucide } from '@iconify-json/lucide'

filament({
    path: '../filament/ui',
    icons: { lucide },
    bundledIcons: ['heroicon-o-home', 'lucide-chevron-up'],
})
```

Each must be a built-in icon or an icon from a registered set, or the build fails. A Heroicon name without a variant, such as `heroicon-home`, bundles its micro, mini and 24px solid artwork, which `Icon` chooses between by size.
