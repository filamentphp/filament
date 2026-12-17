---
title: Hidden
---

## Introduction

Use `forms.NewHidden()` to submit a value without displaying a control:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewHidden("token").
	Required(true)
```

Users can read and change this value in the browser. Validate it on the server and don't use it to store sensitive or read-only information.
