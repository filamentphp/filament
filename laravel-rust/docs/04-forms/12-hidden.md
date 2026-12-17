---
title: Hidden
---

## Introduction

Use `Hidden::new()` to submit a value without displaying a control:

```rust
use filament::forms::Hidden;

Hidden::new("token")
    .required(true)
```

Users can read and change this value in the browser. Validate it on the server and don't use it to store sensitive or read-only information.
