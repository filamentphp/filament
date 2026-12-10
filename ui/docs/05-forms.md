---
title: Forms
---

## Introduction

A `form` node holds its fields' values by state path, such as `{ "address.city": "York" }`, and their validation errors. Fields inside it read and write their values by their `name`, through [`useField()`](custom-components#writing-a-custom-field). This page explains when a field's changes reach the server, and what the user sees when a request fails.

## When changes are sent

A field reports each change through `useField()`. Call `setValue()` as the user types, `commit()` when they choose a value, and `blurred()` when they leave the field. The form keeps the changes until a request sends them, so the server runs their hooks in the order of their last change. A change the user undid before it was sent isn't sent.

A field whose `live` prop isn't `null` sends the form's changes at once, and the form renders again:

- As the user types, once they stop for `live.debounce` milliseconds, or 300 by default.
- With `live.onBlur`, as the user types, when they leave the field instead, whatever `live.debounce` is.
- When the user chooses a value with `commit()`, such as a select's, at once, or after `live.debounce` when it's set. A chosen value is complete, so it doesn't wait for the user to leave the field, even with `live.onBlur`.

Other fields' changes wait for the next live field, writing method or submit. The form's requests run one at a time, in order. When the server's response changes a value, the form takes it unless the user has changed that value since the request was sent. When a list, such as a repeater's, loses items, the values inside those items go too.

After a submit that saved, the form holds only the values the server loaded again. A value the user changed while it saved stays, except inside a list whose items the server keyed again, such as a repeater's, where an item's key may now belong to another item.

A field with `itemIdentity: "_record"` carries item metadata at paths such as `notes.k3f9._record` without rendering an input. Keep these state entries with the item's other values and include them in expression reads for its rendered items; deleting an item drops them too. They are untrusted server selectors, not browser item keys. If a response changes an item's identity, its whole subtree takes the server's values, including during partial renders: edits made meanwhile belong to the previous record and are discarded. Record-backed items send `duplicable: false` on their `repeater-item` node, which disables copying; the backend also rejects the operation.

An ordinary response that changes an item's identity must include the complete browser-visible subtree for that item, including unchanged values and nested selectors. Other items continue to use deltas. The form combines partial rendered nodes with its current schema to find identity metadata; a full returned schema replaces that metadata.

Expressions and `hiddenWhen` read only the values of fields the form renders. A field hidden by a fixed value or a callback renders without props, so expressions read its value as `null`, as the server does.

## Changing a repeater's items

A repeater's props say which changes the user can make to its items: `addable` and `reorderable` for the whole list, and `deletable` and `duplicable` on each `repeater-item`, where a missing prop allows the change. Hide the controls for changes they don't allow, but keep the fields inside the items editable. With `addBetween`, the repeater shows a button labelled `addBetweenLabel` between each pair of items, which calls `add` with `{ after: itemKey }`; `addAlignment` (`start`, `center` or `end`) places the add button. The server checks each change again, so a forged call changes nothing.

## Handling failed requests

The form shows a message when a request fails:

- A `401` asks the user to sign in again, and a `403` says they aren't allowed to make these changes.
- A `419`, when the session expired, asks the user to reload the page.
- Without a response, such as when the network drops, or with a `408`, `429` or a `5xx` other than `500`, it asks the user to check their connection. The changes wait for the next request.
- Otherwise, when the server refuses the changes or a hook fails, with any other `4xx` or a `500`, the changes are dropped, so a failing hook can't block saving, and the message shows until a later request succeeds. A writing method refused with a `403` or `404`, for a disabled component or one that's gone, keeps them instead. One refused with a `422`, such as for too many changed fields, drops them as an update does, so they can't fail every later request.

A live update fails after 30 seconds without a response, so a later change can send it again. A submit and a writing method have no timeout, since the server may still be saving.

## Keeping values out of URLs

The form never puts its values in URLs: every request is a `POST` with a JSON body, sent with the `XSRF-TOKEN` cookie as the `X-XSRF-TOKEN` header. The server treats everything the browser sends as unvalidated.
