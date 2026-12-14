---
title: Forms
---

## Introduction

A `form` node holds its fields' values by state path, such as `{ "address.city": "York" }`, and their validation errors. Fields inside it read and write their values by their `name`, through [`useField()`](custom-components#writing-a-custom-field). This page explains when a field's changes reach the server, and what the user sees when a request fails.

## Sending changes to the server

A field reports each change through `useField()`. The form keeps track of which fields changed so the server can run their hooks in the order of their last change. If the user undoes an edit before the request starts, that field no longer counts as changed.

When `live` isn't `null`, the field schedules an update for the whole form:

- Call `setValue()` as the user types. The update waits for a pause of `live.debounce` milliseconds, or 300 by default.
- Call `blurred()` when the user leaves the field. With `live.onBlur`, typing waits for this call instead of a timer. The update then runs without a further delay.
- Call `commit()` when the user chooses a value. The update runs immediately or after `live.debounce` if set, even with `live.onBlur`.

Live updates, [writing methods](custom-components#changing-the-forms-state-from-a-method) and submissions run one at a time, in order. Each sends the current form state, including edits to non-live fields, and identifies pending changes for hooks. Read-only methods, such as select searches, can run alongside them. They receive current values without triggering hooks or clearing pending changes.

[Uploads](uploads) send files separately. The form blocks submission while `FileUpload` prepares, edits or transfers files or a `useUpload()` transfer is pending. A failed or cancelled replacement leaves the existing value in place.

When the server changes a value, the form takes it unless the user has edited it since the request started. When a list, such as a repeater's, loses items, the values inside those items go too.

After a successful submit, a page form uses the values the server reloads, or the opening draft for a [repeat submission](#routing-descendant-operations). Edits made while saving stay, except inside a list whose item keys changed, where a key may now belong to another item. If a list's keys or record identities change, the form cancels queued operations on its items. Users can still add an item to the end of the list while saving.

Inside a [surface](#mounting-schema-modals), a form that saves a model reloads the saved record and relationships so the next save updates newly created rows. A form without model persistence keeps its normalized browser draft instead. In both cases, the resulting state becomes the baseline for detecting unsaved changes.

If the save succeeds but the form can't reload, the user sees a persistent confirmation and must reload the page before making further changes. The form stops queued writes, including additional submissions. If you build a custom backend, return `{ "result": null, "savedWithoutReload": true }` only when you know the save succeeded. A lost connection alone doesn't tell you whether a write succeeded.

Expressions and `hiddenWhen` can read fields hidden by expressions. A field hidden by a fixed value or a callback sends no props, so expressions read its value as `null` on both the server and the browser unless another field exposes the same state path.

### Showing validation messages

A failed validation returns `errors` by field state path. For a repeater, use the item's browser key, such as `members.k3f9.email`, even if the submit handler receives the member at index `0`. The backend maps the submitted index to that key. Field rules already use the key.

The form opens collapsed sections to reveal invalid fields. It also lists each distinct message beside the submit button, so users can read errors even when a field isn't visible. A custom backend can return `formErrors`, a list of messages for the whole form, when it can't identify a field reliably.

### Preserving record identity

A field with `itemIdentity: "_record"` carries item metadata at paths such as `notes.k3f9._record` without rendering an input. Keep these state entries with the item's other values and include them in expression reads for its rendered items; deleting an item drops them too. They are untrusted server selectors, not browser item keys. If a response changes an item's identity, its whole subtree takes the server's values, including during partial renders: edits made meanwhile belong to the previous record and are discarded. Record-backed items send `duplicable: false` on their `repeater-item` node, which disables copying; the backend also rejects the operation.

If you build a custom backend integration, a response that changes an item's identity must include its complete browser-visible subtree, including unchanged values and nested selectors. Other items may continue to use deltas.

## Changing input representations

When a text input changes between text and a numeric type, the form converts its existing value before sending another request. Empty text becomes `null`; finite decimal text becomes a number. Other text stays visible in a text editor, so the user can correct it, and fails numeric validation if submitted unchanged. Valid corrections become numbers on blur or Enter. Switching back to text uses plain decimal notation. Switching between numeric and integer does not truncate the value; the server still validates it.

Dynamic input types must settle after their values are converted. Avoid choosing numeric for the string `'12'` and text for the number `12`, for example: each conversion would reverse the input type. Filament rejects cyclic or excessively interdependent conversions without publishing the intermediate values. If a server response introduces this configuration, reload the page before sending further changes.

## Copying displayed input values

Set `copyable` on a `text-input` node or the exported React `TextInput` to show a copy button. `copyMessage` defaults to `Copied!`, and `copyMessageDuration` defaults to 2000 milliseconds. The browser uses the defaults for blank messages and durations outside the timer range of 1 to 2,147,483,647 milliseconds.

```tsx
import { TextInput } from '@filament-hq/ui/react'

;<TextInput
    name="reference"
    label="Reference"
    copyable
    copyMessage="Reference copied"
    copyMessageDuration={1500}
/>
```

The control copies the input's current displayed text, including unsaved edits and number formatting, without its prefix or suffix. Read-only inputs remain copyable; disabled inputs disable copying. Password inputs show the copy button only while explicitly revealed. Copying does not fetch a server value or submit the form. Values sent to the browser are already exposed to the browser; this control adds no protection for secrets.

Clipboard writes require a supported secure context, normally HTTPS, and a user gesture. A visible polite live region announces success without moving focus. Unsupported or denied clipboard access shows persistent manual-copy guidance until the next attempt or until copying becomes unavailable. Filament does not use a legacy clipboard fallback.

Custom renderers can reuse `useClipboard({ disabled, copyMessage, copyMessageDuration })` from `@filament-hq/ui/react`. Call its `copy(text)` directly from the user's activation handler, render `feedback` in an initially mounted `role="status"` region with `aria-atomic="true"`, and prevent new attempts while `pending` is true. The hook ignores completions after unmount or after `disabled` changes and clears its feedback timer. Choose the browser-visible text explicitly; do not retrieve hidden server values to copy them.

## Tuning select search

A `select` node's `searchDebounce`, `optionsLimit` and `caseSensitiveSearch` props change how the list narrows as the user types. The exported React `Select` component accepts the same props.

- `searchDebounce` is how many milliseconds typing must pause before a remote search runs. The component reads it when it mounts. Each new search cancels the one still loading.
- `optionsLimit` caps how many matching options the open list shows while the user can filter it, as a searchable, multiple or remote select. `null` or a value below 1 shows every match. Chosen values keep their labels outside the limit, and the limit doesn't change which values the form accepts.
- `caseSensitiveSearch` makes local filtering match letter case while ignoring accents. By default, matching follows the user's language, ignoring case and accents that the language treats as equivalent. A remote select doesn't filter its results again: the server decides what matches.

A remote select's `options` hold its optional initial list. Typing replaces that list with server results. Clearing the search restores it without a request. For chosen values, `optionLabels` takes precedence over labels in both lists. If the server can't resolve a chosen value, it sends the value itself as the label to replace any earlier label.

## Limiting chosen options

A multiple `select` node's `maxItems` prop is how many options the user can choose. Once they choose that many, the other options can't be chosen until they remove one, and the open list shows `maxItemsMessage`, with `:count` for the maximum, or "Only :count can be selected." when it's `null`. `minItems` is sent for the server's own check and doesn't change the list. The exported React `Select` component accepts `maxItems` and `maxItemsMessage`. The server checks both counts on submit, so a custom renderer that skips them still can't submit too few or too many.

## Customizing select text

Select text has three roles: placeholders inside empty controls, messages in the open options panel, and accessible labels for controls. The `select` node's props use the same names across all backends; the exported React `Select` component also accepts these text props.

| Prop | Where and when it appears | Default |
| --- | --- | --- |
| `placeholder` | In a single select's button when no value is chosen, or a multiple select's empty inline input when no options are chosen. | No hint |
| `searchPlaceholder` | Inside a single select's empty search input in the open panel, with local or server search enabled. | `Search…` |
| `noOptionsMessage` | In a local select's panel when there are no options and no search text. | `No options available.` |
| `noSearchResultsMessage` | In the panel when a nonempty local or server search has no matches. | `No options match your search.` |
| `searchPrompt` | In a remote select's panel while the search input is empty and there are no initial options. | `Start typing to search.` |
| `searchingMessage` | In a remote select's panel while a search loads. | `Searching…` |
| `searchFailedMessage` | In a remote select's panel when a search fails. | `The search failed. Try again.` |
| `searchResultsMessage` | In a remote select's status when results are available, with `:count` replaced by the number of results. | `1 result` or `:count results` |

`searchPrompt` is outside the input, so a remote single select can show it and `searchPlaceholder` at the same time. It applies to both single and multiple selects, regardless of whether they have chosen values. Clearing a remote search restores the initial options or, if there are none, the prompt. It keeps the selection and makes no request. Local searches do not use `searchPrompt`.

A multiple select searches in its inline input beside the chosen options. It uses `placeholder` only while no options are chosen and the input is empty, and ignores `searchPlaceholder` and `searchInputLabel`. Its accessible name comes from the field's label.

`searchInputLabel` labels a single select's search input for assistive technology and defaults to `Search :label`. `clearActionLabel` labels a single select's clear button and defaults to `Clear :label`. `removeOptionActionLabel` labels a multiple select's remove buttons and defaults to `Remove :label`. In custom labels, `:label` is the field's label, except in `removeOptionActionLabel`, where it is the chosen option's label. Default search and clear labels lowercase the field's label; custom labels preserve it. A placeholder does not replace an accessible label.

Empty string settings or `null` keep the English fallback for messages, `searchPlaceholder` and accessible labels. For the schema node's `placeholder`, empty text or `null` removes the hint. Direct React callers remove it by omitting `placeholder` or passing `undefined` or `''`; the React prop does not accept `null`.

See [localizing select result counts](#localizing-select-result-counts) for the result-count message's plural forms, locale and fallback rules.

## Localizing select result counts

A server-search select's `searchResultsMessage` prop carries translated plural forms, with an optional `locale` naming the language of the text. For a select with a `search` callback already configured, set the localization props as follows. This excerpt omits the existing search configuration:

```tsx
import { Select } from '@filament-hq/ui/react'

;<Select
    name="owner"
    label="Owner"
    searchResultsMessage={{
        locale: 'en',
        one: ':count result',
        other: ':count results',
    }}
/>
```

Your application's translator retrieves the text; Filament does not load translation catalogs. Keep the map's own `locale` when a translation falls back to another language, so English text on a Russian page still says "21 results". Supply the plural forms rather than choosing one string on the server, since the browser determines the count.

The browser uses `Intl.PluralRules` to select among `zero`, `one`, `two`, `few`, `many` and `other`, and `Intl.NumberFormat` to substitute `:count`. These categories describe grammar, not exact numbers. Include `other` as the fallback form. `locale` defaults to `<html lang>`, or `en` if the page has no language; hyphenated and underscore-separated locale tags are accepted. An invalid or unsupported locale uses `other` with unformatted digits rather than the browser's default language.

An empty map, `null` or an omitted message keeps English text with English plural rules and number formatting. A missing category uses `other`; if that is missing too, it uses English. A selected form set to `''` stays empty. Only positive counts use this message; empty searches use `noSearchResultsMessage`.

## Changing a repeater's items

With a fixed schema, a non-live repeater can add, insert, duplicate, move and delete items without a request. These edits update expressions and [read-only previews](infolists#repeating-a-schema) immediately. They count as a change to the repeater, so its hooks run on the next write or submission. Removing a row also drops its pending field changes and validation messages.

The form's optional `localItems` prop describes each collection by absolute state path, with `__fi__` in place of each enclosing item key. The template contains one example row per reusable collection. A preview node's `itemsFrom` identifies the collection it follows. This belongs on the node itself, outside the renderer's `props`. A hidden placeholder preserves the rendered branch at that position. Only use browser-safe defaults: users can inspect the template before adding a row.

Each collection's `mode` describes what the browser can do. The buttons still determine which edits are available. Live repeaters always use writing methods. The form counts all collections toward its combined item limit, even those edited on the server.

| Mode | Edits the browser can make without a request |
| --- | --- |
| `create` | Add or insert using fixed defaults, duplicate, move and delete. |
| `copy` | Duplicate using the current values, move and delete. |
| `existing` | Move and delete existing keyed rows. |
| `server` | None. For example, a callback may need to refresh the buttons after any edit. |

A repeater exposes these settings to custom renderers:

- `addable` and `reorderable` control changes to the list.
- `addActionLabel` labels the add button. When it's empty, use “Add to” followed by the current field label so the button follows label expressions.
- `deletable` and `duplicable` on each `repeater-item` control changes to that item. Omitted values allow the change.
- `addBetween` shows a button between items, labelled with `addBetweenActionLabel`. It calls `add` with `{ after: itemKey }`.
- `addActionAlignment` (`start`, `center` or `end`) places the add button.
- `simple` gives each item one field. Render it beside its buttons where space allows, keeping its label as an accessible name without showing it.
- `table` supplies the [responsive columns](infolists#repeating-a-schema) instead of a card per item. Include one column per immediate component in the item body, including any action you place there, such as Edit. The repeater adds its own column for item controls. A column's `required` mark only affects the heading. Configure validation on the field itself.

Hide unavailable controls without disabling the fields inside the items. The backend checks the controls when handling a writing method. These controls do not authorize changes to submitted state. Validate and authorize the final list on the server.

To use the same queue in a custom renderer, pass an `ItemEdit` as `options.edit` to `write()`. For example, `write('delete', { item }, { edit: { name, remove: item } })` removes a row at the field's absolute path `name`. Use `{ name }` to append, `{ name, after: item }` to insert, `{ name, copy: item }` to duplicate, or `{ name, order: items }` with the full new order. Omit the edit for a live field or when the method has other effects. A successful local edit returns `result: true` and the new list of keys in `state[name]` without running the method. Reaching an item limit returns `result: false`. If the form can't apply the edit locally, `write()` runs the method on the server.

All three backends can send named child schemas for `addButton` on a repeater and `moveUpButton`, `moveDownButton`, `duplicateButton`, `deleteButton` and `addBetweenButton` on its items. Each contains a `button` schema component, rendered through the ordinary registry with its own absolute key, expressions, visibility and disabled state. Unconfigured controls use the same schema renderer with default button definitions in the browser.

When customizing a control, keep `action.repeaterOperation` only if it still runs the built-in handler. This lets the browser distinguish a refused operation from a custom action that intentionally leaves the list unchanged. Only the built-in `add` operation can safely append after a queued save replaces item keys.

Buttons share `label`, `presentation` (`button`, `link` or `icon`), optional `icon`, `url`, `disabled`, `action` and `surface` props. An action names a method, whether it is `writing`, and optionally arguments and a target component; without a target it calls the button's own key. A modal confirmation is an ordinary owned surface: `surface` names the definition to open before running the button's operation. There is no separate confirmation payload or schema lifecycle. Standalone buttons use the same component outside a form, sending empty state. URL buttons retain native link semantics, except that confirmed navigation waits for agreement.

For a simple operation, `requiresConfirmation: false` skips the dialog and runs the operation directly. An expression can change this decision as the user edits the draft. Omit the prop to always open a configured surface. The backends omit it for actions with a body schema or a primary form, so a condition cannot bypass input or validation.

Opening a prepared confirmation makes no request unless the action requires parent validation. Cancelling makes no request. Agreeing runs the configured operation through the form's write queue when inside a form, without submitting it. Item controls also send the captured record selector as `arguments.identity`; Laravel PHP rejects it if pending hooks replace the target before the default operation. This selector is not authorization. A failed or refused default operation stays open with an error. The default configured repeater actions return a boolean indicating whether they applied a change; custom actions may complete without changing the list. The dialog blocks duplicate confirmation and dismissal while the request is pending.

Schema actions use the same [theme colors](06-colors.md) as `Button`. An explicit `color` also sets the default confirm or apply button's color when you open a modal. Cancel stays neutral. Set colors on custom footer actions individually.

### Testing actions in a browser

Prefer role and accessible name when testing what users can find. To target an action independently of its translated label or presentation, use its absolute schema key, for example `[data-fi-action="shortcuts.tools.invite"]`. Scope the selector to the relevant dialog when several editors use the same local key, such as `footer.submit`. Open a dropdown before clicking its items. Check the outcome in the UI or saved data, not just whether the dialog closed, since cancellation also closes it.

## Using dialogs in custom views

The public React `Confirmation` component accepts `heading`, nullable `description`, `confirmLabel`, `cancelLabel`, an optional `color` for its confirm button, an optional `slideOver` boolean, an optional `trigger` element that forwards props and its ref, and an async `action`. It also supports controlled `open` / `onOpenChange` props and a `disabled` trigger. It renders an accessible confirmation without a backend schema or registered server operation. Resolving the action closes it; rejecting keeps it open and displays the error's message, which must be safe to show to the user. A confirmation is an interaction safeguard, not authorization.

The public React `Modal` component supplies the common content shell used by schema surfaces and `Confirmation`. Provide `open`, `onOpenChange`, `heading` and `children`, with optional `description`, `slideOver` and `finalFocus`. It also supports an uncontrolled trigger, or `alert` semantics for an explicit confirmation. Returning `false` from `onOpenChange` cancels the requested change. `finalFocus` is a function returning the element to focus on dismissal, or `null`. Your view owns its loading, errors, footer controls, dirty checks and pending-operation guards; this shell supplies no server transport or implicit form.

```tsx
import { Button, Modal } from '@filament-hq/ui/react'
import { useState } from 'react'

export function DeliveryDetails() {
    const [open, setOpen] = useState(false)

    return (
        <>
            <Button onClick={() => setOpen(true)}>
                Delivery details
            </Button>
            <Modal open={open} onOpenChange={setOpen} heading="Delivery details">
                <p>Delivery takes 3–5 working days.</p>
                <Button color="gray" onClick={() => setOpen(false)}>
                    Close
                </Button>
            </Modal>
        </>
    )
}
```

Import both components from `@filament-hq/ui/react`. Load the normal Filament theme or component CSS. Both presentations contain keyboard focus and block the page behind them. A slideover is a modal at the logical end edge, not a routed page, non-modal panel or draggable sheet. `ModalSurface`, which connects schema content to this shell internally, is not a public export.

## Mounting schema modals

Any keyed schema component can carry named `surfaces` on its wrapper, not inside its props. Each definition contains `key`, nullable `applyForm`, `unsavedChangesAlert`, modal `props`, optional `expressions` and optional serialized `content`. `action` identifies an opening operation, `defaultFooter` identifies the standard footer, and `closeAfterSubmit` controls whether agreement closes the instance. A button's `props.surface` names one of its definitions; custom renderers open their owner's definition with [`useSurface(componentKey).open(name, arguments)`](custom-components#opening-owned-surfaces). No hidden button is required. Surfaces mount ordinary content or explicit forms, not an implicit modal form. Body children and named slots remain separate from these definitions.

Opening lazy content calls the owner's reading `prepareSurface` method with `{ surface, key, mount }`. It receives current owner draft values without flushing pending hooks. The response is `SurfaceContent`: `schema` and optional `schemaLayout`, with ordinary form nodes where configured. The schema callback reads the owner's context and captured mount arguments. Each form has its own state. Use explicit bindings or a form fill callback to initialize it. Loading failures offer retry, and cancelled preparation cannot replace a reopened instance.

With preloaded `content`, opening sends no preparation request, and no content DOM is mounted while closed. The server prepares this baseline without opening arguments. Keep initialization lazy when it needs fresh records or opening arguments. Preloaded values are snapshots exposed in the payload. Never treat closed content as confidential. A modal without a body schema prepares during rendering by default, so text confirmations make no request on open or cancel.

`SurfaceContent.fill` maps exact local form keys to destination state paths and expressions scoped to the owner. The browser clones the content for each invocation, evaluates all bindings against one captured owner `shownValues` snapshot and overlays the baseline **before** mounting forms. Lazy responses and retries use that same opening snapshot. The resulting values are the clean baseline, not edits. Unmapped fields keep their prepared values, with normal browser representation reconciliation if their effective props change; explicit null overrides. Explicitly mapped values are already in the destination browser representation and are not converted again.

Only existing editable leaf fields are supported, including prepared collection descendants. Bindings cannot replace collections, create rows or set identities or protected fields. Destinations must remain visible and enabled after reconciliation. Bindings do not run server fill callbacks, conversions, hooks or schema generation. They never authorize server writes or replace normal validation and protected-state restoration.

### Opening an action from a custom view

Use `openAction()` to open a mounted action by its absolute key within a schema. Filament searches the active dialog first, then its parents up to the page. The first matching dialog owns the key, even if it is disabled or already open. To target the page directly, use `openAction('tools.invite', { team: 42 }, { scope: 'page' })`. The helper returns `false` if it cannot open the dialog and never runs a direct operation.

```tsx
import { openAction } from '@filament-hq/ui/react'

export function Invite() {
    return <button type="button" onClick={() => openAction('tools.invite', { team: 42 })}>Invite</button>
}
```

With `openFromUrl` enabled, visiting `?action=tools.invite` opens the page action's dialog. Keep the preparation callback read-only. Treat all arguments as browser input, resolve records on the server and check access before returning data or writing. A submitter can override arguments for its submission without changing later submissions.

### Replacing an action after success

A successful action can return `replacement: { action: 'review', arguments: { record: 42 } }` beside its `result`. For `applySurface`, these belong to the completed inner response. Filament looks up the key relative to the action's owner in the updated schema. It merges the supplied arguments over the next dialog's defaults and opens it without running its handler. Set `hiddenTrigger: true` to register a dialog without rendering its button. Unlike a hidden action, it remains available to `openAction()` and replacements.

A nested replacement keeps its parent draft. If the action cancels parents on success, Filament looks for the next action beside the outermost cancelled parent instead. A replacement takes precedence over a success redirect. Validation errors, `halt`, `cancel` and repeat submissions prevent replacement. A missing, disabled or direct target cannot open and never runs automatically.

### Configuring triggers

`keyBindings` uses UI SDK shortcut syntax, such as `mod+enter`. A custom trigger can supply `id`, `class`, `title`, `aria-describedby` and non-reserved `data-*` attributes through `extraAttributes`. `postToUrl` submits a native same-origin form. When the application uses a form CSRF token, expose it in a `csrf-token` meta tag. A regular URL renders a link unless an operation must run first.

### Routing descendant operations

Each descendant request tunnels through its immediate surface owner using `{ surface, key, mount, request }`. `surface` selects the definition, `key` identifies its configured version, `mount` holds captured arguments and `request` is an ordinary component-method request with local keys, state and arguments. Nested surfaces repeat this envelope at each boundary rather than addressing an outer form directly.

- `prepareSurface` reads and prepares content.
- `readSurface` is all-reading, including remote Select searches and nested preparation; writing through it is rejected.
- `surface` permits isolated descendant writes while keeping the owner context read-only. Local field hooks, form submissions and component methods do not acquire permission to change owner state.
- `applySurface` is the writing boundary for submitting the exact local form named by `applyForm`. It runs through the immediate owner's ordered write queue with pending owner hooks. The server rejects attempts to apply through the isolated route, or use the apply route for another operation.

The server validates the local form, then runs its optional submit callback or persistence in its own context. The handoff callback runs in the immediate owner's scope with validated input. It does not submit or validate an enclosing form. There is no automatic transaction across persistence and handoff. Authorize every operation; a later handoff failure cannot be assumed to undo an earlier save.

The outer method response's `result` contains the inner `SurfaceResponse`. Its application `result` is preserved independently of optional `completion: { close: boolean }`. HTTP success, truthiness of `result`, and `submitted` alone are not close signals. `false` is valid application output; Laravel PHP callbacks reject with `ValidationException` instead. Successful form submissions set explicit completion. The default closes the surface; `closeAfterSubmit(false)` keeps it open with the new clean baseline. When `applyForm` names a primary form, submitting another form returns `completion: { close: false }` and never triggers the primary action's effects.

Validation errors before a save leave the draft open for correction. If a local save succeeds but the handoff, refresh or response encoding fails, return `savedWithoutReload` at the submitting form's depth. The editor stays open and blocks repeat submissions until the page reloads.

An explicit `outcome` of `halt` keeps the dialog open; `cancel` closes it without reporting success. A successful action can show a notification or redirect. Validation errors do not trigger success effects.

A submit action can pass `arguments` to the form's submit handler separately from validated data. They override matching opening arguments for that submission only. For `applySurface`, the browser also merges them into `mount`, so the schema and handoff see the same overrides. Treat them as untrusted browser input.

Set `resetFormAfterSubmit: []` to restore the opening state after success or `resetFormAfterSubmit: ['role']` to retain the submitted role and reset the other fields. Omit the setting for ordinary submission.

### Managing footers and lifetime

When a form hides its built-in submit button, pressing Enter in a single-line input activates the modal's `footer.submit` for that form, including its arguments and confirmation. If you replace the footer, name your primary submit action `submit` to keep this behavior. Without a matching footer action, Enter doesn't submit the form.

All three implementations render a named `Action` through the `button` renderer. An action form sets `applyForm`; the server exposes the handler only through validation. `submit: 'editor'` targets that exact local form. `submit: true` submits the enclosing form, then falls back to the modal's primary form or opening operation when outside a form. It never chooses an adjacent form by position. `close: true` requests local dismissal. The default footer is Cancel and Confirm for an opening operation, Cancel and Apply with a primary form, otherwise Close. Default labels resolve in the owner's state scope. Custom footer actions have surface-local scopes.

Direct footer actions and groups use the primary form unless you select a different local form or opt out. Without a primary form, there is no implicit draft. A `footer-action` node marks the position of a control owned by the form's `modalFooter` slot. Its expressions, requests and nested surfaces use the form's current draft. Keep using `footer.<name>` for `openAction()` and `data-fi-action`, even when the form owns the action.

With `validateParentForm: true`, the action waits for the parent form's uploads to finish before you can run it. A direct action validates the parent in its own request. Opening a modal also queues a `validateParentForm` write with the current changes. The parent displays any errors without opening the child. The server validates again when the modal action runs. Neither validation submits the parent. Other preloaded confirmations still open locally.

The server sends the footer as a `footer` slot, including the defaults. `modalLabel: 'cancel'` or `'submit'` selects the corresponding owner-scoped label. An explicitly customized label uses the action's own scope. The standard `footer.submit` inherits the opening action's color unless you override it. An extra footer action can open another modal without submitting the parent.

`cancelParentActions` discards open parent action drafts on success. `cancelParentActionsOnClose` does so on dismissal instead. Use `true` for all parent actions or a local `actionName` to stop at the nearest matching parent, inclusive. A missing name leaves the parents open. **Cancellation bypasses the parents' unsaved changes alerts** and never runs their submit handlers. An ordinary dismissal still respects the current modal's own discard guard.

The backend action owns the operation and any input it collects. A confirmation uses a default modal. You can customize that modal with a callback or replace it with another `Modal` without changing the operation. React receives the resulting definition, so opening a dialog never runs the configuration callback in the browser. If the modal hands a form's result back to the owner with `applyUsing()`, leave the opening action's operation unset. The form can still have its own submit handler.

Every open creates a fresh instance; duplicate opens while that surface is active do nothing. Cancel, Escape and outside dismissal discard it; `unsavedChangesAlert()` asks before discarding dirty form drafts, including descendants. Queued and running descendant writes block dismissal. Closing releases the active invocation immediately while its content remains mounted for exit; reopening creates a replacement whose focus and lifetime the old exit cannot take over. Submitting a form or applying an editor locks content until it settles; ordinary live updates leave fields editable and preserve newer typing. Ordinary owner rerenders preserve drafts; changing the surface definition's explicit `key` invalidates existing instances. Switching between centered and slideover presentation alone does not reset them. Changing the owner's lifetime clears its surface instances without remounting the custom owner component.

After each processed form write, `surfaces` replaces that Form's own definitions; omission means an empty map, so removed registrations disappear as well. Read and isolated requests do not reconcile owner definitions.

Disposing an owner or navigating away aborts dependent browser work. Queued writes are guarded against removed owners, and disposed instances cannot merge late results into replacements. Cancellation never rolls back server side effects. Mount arguments and record selectors remain untrusted; applications must authorize callbacks and handle conflicting record edits.

For backend configuration, see the action guides for [Laravel PHP](../../laravel-php/docs/06-actions/01-overview.md), [Laravel Rust](../../laravel-rust/docs/06-actions/01-overview.md) and [Laravel Go](../../laravel-go/docs/06-actions/01-overview.md).

## Rendering a custom collection

Render `children` to show a collection field's `collection-item` schemas without any repeater controls. To add a custom wrapper per item, set the item type on the backend and [register a renderer](custom-components) for it alongside the field. The renderer receives `item` and your item props, including the results of browser expressions:

```tsx
import { type CollectionItemProps, registerComponents } from '@filament-hq/ui/react'

interface TaskProps extends CollectionItemProps {
    done: boolean
}

registerComponents({
    tasks: (_props, children) => <section aria-label="Tasks">{children}</section>,
    task: ({ done }: TaskProps, children) => (
        <fieldset>
            <legend>{done ? 'Done' : 'Pending'}</legend>
            {children}
        </fieldset>
    ),
})
```

## Handling failed requests

The form shows a message when a request fails:

- A `401` asks the user to sign in again, and a `403` says they aren't allowed to make these changes.
- A `419`, when the session expired, asks the user to reload the page.
- Without a response, such as when the network drops, or with a `408`, `429` or a `5xx` other than `500`, it asks the user to check their connection.
- For other `4xx` responses and `500`, it asks the user to check their changes.

A failed request doesn't undo the user's edits. What changes is whether the next request runs their hooks again:

- After a connection failure, `408`, `429` or a `5xx` other than `500`, the edits stay pending. They also stay pending when a writing method returns `403` or `404`, since the problem may be specific to that method.
- If the request includes a local collection edit, `413` and `422` keep the changes pending. Request size and hook limits can reject a batch before any hook runs. Reduce the batch before retrying, for example by removing some new rows. The remaining changes still run their hooks.
- For other `4xx` responses and `500`, the form marks the sent values as seen so a failing hook can't block the next submit. The next submit still includes the current values, but only fields edited again count as changed.

A live update fails after 30 seconds without a response, so a later change can send it again. A submit and a writing method have no timeout, since the server may still be saving.

If a server response cannot be applied, the form shows a reload message and blocks further writes. The server has already processed that request, so retrying against the old displayed schema would be unsafe.

## Keeping values out of URLs

The form never puts its values in URLs: every request is a `POST` with a JSON body, sent with the `XSRF-TOKEN` cookie as the `X-XSRF-TOKEN` header. The server treats everything the browser sends as unvalidated.
