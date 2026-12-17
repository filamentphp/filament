---
title: Hidden
---

## Introduction

Use `Hidden::make()` to submit a value without displaying a control:

```php
use Filament\Forms\Components\Hidden;

Hidden::make('token')
    ->required();
```

Users can read and change this value in the browser. Do not store secrets in it, treat a submitted record ID as trusted, or use it to bypass server authorization checks. Validate the value and authorize access to any record it identifies on the server.

## Updating the value in the browser

In both ordinary and [direct forms](../panels/pages#submitting-a-form-directly), dispatch a bubbling `input` event after changing the hidden input's value to update form state:

```js
input.value = 'updated';
input.dispatchEvent(new Event('input', { bubbles: true }));
```

Assigning `input.value` or dispatching only `change` does not update form state. Even a direct form may submit the previous value if it was a number or boolean.

In an ordinary form, the field's [live update settings](live-updates) control when the change reaches the server. Direct forms never send live updates.

Hidden inputs cannot receive focus. If you use `live(onBlur: true)`, dispatch a bubbling `focusout` event after `input` to trigger the live update:

```js
input.dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
```
