package infolists

import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

// RepeatableEntry displays an ordinary read-only schema for each item in a collection.
type RepeatableEntry struct {
	filament.EntryLabelBase[*RepeatableEntry]

	state                 func(*filament.Context) (filament.DisplayItems, error)
	fallback              func(*filament.Context) (filament.DisplayItems, error)
	maxItemsForProcessing filament.Prop[int]
	grid                  filament.Columns
	contained             filament.Prop[bool]
	table                 schemas.TableColumns
}

var (
	_ filament.DisplayItemComponent = (*RepeatableEntry)(nil)
	_ filament.ItemSchemaValidator  = (*RepeatableEntry)(nil)
)

// NewRepeatableEntry uses name as the collection path and the source of its label.
func NewRepeatableEntry(name string) *RepeatableEntry {
	entry := &RepeatableEntry{
		maxItemsForProcessing: filament.NewProp[int](filament.DefaultMaxItemsForProcessing),
		contained:             filament.NewProp[bool](true),
	}
	entry.EntryLabelBase = filament.NewEntryLabelBase(entry, name)

	return entry
}

// State overrides the inherited source with a list, string-keyed map, nil or
// a callback returning (any, error). Native records remain typed subjects.
func (e *RepeatableEntry) State(state any) *RepeatableEntry {
	e.state = collectionSource(state)

	return e
}

// Default supplies the items for a missing or empty collection.
func (e *RepeatableEntry) Default(value any) *RepeatableEntry {
	e.fallback = collectionSource(value)

	return e
}

// Grid arranges the items themselves. Columns and Gap arrange each item's children.
func (e *RepeatableEntry) Grid[V int | filament.Columns](columns V) *RepeatableEntry {
	e.grid = filament.NewColumns(columns)

	return e
}

// MaxItemsForProcessing bounds the number of rows before resolving their schemas. The
// callback runs without browser state. The default is [filament.DefaultMaxItemsForProcessing].
func (e *RepeatableEntry) MaxItemsForProcessing[V int | func(ctx *filament.Context) (int, error)](count V) *RepeatableEntry {
	e.maxItemsForProcessing = filament.NewProp[int](count)

	return e
}

// Contained sets whether each item has its own container, true by default.
func (e *RepeatableEntry) Contained[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](contained V) *RepeatableEntry {
	e.contained = filament.NewProp[bool](contained)

	return e
}

// Table displays one column per immediate item component, including hidden ones.
// Pass nil to return to the list layout.
func (e *RepeatableEntry) Table(columns []schemas.TableColumn) *RepeatableEntry {
	e.table = schemas.NewTableColumns(columns)

	return e
}

// ValidateItemSchema checks table headings against the item schema.
func (e *RepeatableEntry) ValidateItemSchema(componentCount int) error {
	return e.table.ValidateItemSchema(componentCount)
}

// LocalItemSupport requires a direct preview without replacement rows.
func (e *RepeatableEntry) LocalItemSupport() filament.LocalItemSupport {
	limit, fixed := e.maxItemsForProcessing.Value()
	if !fixed || e.state != nil || e.fallback != nil || e.HasEntryCallbacks() || filament.HasCallbacks(e.contained) {
		return filament.LocalItemSupport{}
	}

	return filament.LocalItemSupport{Component: e, PreviewLimit: limit}
}

// DisplayItems resolves the collection once for the item schemas and entry props.
func (e *RepeatableEntry) DisplayItems(ctx *filament.Context) (filament.DisplayItems, error) {
	source := e.state
	if source == nil {
		source = e.EntryDisplayItems
	}
	items, err := source(ctx)
	if err != nil {
		return filament.DisplayItems{}, err
	}
	if items.Len() == 0 && e.fallback != nil {
		items, err = e.fallback(ctx)
		if err != nil {
			return filament.DisplayItems{}, err
		}
	}
	limitContext := *ctx
	limitContext.State = nil
	limit, err := e.maxItemsForProcessing.Resolve(&limitContext)
	if err != nil {
		return filament.DisplayItems{}, err
	}
	if items.Len() > limit {
		return filament.DisplayItems{}, fmt.Errorf("filament: repeatable entry %q holds %d items, more than its MaxItemsForProcessing of %d", e.EntryName(), items.Len(), limit)
	}
	items.Columns = e.grid

	return items, nil
}

// Node returns the entry's type.
func (e *RepeatableEntry) Node() filament.Node { return filament.Node{Type: "repeatable-entry"} }

// ItemType selects the renderer for each read-only item.
func (e *RepeatableEntry) ItemType() string { return "repeatable-item" }

// Render returns the entry's presentation without sending its records to the browser.
func (e *RepeatableEntry) Render(ctx *filament.Context) (filament.Node, error) {
	props := e.EntryLabelProps(ctx)
	props["contained"] = e.contained
	props["table"] = nil
	if len(e.table) > 0 {
		props["table"] = e.table
	}

	return filament.Node{Type: "repeatable-entry", Props: props}, nil
}

func collectionSource(value any) func(*filament.Context) (filament.DisplayItems, error) {
	return func(ctx *filament.Context) (filament.DisplayItems, error) {
		if callback, ok := value.(func(*filament.Context) (any, error)); ok {
			resolved, err := callback(ctx.Clone())
			if err != nil {
				return filament.DisplayItems{}, err
			}

			return filament.NewDisplayItems(resolved)
		}

		return filament.NewDisplayItems(value)
	}
}
