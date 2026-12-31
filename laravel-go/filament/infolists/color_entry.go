package infolists

import (
	"reflect"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/enums"
)

// ColorEntry displays a CSS color or palette as read-only swatches.
type ColorEntry struct {
	listEntry[*ColorEntry]
	copyableListEntry[*ColorEntry]

	distinctList filament.Prop[bool]
}

var _ filament.EntryStateNormalizer = (*ColorEntry)(nil)

// NewColorEntry uses name as the lookup path and the source of the default label.
func NewColorEntry(name string) *ColorEntry {
	entry := &ColorEntry{}
	entry.listEntry = newListEntry(entry, name)
	entry.copyableListEntry = copyableListEntry[*ColorEntry]{owner: entry}

	return entry
}

// NewColorEntryFromAttribute uses the attribute's name and label.
func NewColorEntryFromAttribute(attributeCase filament.HasAttribute) *ColorEntry {
	return filament.FromAttribute(attributeCase, NewColorEntry)
}

// DistinctList keeps the first occurrence of each color in a resource relationship.
func (e *ColorEntry) DistinctList[V bool | func(ctx *filament.Context) (bool, error)](distinct V) *ColorEntry {
	e.distinctList = filament.NewProp[bool](distinct)

	return e
}

// WithoutCopyableState restores copying the original color.
func (e *ColorEntry) WithoutCopyableState() *ColorEntry {
	e.copyableState = filament.Prop[string]{}
	e.hasCopyableState = false

	return e
}

// Node returns the entry's type.
func (e *ColorEntry) Node() filament.Node { return filament.Node{Type: "color-entry"} }

// LocalItemSupport lets a repeater preview colors without running server callbacks.
func (e *ColorEntry) LocalItemSupport() filament.LocalItemSupport {
	if e.HasEntryCallbacks() || !e.DisplaysStateInBrowser() || filament.HasCallbacks(e.wrap, e.copyable, e.copyMessage) {
		return filament.LocalItemSupport{}
	}

	return filament.LocalItemSupport{Component: e}
}

// DisplaysStateInBrowser excludes palettes and custom copy values that need the server.
func (e *ColorEntry) DisplaysStateInBrowser() bool {
	return e.listEntry.DisplaysStateInBrowser() && !isSet(e.separator) && !e.hasCopyableState
}

// NormalizeEntryState splits a stored string or filters a related list.
func (e *ColorEntry) NormalizeEntryState(ctx *filament.Context, state any) (any, error) {
	if _, list := state.([]any); list && e.ReadsRelatedAttribute(ctx) {
		distinct, err := e.distinctList.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		seen := map[any]bool{}

		return normalizeList(state, false, func(item any) (any, error) {
			color, err := e.normalizeScalar(item)
			if err != nil || !distinct {
				return color, err
			}
			if seen[color] {
				return nil, nil
			}
			seen[color] = true

			return color, nil
		})
	}
	state = colorValue(state)
	if text, ok := state.(string); ok && strings.TrimSpace(text) == "" {
		return nil, nil
	}
	state, err := e.separateState(ctx, state)
	if err != nil {
		return nil, err
	}

	return e.NormalizeEntryDefault(ctx, state)
}

// NormalizeEntryDefault keeps a single color intact and preserves empty swatches in a palette.
func (e *ColorEntry) NormalizeEntryDefault(_ *filament.Context, state any) (any, error) {
	kind := reflect.ValueOf(state).Kind()
	if kind != reflect.Array && kind != reflect.Slice {
		return e.normalizeScalar(colorValue(state))
	}

	return normalizeList(state, true, func(item any) (any, error) {
		color := colorValue(item)
		_, err := e.EntryWireValue(color)

		return color, err
	})
}

// Render keeps the URL and action on the whole palette, and resolves the
// tooltip and copy settings for each swatch.
func (e *ColorEntry) Render(ctx *filament.Context) (filament.Node, error) {
	props, err := e.EntryProps(ctx)
	if err != nil {
		return filament.Node{}, err
	}
	props["wrap"] = e.wrap
	state := ctx.EntryState()
	if list, ok := state.([]any); ok {
		items := make([]map[string]any, len(list))
		for index, item := range list {
			value, err := e.EntryWireValue(item)
			if err != nil {
				return filament.Node{}, err
			}
			here := e.EntryValueContext(ctx, item)
			swatch := map[string]any{"state": value, "tooltip": props["tooltip"]}
			if err := e.swatchProps(here, swatch); err != nil {
				return filament.Node{}, err
			}
			if items[index], err = prepareListItem(here, swatch); err != nil {
				return filament.Node{}, err
			}
		}
		props["items"], props["state"], props["tooltip"] = items, nil, nil
		delete(props, "emptyTooltip")
	} else if props["state"] == nil {
		props["tooltip"] = nil
	} else {
		if enums.Recognizes(state) {
			if props["state"], err = e.EntryWireState(state); err != nil {
				return filament.Node{}, err
			}
		}
		if err := e.swatchProps(ctx, props); err != nil {
			return filament.Node{}, err
		}
	}

	return filament.Node{Type: "color-entry", Props: props}, nil
}

func (e *ColorEntry) swatchProps(ctx *filament.Context, props map[string]any) error {
	copyable, err := e.copyProps(ctx, props)
	if copyable && e.hasCopyableState {
		props["copyableState"] = e.copyableState
	}

	return err
}

func colorValue(item any) any {
	if color, ok := item.(*string); ok {
		if color == nil {
			return nil
		}

		return *color
	}

	return enums.Indirect(item)
}
