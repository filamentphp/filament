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

Users can read and change this value in the browser. Validate it on the server and don't use it to store sensitive or read-only information.
