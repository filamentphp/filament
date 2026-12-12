---
title: Forms
---

## Introduction

A `form` node holds its fields' values by state path, such as `{ "address.city": "York" }`, and their validation errors. Fields inside it read and write their values by their `name`, through [`useField()`](custom-components#writing-a-custom-field). This page explains when a field's changes reach the server, and what the user sees when a request fails.

## Sending changes to the server

A field reports each change through `useField()`. Call `setValue()` as the user types, `commit()` when they choose a value, and `blurred()` when they leave the field. The form keeps the changes until a request sends them, so the server runs their hooks in the order of their last change. A change the user undid before it was sent isn't sent.

A field whose `live` prop isn't `null` sends the form's changes at once, and the form renders again:

- As the user types, once they stop for `live.debounce` milliseconds, or 300 by default.
- With `live.onBlur`, as the user types, when they leave the field instead, whatever `live.debounce` is.
- When the user chooses a value with `commit()`, such as a select's, at once, or after `live.debounce` when it's set. A chosen value is complete, so it doesn't wait for the user to leave the field, even with `live.onBlur`.

Other fields' changes wait for the next live field, writing method or submit. The form's requests run one at a time, in order. When the server's response changes a value, the form takes it unless the user has changed that value since the request was sent. When a list, such as a repeater's, loses items, the values inside those items go too.

After a successful submit, the form uses the values the server reloads. Edits made while saving stay, except inside a list whose item keys changed, where a key may now belong to another item.

Expressions and `hiddenWhen` read only rendered fields. A field hidden by a fixed value or a callback sends no props, so expressions read its value as `null` on both the server and the browser.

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

`searchPrompt` is outside the input, so a remote single select can show it and `searchPlaceholder` at the same time. It applies to both single and multiple selects, regardless of whether they have chosen values. Empty remote searches do not call the server; clearing the search removes the previous results and restores the prompt without clearing the selection. Local searches do not use `searchPrompt`.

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

A repeater exposes these settings to custom renderers:

- `addable` and `reorderable` control changes to the list.
- `deletable` and `duplicable` on each `repeater-item` control changes to that item. Omitted values allow the change.
- `addBetween` shows a button between items, labelled with `addBetweenActionLabel`. It calls `add` with `{ after: itemKey }`.
- `addActionAlignment` (`start`, `center` or `end`) places the add button.
- `simple` gives each item one field. Render it beside its buttons where space allows, keeping its label as an accessible name without showing it.

Hide unavailable controls without disabling the fields inside the items. The backend also checks whether each operation is allowed.

## Handling failed requests

The form shows a message when a request fails:

- A `401` asks the user to sign in again, and a `403` says they aren't allowed to make these changes.
- A `419`, when the session expired, asks the user to reload the page.
- Without a response, such as when the network drops, or with a `408`, `429` or a `5xx` other than `500`, it asks the user to check their connection. The changes wait for the next request.
- Otherwise, when the server refuses the changes or a hook fails, with any other `4xx` or a `500`, the changes are dropped, so a failing hook can't block saving, and the message shows until a later request succeeds. A writing method refused with a `403` or `404`, for a disabled component or one that's gone, keeps them instead. One refused with a `422`, such as for too many changed fields, drops them as an update does, so they can't fail every later request.

A live update fails after 30 seconds without a response, so a later change can send it again. A submit and a writing method have no timeout, since the server may still be saving.

If a server response cannot be applied, the form shows a reload message and blocks further writes. The server has already processed that request, so retrying against the old displayed schema would be unsafe.

## Keeping values out of URLs

The form never puts its values in URLs: every request is a `POST` with a JSON body, sent with the `XSRF-TOKEN` cookie as the `X-XSRF-TOKEN` header. The server treats everything the browser sends as unvalidated.
