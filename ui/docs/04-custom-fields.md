---
title: Custom fields
---

## Introduction

A custom field binds to its form with `useField()`, as Filament's own fields do. Its props extend `FieldProps` with the settings its backend sends. For example, the `rating` field in [Laravel PHP](../../laravel-php/docs/04-forms/06-custom-fields.md#building-a-custom-field), [Laravel Rust](../../laravel-rust/docs/04-forms/06-custom-fields.md) and [Laravel Go](../../laravel-go/docs/04-forms/06-custom-fields.md) sends `stars` and expects an integer from 1 to that number.

## Binding a field to its state

Save the field's React component in `resources/js/rating.tsx`:

```tsx
import { type ComponentRenderer, type FieldProps, FieldWrapper, useField, withInputAttributes } from '@filament-hq/ui/react'
import type { ReactNode } from 'react'

export interface RatingFieldProps extends FieldProps {
    stars: number
}

export const rating: ComponentRenderer<RatingFieldProps> = (props, { slots }) => (
    <RatingField {...props} slots={slots} />
)

export function RatingField({ stars, ...props }: RatingFieldProps & { slots: Record<string, ReactNode> }) {
    const field = useField(props)
    const selectedRating = typeof field.value === 'number' ? field.value : 0
    const focusStar = selectedRating >= 1 && selectedRating <= stars ? selectedRating : 1
    const choose = props.live?.onBlur ? field.setValue : field.commit

    // Each radio carries the description, since a fieldset can't take focus.
    const describedBy = [
        props.helperText && field.descriptionId,
        field.error && field.errorId,
    ]
        .filter(Boolean)
        .join(' ')

    return (
        <FieldWrapper {...props} field={field} group>
            <div {...withInputAttributes(props.extraAttributes, {})} onBlur={(event) => {
                if (!event.currentTarget.contains(event.relatedTarget)) field.blurred()
            }}>
                {Array.from({ length: stars }, (_, index) => index + 1).map(
                    (star) => (
                        <label key={star}>
                            <input
                                {...withInputAttributes(props.extraInputAttributes, {
                                    id: star === focusStar ? field.id : undefined,
                                    'aria-describedby': describedBy || undefined,
                                })}
                                type="radio"
                                name={props.name}
                                value={star}
                                checked={star === selectedRating}
                                onChange={() => choose(star)}
                                aria-label={`${star} of ${stars} stars`}
                                aria-invalid={field.error ? true : undefined}
                            />
                            ★
                        </label>
                    ),
                )}
            </div>
        </FieldWrapper>
    )
}
```

Register it in `resources/js/app.tsx`, in the `components` option of [`createPageResolver()`](custom-components#introduction):

```tsx
import { rating } from './rating'

const components = { rating }
```

`useField()` returns:

- `value`, the field's value at its state path, or `null`.
- `disabled`, whether the field or its enclosing fieldset is disabled, and `modalPending`, whether the enclosing modal is busy. Use both to lock controls that a disabled fieldset doesn't affect, such as editable content.
- `hasMethods`, whether a methods URL or transport is available for component requests.
- `error`, its validation message, if any, or a list of messages for a field that shows every failing rule's message. `FieldWrapper` renders either.
- `id`, `descriptionId` and `errorId`, unique IDs for the control, its helper text and its error.
- `setValue()`, `commit()` and `blurred()`, which [send changes to the server](#sending-changes-to-the-server).

`FieldWrapper` renders the label, required mark, helper text and error around your control. Pass it the field's props, the renderer's [slots](custom-components#rendering-named-slots) and the result of `useField()`. Give `field.id` to the control that should receive autofocus.

If you load the control after its wrapper mounts, call `useFieldAutofocus(props.autofocus, field.id)` from `@filament-hq/ui/react` inside the lazy component. It leaves focus alone if the user has already moved to another control.

For a group of controls, such as these radios, pass `group`. The wrapper becomes a `fieldset` named by the label. Put `aria-invalid` and `aria-describedby` on each control, so screen readers announce the error and the form can focus the first invalid field after a failed submit.

Groups announce the required mark by default. For a single control that can't expose its own required state, pass `announceRequired` to `FieldWrapper`.

JSON numbers arrive as JavaScript numbers. Send IDs outside the safe integer range (±9,007,199,254,740,991) as strings.

### Preserving formatted text

Keep the user's text in `field.value`. The server strips characters and trims whitespace before validation when the field requests it.

If you replace `text-input`, check `hasStateCleanup` before converting numeric text or limiting the length of an edit. When it's set, leave both to the server. A numeric input with a `mask` also keeps its text for the server to convert. Always leave digit limits on numeric and integer inputs to the server.

For other text, count Unicode code points with `[...value].length`. HTML `maxlength` and `minlength` count UTF-16 units, so an emoji such as `🙂` would count twice.

### Masking text

Pass the backend's `mask` prop to `TextInput` to format the text as the user types. `value` and `onValueChange` hold the formatted text, the caret follows the characters the user types, and an input method's text is formatted when it's committed.

### Registering dynamic masks

Register dynamic masks in your app's entry point before rendering the first form, using the same names as the backend. Each mask receives what the user has typed and the mask's `arguments`, and returns the pattern to apply:

```ts
import { registerMasks } from '@filament-hq/ui/react'

registerMasks({
    cardNumber: (input) =>
        input.startsWith('34') || input.startsWith('37') ? '9999 999999 99999' : '9999 9999 9999 9999',
})
```

Return an empty pattern to accept any text. A field whose mask isn't registered accepts any text too. Filament registers `money` itself, and registering that name replaces it.

### Applying extra input attributes

`FieldProps` carries the attributes the backend sets with `extraInputAttributes()`. Pass them with your input's own props to `withInputAttributes()`. Your props win, classes and `aria-describedby` IDs combine, and event handler attributes are dropped:

```tsx
import { type ComponentRenderer, type FieldProps, FieldWrapper, InputWrapper, useField, withInputAttributes } from '@filament-hq/ui/react'
import { Input } from '@ui-sdk/react/input'
import type { ReactNode } from 'react'

export const code: ComponentRenderer<FieldProps> = (props, { slots }) => (
    <CodeField {...props} slots={slots} />
)

function CodeField(props: FieldProps & { slots: Record<string, ReactNode> }) {
    const field = useField(props)

    return (
        <FieldWrapper {...props} field={field}>
            <InputWrapper>
                <Input
                    {...withInputAttributes(props.extraInputAttributes, {
                        id: field.id,
                        className: 'fi-input',
                        required: props.required,
                        disabled: props.disabled,
                        value: typeof field.value === 'string' ? field.value : '',
                        onValueChange: field.setValue,
                        onBlur: field.blurred,
                    })}
                />
            </InputWrapper>
        </FieldWrapper>
    )
}
```

UI SDK's `Input` connects to the wrapper's label, helper text and validation messages automatically.

### Replacing the field wrapper

Register your renderer under the component's existing type in `createPageResolver()` to replace its markup. You may use `FieldWrapper` with a different control, or render the label, slots, helper text and validation errors yourself.

This replaces every instance of the type, including its [value conversion](#converting-values-when-props-change) and [cloning behavior](#controlling-repeater-cloning). Implement the behaviors you need, or register a separate type for a one-off variation.

Pass all the field props to `useField()` so `field.id` respects the configured ID, including inside repeated items. Associate the label with that ID. Give helper text `field.descriptionId` and errors `field.errorId`, and reference only the IDs you render. Keep nested controls outside the label and description.

### Copying a value

`useClipboard()` copies text and shows a confirmation for two seconds. If copying fails, the message stays visible so the user can copy the text manually or try again.

Call `copy()` from the click handler, and render `feedback` in a status region that's mounted from the start:

```tsx
import { Button, useClipboard } from '@filament-hq/ui/react'

export function CopyReference({ reference }: { reference: string }) {
    const clipboard = useClipboard({ copyMessage: 'Reference copied' })

    return (
        <>
            <Button disabled={clipboard.pending} onClick={() => clipboard.copy(reference)}>
                Copy reference
            </Button>
            <span role="status" aria-atomic="true">{clipboard.feedback}</span>
        </>
    )
}
```

Copying needs HTTPS. Only copy text the user can already see.

## Reusing a date or time picker

If your field sends `DateTimePickerFieldProps` or `DateRangePickerFieldProps`, [reuse the built-in renderer](custom-components#reusing-a-built-in-renderer):

```tsx
import { builtInRenderers } from '@filament-hq/ui/react'

export const appointment = builtInRenderers['date-time-picker']
export const reportingPeriod = builtInRenderers['date-range-picker']
```

Use `null` for an empty field. A date uses `2026-10-14`, a time uses `09:30` or `09:30:00`, and a date-time joins them with `T`. If a stored date-time falls in the second occurrence of a repeated hour, append its offset, as in `2026-11-01T01:30-05:00`. A range uses `{ start: '2026-10-26', end: '2026-11-03' }`.

For the JavaScript picker, send the current value as `displayValue` and its formatted label as `displayText`. Provide a `format` method that takes `{ value }` and returns the new label after an edit. Validate the value on submission, including both endpoints and any disabled days between them.

## Reusing the rich editor

Render `builtInRenderers['rich-editor']` with `RichEditorFieldProps` and the renderer's context. In addition to `FieldProps`, supply:

- `placeholder` and `loadingPlaceholder` for the empty editor and its loading message. Use `null` for no placeholder.
- `linkProtocols`, the allowed URL schemes, such as `['https', 'mailto']`.
- `minHeight` and `maxHeight` as CSS lengths or `null`, and `stickyToolbar` as a boolean.
- `toolbarButtons`, an array of button groups, such as `[['bold', 'italic'], ['undo', 'redo']]`.
- `floatingToolbars`, an ordered array of `{ node, buttons }` objects, such as `[{ node: 'paragraph', buttons: ['bold', 'link'] }]`. Use `[]` for no floating toolbars.
- `textColors`, a map of preset names to `{ color, darkColor }` pairs.

Pass `null` or `{ document: JSON.stringify(content) }` as the field value, where `content` is a TipTap document normalized by the backend's renderer. The form submits HTML or a decoded document according to the field's storage setting.

To enable **Link**, register a `link` modal on the field and provide a methods URL or transport. The modal receives `url` and `shouldOpenInNewTab` and returns `{ url: string | null, shouldOpenInNewTab: boolean }` to [the `succeeded` callback](actions-and-modals#opening-a-modal-from-a-custom-component) after validation. A `null` URL removes the link.

The `grid` modal returns `{ columns: number[], fromBreakpoint: string }`, where each number is a column span. The `textColor` modal receives and returns `{ color: string | null }`, where `null` removes the color.

For images, supply `fileAttachments` with the [upload policy](uploads)'s `acceptedFileTypes`, `minSize`, `maxSize`, `direct` and `chunkSize`, plus `enabled`, `resizableImages` and `uploadingFileMessage`. Uploads require the page's methods URL.

The `attachFiles` toolbar button opens the picker. Selecting an image offers **Replace image** through the same picker and **Edit image** through the `attachFiles` modal. Pressing **F2** on a selected image opens the modal even without a toolbar button.

The modal receives `{ alt: string }` and returns `{ alt: string | null }`. When `resizableImages` is enabled, the modal also receives and returns `width: number | null`. Return `null` to restore the original size.

Place an `image` node inside a paragraph or other inline content with `attrs: { id: string, alt: string, width?: number }`. Alternative text can contain up to 1,000 characters. The width is an integer from 1 to 10,000 pixels.

The `image` node is reserved. Use the upload policy to resolve image URLs instead of replacing the TipTap extension or storing a `src` attribute.

Modal drafts can preview and edit existing images only. When uploads are disabled, supply `fileAttachments.previews` with authorized URLs keyed by existing ID to avoid calling the upload endpoint. Keep the built-in renderer's `canCloneValue` when wrapping it so a repeater item can't copy another item's temporary upload.

To display stored content in a custom component, use the backend's renderer and [sanitize the resulting HTML](custom-components#rendering-formatted-content) with `richContent: true`. To keep a registered block's CSS classes and data attributes, use `applicationHtml: true` on the renderer's output instead. Never pass stored HTML directly to this option.

### Registering custom blocks

Supply `customBlocks` as an array of groups with a `label` and a `blocks` array. Use an empty label for ungrouped blocks. Each block has a stable `id`, a `label`, an `icon` name or `null`, and optionally an `action` naming a modal on the field.

Add `customBlocks` to `toolbarButtons`. Set `activePanel: 'customBlocks'` to start with the panel open. `customBlocksGrid`, `searchableCustomBlocks`, `stickyPanels` and `minimalCustomBlockControls` default to `false`.

The modal receives `{ mode: 'insert' | 'edit', config }` and returns the validated configuration object. Set `confirmationOnly: true` for a dialog that confirms insertion without offering an edit button. Without an action, the editor inserts the block immediately. Store only `{ type: 'customBlock', attrs: { id, config } }` in the document.

Implement `getCustomBlockPreviewsForJs` as a read method. It receives `customBlocks`, a list of up to 100 `{ key, id, config }` objects. Return `{ key, label, preview, shouldApplyProseStylingToPreview }` for each available block, keeping the numeric key from the request. Use `null` for a label-only preview.

Treat `config` as untrusted input. Only return preview HTML from a registered application renderer that escapes user values and checks access to any records it loads. Use `sanitizeRichContent(preview, { applicationHtml: true, links: false })` to keep the block's CSS classes without interactive links in the editor.

### Registering merge tags

Supply `mergeTags` as an ordered array of `{ id, label }` strings and `noMergeTagSearchResultsMessage` as text or `{ html, plain }`. Users can type `{{` to search by ID or label. Add `mergeTags` to `toolbarButtons` to offer a panel as well, and set `activePanel: 'mergeTags'` to open it by default.

Store only `{ type: 'mergeTag', attrs: { id } }` in the document. Supply replacement values to the backend renderer, not the editor.

### Registering mentions

Supply `mentions` as an array of providers. Give each provider a unique `triggerCharacter`, an ordered `items` array of `{ id, label }` strings, and an `isSearchable` boolean. Merge tags reserve `{{` when enabled. Supply `noOptionsMessage`, `noSearchResultsMessage`, `searchPrompt` and `searchingMessage` in the user's language. Use `extraAttributes` to style the provider's mentions.

The editor filters local labels as the user types. With `isSearchable: true`, implement the `getMentionSearchResultsForJs` read method. It receives `{ triggerCharacter, search }` and returns an ordered array of `{ id, label }` objects.

For remote providers and IDs missing from `items`, implement `getMentionLabelsForJs`. Set `hasDynamicLabels: true` to look up current labels even for local suggestions. The method receives `mentions`, a list of up to 100 distinct `{ triggerCharacter, id }` pairs. Return labels keyed by trigger and then by ID, such as `{ '@': { '01': 'Ana' } }`.

Check access in both methods and keep IDs as strings. Store only `{ type: 'mention', attrs: { id, char } }`, where `char` is the exact trigger. Unavailable mentions display the trigger and ID without a link.

### Registering rich editor tools

Register tools in your app's entry point before rendering the first editor. Use the same name as the backend tool. `run()` receives the TipTap editor and, for a tool with an action, the validated dialog result:

```ts
import { registerRichEditorTools } from '@filament-hq/ui/react'

registerRichEditorTools({
    title: {
        run: (editor) => editor.chain().focus().toggleHeading({ level: 2 }).run(),
    },
    citation: {
        run(editor, result) {
            if (result && typeof result === 'object' && 'author' in result && typeof result.author === 'string') {
                editor.chain().focus().insertContent({ type: 'text', text: `(${result.author})` }).run()
            }
        },
    },
})
```

Use `arguments(editor)` to supply initial dialog values, `isActive(editor)` to indicate the current formatting and `isDisabled(editor)` to prevent a command. The field restores the selection before calling `run()`. Pass user input as text instead of an HTML string.

### Registering rich editor extensions

Use `registerRichEditorExtensions()` to make a TipTap extension available to plugins. Each field loads the registered names in its `extensions` prop. Register a matching server extension to import and render the same content:

```ts
import { registerRichEditorExtensions, registerRichEditorTools } from '@filament-hq/ui/react'
import { Mark } from '@tiptap/core'

registerRichEditorExtensions({
    keyboard: Mark.create({
        name: 'keyboard',
        parseHTML: () => [{ tag: 'kbd' }],
        renderHTML: () => ['kbd', 0],
        addKeyboardShortcuts() {
            return { 'Mod-Shift-k': () => this.editor.commands.toggleMark('keyboard') }
        },
    }),
})

registerRichEditorTools({
    keyboard: {
        run: (editor) => editor.chain().focus().toggleMark('keyboard').run(),
    },
})
```

Use the [same TipTap packages](overview#installing-the-frontend) as the editor. Validate stored attributes before writing them to the DOM. Send only registration names in field settings, never executable code.

## Reusing a select

If your custom field sends `SelectFieldProps`, [reuse the select renderer](custom-components#reusing-a-built-in-renderer). It binds the selection to the form, calls the field's `search` or `optionsPage` method for remote options and displays its create and edit actions:

```tsx
import { builtInRenderers } from '@filament-hq/ui/react'

export const reviewer = builtInRenderers.select
```

The renderer converts between a single key and a list of keys when `multiple` changes. Rendering `SelectField` directly handles the control and its actions, but doesn't register that conversion.

For a standalone control, use `Select` with `value` and `onValueChange`, or `defaultValue`. A plain single select is native by default. Set `native={false}` to use the JavaScript control, or use `searchable`, `multiple`, HTML labels or an `options` callback. `loadingPlaceholder` replaces the chosen option or placeholder while the control loads. `searchingMessage` applies while options load during browsing or searching.

Pass the backend's option `label` and selected `optionLabels` through unchanged. Filament renders strings literally, sanitizes HTML without interactive links, and uses the accompanying plain text for filtering and accessible names. Keep both search results and selected labels restricted to records the user may see.

An option's `description` appears below its label in the JavaScript control. Supplying a description enables that control automatically. The selected value still displays only the label.

### Selecting records from a table in a modal

Use `builtInRenderers.modalTableSelect` with `ModalTableSelectFieldProps`. Provide both `selectAction` and `modal` to let users open the picker. Omit `selectAction.trigger` to switch from a link to an icon button when a single choice is filled.

Opening the modal calls `getRecords` with `{ initialize: true }`. Return the table props with `selectable: true` on eligible rows, `selected: true` on chosen rows and `selectedOptions` for the entire selection, including choices on other pages. For a nonempty selection, include `recordSelection: { token, count, all: false, excluded: 0 }`.

The table sends the token as `selection` on subsequent reads and sends an array of keys as `select` or `deselect` to update the draft. On `{ confirm: true }`, recheck the selection and return `{ selectedOptions }` with the same keys and up-to-date labels. The renderer commits a single key or `null`, or a list of keys for `multiple`. Canceling discards the draft.

### Paginating options

For a custom schema field, set `searchesServer` and `searchesPages` to `true`. Its `optionsPage` method receives `{ search, page }` and returns `{ options, hasMore }`. Opening the list or clearing the search requests page `1` with `search: null`.

For a standalone `Select`, pass an `options` callback. Return `{ options, hasMore: true }` to load another page as users scroll or press the arrow keys. Return `{ options, hasMore: false }` on the last page. A plain array supplies a single list. Filament limits that list to `optionsLimit` only when `searchable` is enabled.

Add `searchable` to let users narrow the list. The callback receives `null` when browsing and the search text when filtering. To show a search prompt until the user types, return an empty list for `null`. This example accepts both browsing and searching:

```tsx
import { Select, type SelectOptionPage } from '@filament-hq/ui/react'
import { useCallback } from 'react'

export function ProjectPicker({ csrfToken }: { csrfToken: string }) {
    const options = useCallback(async (search: string | null, page: number, signal: AbortSignal): Promise<SelectOptionPage> => {
        const response = await fetch('/projects/search', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                Accept: 'application/json',
            },
            body: JSON.stringify({ search, page }),
            signal,
        })

        if (!response.ok) throw new Error('Could not load projects.')

        return response.json()
    }, [csrfToken])

    return (
        <Select
            name="project_id"
            label="Project"
            optionsLimit={20}
            searchable
            options={options}
        />
    )
}
```

Changing the `options` callback restarts the list on page one. Use `useCallback()` to keep loaded pages across unrelated renders.

Set the page size on the server to match `optionsLimit` (`50` by default). A group can span pages, so count individual options rather than groups.

## Reusing a radio group

Use `builtInRenderers.radio` for a field that sends `RadioFieldProps`. Pass a flat list of `options` and a `descriptions` object keyed by option value. When `descriptions` is empty, each option's `description` appears below its label. The field holds a string or `null`.

For example, to show an existing radio field as cards in your own schema:

```tsx
import { builtInRenderers, type ComponentRenderer, type RadioFieldProps } from '@filament-hq/ui/react'

export const plans: ComponentRenderer<RadioFieldProps> = (props, context) => (
    builtInRenderers.radio({ ...props, cards: true }, context)
)
```

The [conflict review modal](#reviewing-concurrent-edits) uses the registered `radio` renderer too. If you replace it, keep each option's description visible and bind the choice with `useField()`. The review stores choices separately from the draft.

## Previewing builder blocks

When you enable block previews, [register a component](custom-components#introduction) under the name you give the block's `preview()` method. For example, `preview('heading')` passes the block's field values as props to the `heading` renderer:

```tsx
import { registerComponents } from '@filament-hq/ui/react'

registerComponents({
    heading: ({ text }: { text: string | null }) => (
        <h2>{text || 'Untitled'}</h2>
    ),
})
```

React escapes the text in this example. Sanitize untrusted HTML before rendering it as markup.

Clicking a preview opens the block's Edit action. Enable interactive previews on the builder to let users follow links or press buttons inside the preview instead. Blocks without a preview show their fields inline.

### Reusing the builder renderer

Use `builtInRenderers.builder` with `BuilderFieldProps` and `builder-item` children with `BuilderItemProps`. Set `itemIdentity: 'type'` on the field. Filament reserves `type` for block types, which can repeat. Choose a different selector for record identities.

Each block has its own key, even when several blocks share a `type`. For example, the `text` prop above comes from `body.first.data.text`, and `body.first.type` holds the block type. Nested field paths stay relative to `data`, with dots between segments.

The `blocks` prop lists the types available to add. The picker passes the selected name as `block` to the `addButton` or `addBetweenButton` action. Actions targeting an existing item send its type as `identity`. When inserting between items, `identity` identifies the type of the preceding block and `block` names the new type.

An existing block with `visible: false` stays in the form state. Check permissions and validate block types and data on the server.

## Reusing the rule builder

Use `builtInRenderers['rule-builder']` for a table filter that sends `RuleBuilderProps`. Each constraint offers operators with a `schema` and `defaults` for their settings. Custom fields in an operator's schema bind to the local setting name with `useField()`, such as `text`, not the path of the rule.

By default, edits stay local until the user applies the filters. With `deferredFilters: false`, Filament applies choices immediately and waits for a pause in typing before submitting text. The results change only when the filters pass validation.

The field holds `null` when empty. Otherwise its value is a group with `boolean` set to `and` or `or` and a `rules` array. Each item is another group or a rule with a `constraint` name, an `operator` name and any `settings`. An inverse operator uses the `.inverse` suffix, such as `contains.inverse`.

## Sending changes to the server

On pages that [submit a form directly](pages-and-schemas#submitting-a-form-directly), edits stay local until submission. Give your input the field's full `name` so the browser includes it in the form.

Call `setValue()` as the user types, `commit()` when they choose a value, and `blurred()` when they leave the field. For a live field, configured in [Laravel PHP](../../laravel-php/docs/04-forms/05-live-updates.md), [Laravel Rust](../../laravel-rust/docs/04-forms/05-live-updates.md) or [Laravel Go](../../laravel-go/docs/04-forms/05-live-updates.md), these decide when the form sends the change:

- `setValue()` waits for a pause of `live.debounce` milliseconds, or 300 by default. With `live.onBlur`, it waits for `blurred()` instead.
- `commit()` sends at once, or after `live.debounce` when it's set, even with `live.onBlur`.

Live updates, writing methods and submissions run one at a time, in order, and each sends the whole form's current values.

### Refreshing untouched fields

Use `useField()` for edits, including explicit clears. Don't reset local input on every render.

To refresh a field from a custom component inside a conflict-protected form, render an `Action` with `refreshForm`:

```tsx
import { Action, registerComponents } from '@filament-hq/ui/react'

registerComponents({
    'refresh-phone': (_, { key }) => (
        <Action
            componentKey={key}
            label="Refresh phone number"
            refreshForm={{ form: true, only: ['phone'] }}
        />
    ),
})
```

Use `form: true` for the enclosing form or pass a form key such as `form: 'contact'`. Omit `only` to refresh all untouched fields.

An action with `refreshForm` or a form with `realtime` uses the same queue as the form's writes. Filament keeps pending edits for the next write.

`filament:refreshForm` sends the draft, pending paths and `editBaseline` without running pending update hooks. A successful refresh returns `state`, `schema` and a new `editBaseline`.

On a resource edit page, `FormProps.refreshPage` tells Filament to refresh the heading and page actions after a refresh, a section save or a full save without a redirect. The form stays mounted so newer edits remain in the draft.

### Saving part of a form

Set `action.savesFormComponent` to `true` on a writing action that saves part of a form so it waits for pending uploads. Return `validatedPaths` with the field paths whose previous errors should be replaced, even when validation succeeds.

On success, return `savedPaths` with only the submitted field paths, using the repeater's path for all its rows. Return any corrected values in `state` and an updated `editBaseline` for a protected form.

Filament marks only those values as saved and keeps newer edits queued. Don't return `submitted`, which reloads the entire form.

### Returning feedback after a form submission

To use the saved record in a redirect, return `actionSuccess` alongside `submitted` and, for a dialog, `completion`. Return a notification about the saved record in `notifications`; the action then skips its own `successNotification` and `successNotificationTitle`. Keep the application's `result` separate:

```json
{
    "result": null,
    "notifications": [{ "title": "Created Acme", "status": "success" }],
    "submitted": { "state": {}, "schema": [] },
    "actionSuccess": { "redirectUrl": "/customers/42" }
}
```

The redirect overrides the action's `successRedirectUrl`, and Filament keeps the notifications open through the redirect. Filament skips the redirect when repeating the submission or opening a replacement action.

When a submit action sets `resetFormAfterSubmit`, you may return `actionSuccess.preserve` with raw values keyed by opening form state path, such as `{ "country": "GB" }`. These values override the reset defaults and retained fields, but not newer edits. Never return passwords.

### Reviewing concurrent edits

Give each field a descriptive `label`. When the backend supplies `FormProps.editBaseline`, Filament sends this opaque value with every queued form write and draft refresh, including inside a modal. Form submissions and retries of the action that reported a conflict can include `resolutions`.

When a hook reveals a new field, the server can return an extended `MethodResponse.editBaseline` alongside the field's initial value in `state`. Filament uses the extension on the next write without replacing the original values of existing fields or clearing unrelated choices. If the response omits the extension, Filament keeps the current baseline.

After a successful edit, Filament uses `submitted.state` and `submitted.schema` with the new `submitted.editBaseline`, even if the action sets `resetFormAfterSubmit`. When the form starts without a baseline, `resetFormAfterSubmit` restores the opening form without the new record's baseline so you can create another record.

A `MethodResponse` with `conflict` means nothing was saved, even though the request returned HTTP 200:

- For field conflicts, Filament asks the user which values to keep in a review modal. Closing it keeps the draft and choices. Editing a field resets its choice. Filament shows the original value only when the server supplies both `draft` and `saved` for comparison. Don't display a custom field's raw state in place of a withheld comparison. The next submission sends `resolutions` by field state path, each with the comparison's `token` and a `choice` of `draft` or `saved`. The server checks each choice again.
- If `conflict.reason` is `structure` or `reload`, field choices can't resolve the conflict. Filament keeps the draft visible but prevents resubmission. The user can open the latest version in a new tab, compare the two and reapply their changes there.
- If `conflict.reason` is `unavailable`, Filament removes the affected form and cancels its queued requests.

If the parent form removes a modal editor during a conflict or while the user is still typing after submitting, Filament shows the unsaved draft for copying unless access was revoked. The draft only lasts until the user discards it or leaves the page.

When submitting a form with `editBaseline`, Filament treats HTTP 401, 403 and 404 as an unavailable record. If the record remains readable but the server denies an operation, such as deleting a related record, return `X-Filament-Edit-Refusal: operation`. In that case, and for submissions without `editBaseline`, Filament shows the refusal and keeps the draft.

## Converting values when props change

If a field's props change the type of value it holds, attach a pure `convertValue(previousProps, nextProps, value)` function to its renderer. Return the value unchanged when no conversion is needed. Filament's text input uses this to switch between text and numbers:

```tsx
import { rating } from './rating'

rating.convertValue = (_previous, next, value) =>
    typeof value === 'number' && value > next.stars ? next.stars : value

export const components = { rating }
```

The function may run more than once as expressions settle, so it must not call `setValue()` or send requests.

## Controlling repeater cloning

If a field's value belongs to one repeater item, attach a pure `canCloneValue(value)` function to its renderer. Returning `false` disables Clone for that item. For example, `FileUpload` uses [`canCloneFiles`](uploads#reusing-the-file-picker) while its value holds temporary uploads. Validate cloned values on the server too.

## Editing items without a request

A custom repeater may pass an `ItemEdit` as `options.edit` to [`write()`](custom-components#changing-the-forms-state-from-a-method). The form then applies the edit in the browser when it can, and runs the method on the server when it can't:

```tsx
import { useComponentMethod } from '@filament-hq/ui/react'

// Inside your React component:
const { write } = useComponentMethod(componentKey)

function deleteItem(name: string, item: string) {
    return write('delete', { item }, { edit: { name, remove: item } })
}
```

Use `{ name }` to append, `{ name, after: item }` to insert, `{ name, copy: item }` to clone, or `{ name, order: items }` with the full new order. `name` is the repeater's state path.

Use item keys for reordering, never record selectors or row positions. Send the final order once on drop and discard the draft on cancellation. For record-backed items, let the server clone the item so the copy and its children start without record selectors.

A local edit resolves to `result: true` without running the method, or `result: false` when it reaches the item limit. Omit the edit for a live field, or when the method does more than change the list.

## Rendering a custom collection

Use [the built-in repeater renderer](custom-components#reusing-a-built-in-renderer) with `repeater-item` children to keep its controls, drag cancellation and focus restoration after edits. `useComponentMethod().write()` queues your own edits, but doesn't manage focus or drag state for custom controls.

Render `children` to show a collection field's items without repeater controls. To wrap each item, set the item type on the backend and register a renderer for it. Set `scopesIds` on that renderer to scope HTML IDs and local `for`, `aria-describedby`, `aria-labelledby` and `aria-controls` references to each item:

```tsx
import { type CollectionItemProps, type ComponentRenderer, registerComponents } from '@filament-hq/ui/react'

interface TaskProps extends CollectionItemProps {
    done: boolean
}

const task: ComponentRenderer<TaskProps> = ({ done }, { children }) => (
    <fieldset>
        <legend>{done ? 'Done' : 'Pending'}</legend>
        {children}
    </fieldset>
)
task.scopesIds = true

registerComponents({
    tasks: (_props, { children }) => <section aria-label="Tasks">{children}</section>,
    task,
})
```
