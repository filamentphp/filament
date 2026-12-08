---
title: Authorizing users
---

## Introduction

A panel's [middleware](../panels/overview#protecting-a-panel) decides who may open the panel, and every request its components make. It doesn't decide what each user may see or change inside it. Your callbacks do that, from the request.

Filament validates each field's value against its own settings, such as a required field or a select's options. Beyond that, everything the browser sends is unvalidated input:

- The form's state, which every callback reads, and the values your submit handler receives.
- A method's arguments, and a select's search.
- A hook's old value, `ctx.Old`.

A user can send any values, call any method of a component on the page, and make any branch of a [`SchemaUsing()`](../schemas/overview#working-out-components-from-the-forms-state) callback appear.

## Reading the user from the request

Read the logged-in user through `ctx`, as you would with a request, to authorize or scope what a callback returns, such as the records a select may search. Never decide what a user may see or change from the form's state alone.

## Protecting values

Hiding or disabling a field protects its value only when the decision comes from the request:

- Hide what a user mustn't see with a fixed value or a callback, which leaves it out of the page. A component that an [expression](../schemas/expressions) hides is still sent to the browser, with everything inside it.
- Disable what a user mustn't change with a callback that reads the user's permissions. The form's state comes from the browser, so an expression, or a callback that reads the form's state, can be turned off by the user.
- Never put secrets, or values only some users may see, in an expression, since every value written into one reaches the browser.

## Checking the submission

The submit handler receives values the user chose. Check that the user may change each record and value before you save it, as you would in any controller. Return a `*web.InputError` for values the user may not choose, so their messages show under the fields.

## Checking methods

A method's arguments and the form's state come from the browser. Authorize the user from the request before you query with them, in [custom components' methods](../schemas/custom-components#adding-methods), in a select's [search](../forms/select#searching-the-server), and in its option labels, which validate the chosen values.
