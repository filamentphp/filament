---
title: Custom entries
---

## Introduction

You may build your own infolist entries with a Go type and a React renderer.

## Creating a custom entry

Embed `filament.EntryBase` in a [custom component](../schemas/custom-components) and add your props to the map from `EntryProps(ctx)`, which keeps the resolved value, label and other presentation settings. Call `EntryProps()` once from `Render()`, and if a new setting needs the value, read `ctx.EntryState()` afterwards instead of resolving it again:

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

func NewScoreFromAttribute(attributeCase filament.HasAttribute) *Score {
	return filament.FromAttribute(attributeCase, NewScore)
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

`filament.FromAttribute()` builds the entry from a [record attribute](../resources/attributes#building-components-from-attributes) with its label, as the built-in `…FromAttribute()` constructors do.

Register the matching [React renderer for `score`](../../../ui/docs/05-custom-entries.md#creating-a-custom-entry). It extends `EntryProps` with `maximum` and uses `Entry` to render the common settings, slots and children. Custom entries support the same keys, visibility and [component methods](../schemas/custom-components#adding-server-methods) as other schema components. Custom prop callbacks can read `ctx.EntryState()` too.

An entry's state must be a scalar unless you implement `filament.EntryStateNormalizer` to convert it on the server, such as to accept a list or a `time.Time`. If `DisplaysStateInBrowser()` returns `false`, the value only updates on a server render.

## Reusing text formatting

Embed a configured `*infolists.TextEntry` to reuse its [formatting and relationship summaries](text-entry). Override `Node()` and `Render()` to give the entry its own type, and pass its props to the [React `TextEntry` renderer](../../../ui/docs/05-custom-entries.md#reusing-text-formatting):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

type Subtotal struct {
	*infolists.TextEntry
}

var _ filament.Component = (*Subtotal)(nil)

var _ filament.Renderer = (*Subtotal)(nil)

func (s *Subtotal) Node() filament.Node {
	return filament.Node{Type: "subtotal"}
}

func (s *Subtotal) Render(ctx *filament.Context) (filament.Node, error) {
	node, err := s.TextEntry.Render(ctx)
	node.Type = s.Node().Type

	return node, err
}

&Subtotal{TextEntry: infolists.NewTextEntry("subtotal").
	Sum("orders", "total").
	Money("EUR")}
```

Configure the text entry before wrapping it. Its fluent methods return `*infolists.TextEntry`, not `*Subtotal`.

## Reusing icon settings

Embed a configured [`*infolists.IconEntry`](icon-entry) and override `Node()` and `Render()` as above to reuse its boolean icons, colors and sizes. Pass the props to the [React `IconEntry` renderer](../../../ui/docs/05-custom-entries.md#reusing-icon-settings).

## Reusing color swatches

Embed a configured [`*infolists.ColorEntry`](color-entry) and override `Node()` and `Render()` as above to reuse its palette and copy settings. Pass the props to the [React `ColorEntry` renderer](../../../ui/docs/05-custom-entries.md#reusing-color-swatches).

## Reusing image settings

Embed a configured [`*infolists.ImageEntry`](image-entry) and override `Node()` and `Render()` as above to reuse its storage, stacking and limits. Pass the props to the [React `ImageEntry` renderer](../../../ui/docs/05-custom-entries.md#reusing-image-settings).

To show images from another source, such as a media library, return their absolute `https://` URLs from `State()`, which skip the disk.
