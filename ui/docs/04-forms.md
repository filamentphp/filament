---
title: Forms
---

## Introduction

A `form` node holds its fields' values, flat by state path, such as `{ "address.city": "York" }`, its validation errors by state path, and whether it's saving. Fields inside it read and write their values by their `name`.

The form talks to the server through two methods at its key: `afterStateUpdated`, which runs the hooks of the fields the user changed and renders the form again, and `submit`, which also validates and calls the submit handler. This page explains how the form decides what to send, for writing fields and for understanding what the backend receives.

## Collecting pending changes

A field with an `afterStateUpdated` hook, or one that's live, joins the form's pending changes when the user changes it. Each pending change waits, in the order of its last change, until a live field or the submit sends it. A change the user undid before it was sent is dropped.

Each request sends the pending changes' state paths as `updated`, and each field's `old` value: the value the server last saw. The server runs their hooks in that order, on one shared state.

## Sending changes from live fields

A field whose `live` prop isn't `null` sends the form's pending changes at once:

- As the user types, once they stop for `live.debounce` milliseconds, or 300 by default.
- When the user chooses a value, such as a select's, at once, or after `live.debounce` when it's set.
- With `live.onBlur`, when the user leaves the field instead.

Fields report changes through `useField()`'s `setValue()`, `commit()` and `blurred()`, which handle this for them.

## Running one request at a time

The form's requests run one at a time through one queue, so a submit runs after the updates before it and sends what they left, and renders apply in order. An update with nothing left to send doesn't run.

From each response, the form sets each returned value that the user hasn't changed since the request was sent, so typing is never overwritten, and applies a returned `schema` or `nodes`. For a submit, it shows `errors` under the fields or, once `submitted`, takes the values and schema it returns.

A component's own methods, such as a select's `search`, only read: they send the form's latest values, run no hooks, never render, and run in parallel with the queue.

## Handling failed requests

The form shows an error when a request fails, and decides what happens to its changes:

- Without a response, such as when the network drops, or with a `408`, `429` or a `5xx` other than `500`, the changes wait for the next request.
- When a component's writing method, such as a repeater's `add`, is refused with a `403`, `404` or `422`, such as for a disabled component or an item that's gone, the changes wait for the next request.
- Otherwise, when the server refuses them or a hook fails, with any other `4xx` or a `500`, they're dropped, so a failing hook can't block saving.
- A `419`, when the session expired, asks the user to reload the page.

## Keeping values out of URLs

The form never puts its values in URLs: every request is a `POST` with a JSON body, sent with the `XSRF-TOKEN` cookie as the `X-XSRF-TOKEN` header. The server treats everything the browser sends as unvalidated, and returns only the values of enabled fields that changed.
