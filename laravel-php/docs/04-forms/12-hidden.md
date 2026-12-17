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

In an ordinary form, dispatch a bubbling `input` event after changing the hidden input's value to update form state:

```js
input.value = 'updated';
input.dispatchEvent(new Event('input', { bubbles: true }));
```

The field's `live()` settings control when that update reaches the server; assigning the DOM value alone or dispatching only `change` does not update state.

[Direct forms](../panels/pages#submitting-a-form-directly) read the hidden control when submitted and do not send live updates.
