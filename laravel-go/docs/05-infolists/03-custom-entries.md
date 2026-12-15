---
title: Custom entries
---

## Introduction

A custom entry displays a read-only value with your own React component. You can use the same keys, visibility settings, schemas and slots as other components.

## Creating a custom entry

Embed `EntryBase` in a [custom component](../schemas/custom-components). Call `EntryProps(ctx)` once from `Render()` to get the common props, then add your own settings. For example, a `score` entry adds a numeric `maximum`:

```go
import "github.com/filamentphp/filament-laravel-go"

type Score struct {
	filament.EntryBase[*Score]
	maximum filament.Prop[int]
}

var _ filament.Component = (*Score)(nil)

var _ filament.Renderer = (*Score)(nil)

func NewScore(name string) *Score {
	entry := &Score{maximum: filament.NewProp[int](5)}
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

Custom prop callbacks can read `ctx.EntryState()` too. You can use the same keys, visibility settings, schemas, slots and [component methods](../schemas/custom-components#adding-methods) as other components. Register `score` with the [matching React renderer](../../../ui/docs/05-custom-entries.md#creating-a-custom-entry).
