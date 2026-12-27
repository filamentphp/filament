---
title: Key-value entry
---

## Introduction

`infolists.NewKeyValueEntry()` displays named values, such as metadata or product details, as a table of keys and values:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

filament.NewSchema(
	infolists.NewKeyValueEntry("meta"),
).
	Subject(filament.NewMapSubject(map[string]any{
		"meta": map[string]any{
			"description":  "Filament is a collection of Laravel packages",
			"og:type":      "website",
			"og:site_name": "Filament",
		},
	}))
```

The state may be a map, whose keys display in sorted order, or a slice of rows with `key` and `value`, such as `[]map[string]any{{"key": "og:type", "value": "website"}}` or a slice of structs with those JSON names. Rows display in the order you give them, so use rows to choose the order. A list of plain values uses each position, starting at 0, as its key.

Keys and values display as plain text. `0` and `false` display as they are, a `nil` value displays as an empty cell, and a nested map or slice displays as JSON. Any other state, such as a string, fails the render.

## Customizing the column labels

The key column is labelled "Key" and the value column "Value". You may change them with `KeyLabel()` and `ValueLabel()`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewKeyValueEntry("meta").
	KeyLabel("Property name").
	ValueLabel("Property value")
```

<DynamicSetting language="go" methods="KeyLabel() ValueLabel()" expressions="browser" />

## Displaying a placeholder

An entry without values shows "No entries". You may change it with `Placeholder()`, or use `Default()` to display other values instead:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewKeyValueEntry("meta").
	Placeholder("No metadata")
```

The entry also supports the [shared entry settings](overview#presenting-the-value), such as `Label()`, `URL()`, `Tooltip()` and `Action()`, which apply to the whole table.
