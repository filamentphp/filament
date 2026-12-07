---
title: Forms
---

## Introduction

A `form` node holds its fields' values by state path, such as `{ "address.city": "York" }`, and their validation errors. Fields inside it read and write their values by their `name`, through [`useField()`](custom-components#writing-a-custom-field). This page explains when a field's changes reach the server, and what the user sees when a request fails.

## When changes are sent

A field reports each change through `useField()`. Call `setValue()` as the user types, `commit()` when they choose a value, and `blurred()` when they leave the field. The form keeps the changes until a request sends them, so the server runs their hooks in the order of their last change. A change the user undid before it was sent isn't sent.

A field whose `live` prop isn't `null` sends the form's changes at once, and the form renders again:

- As the user types, once they stop for `live.debounce` milliseconds, or 300 by default.
- When the user chooses a value, such as a select's, at once, or after `live.debounce` when it's set.
- With `live.onBlur`, when the user leaves the field instead.

Other fields' changes wait for the next live field, writing method or submit. The form's requests run one at a time, in order. When the server's response changes a value, the form takes it unless the user has changed that value since the request was sent, so typing is never overwritten. When a list, such as a repeater's, loses items, the values inside those items go too.

## Handling failed requests

The form shows a message when a request fails:

- A `401` asks the user to sign in again, and a `403` says they aren't allowed to make these changes.
- A `419`, when the session expired, asks the user to reload the page.
- Without a response, such as when the network drops, or with a `408`, `429` or a `5xx` other than `500`, it asks the user to check their connection. The changes wait for the next request.
- Otherwise, when the server refuses the changes or a hook fails, with any other `4xx` or a `500`, the changes are dropped, so a failing hook can't block saving. A writing method refused with a `403`, `404` or `422`, such as for a disabled component, keeps them instead.

A live update fails after 30 seconds without a response, so a later change can send it again. A submit and a writing method have no timeout, since the server may still be saving.

## Keeping values out of URLs

The form never puts its values in URLs: every request is a `POST` with a JSON body, sent with the `XSRF-TOKEN` cookie as the `X-XSRF-TOKEN` header. The server treats everything the browser sends as unvalidated.
