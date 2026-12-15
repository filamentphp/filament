---
title: Custom entries
---

## Introduction

You may build your own infolist entries with a Go type and a React renderer.

## Creating a custom entry

Embed `filament.EntryBase` in a [custom component](../schemas/custom-components) and add your props to the map from `EntryProps(ctx)`. This keeps the resolved value, label and other presentation settings. Call `EntryProps()` once from `Render()`, and read `ctx.EntryState()` afterwards if a new setting needs the value, rather than resolving it again:

```go
import "github.com/filamentphp/filament-laravel-go"

type Score struct {
	filament.EntryBase[*Score]
	maximum filament.Prop[int]
}

var _ filament.Component = (*Score)(nil)

var _ filament.Renderer = (*Score)(nil)

func NewScore(name string) *Score {
	entry := &Score{maximum: filament.NewProp[int](10)}
	entry.EntryBase = filament.NewEntryBase(entry, name)

	return entry
}

func (s *Score) Maximum[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](maximum V) *Score {
	s.maximum = filament.NewProp[int](maximum)

	return s
}

func (s *Score) Node() filament.Node {
	return filament.Node{Type: "score"}
}

func (s *Score) Render(ctx *filament.Context) (filament.Node, error) {
	props, err := s.EntryProps(ctx)
	if err != nil {
		return filament.Node{}, err
	}
	props["maximum"] = s.maximum

	return filament.Node{Type: "score", Props: props}, nil
}

NewScore("rating").
	State(4).
	Maximum(5)
```

Register the matching [React renderer for `score`](../../../ui/docs/05-custom-entries.md#creating-a-custom-entry). It extends `EntryProps` with `maximum` and uses `Entry` to render the common settings, slots and children. Custom entries support the same keys, visibility and [component methods](../schemas/custom-components#adding-server-methods) as other schema components. Custom prop callbacks can read `ctx.EntryState()` too.

By default, an entry's state must be a scalar. Implement `filament.EntryStateNormalizer` to convert the state on the server before rendering, such as to accept a list or a `time.Time`. If `DisplaysStateInBrowser()` returns `false`, the value only updates on a server render.
