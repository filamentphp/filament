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
	grid                  filament.Prop[filament.Columns]
	contained             filament.Prop[bool]
	table                 schemas.TableColumns
	tableUsing            func(ctx *filament.Context) ([]schemas.TableColumn, error)
}

var (
	_ filament.DisplayItemComponent       = (*RepeatableEntry)(nil)
	_ filament.ItemSchemaValidator        = (*RepeatableEntry)(nil)
	_ filament.RequestItemSchemaValidator = (*RepeatableEntry)(nil)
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

// Grid arranges the items themselves, with a column count, columns per
// breakpoint or a callback returning them, which reads the collection from
// [filament.Context.EntryState]. Columns and Gap arrange each item's children.
func (e *RepeatableEntry) Grid[V int | filament.Columns | func(ctx *filament.Context) (filament.Columns, error)](columns V) *RepeatableEntry {
	switch columns := any(columns).(type) {
	case int:
		e.grid = filament.NewProp[filament.Columns](filament.NewColumns(columns))
	case filament.Columns:
		e.grid = filament.NewProp[filament.Columns](filament.NewColumns(columns))
	default:
		e.grid = filament.NewProp[filament.Columns](columns)
	}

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

// Table displays one column per immediate item component, including hidden
// ones, from a list or a callback returning one. Nil returns to the list layout.
func (e *RepeatableEntry) Table[V []schemas.TableColumn | func(ctx *filament.Context) ([]schemas.TableColumn, error)](columns V) *RepeatableEntry {
	e.table, e.tableUsing = nil, nil
	switch columns := any(columns).(type) {
	case []schemas.TableColumn:
		e.table = schemas.NewTableColumns(columns)
	case func(ctx *filament.Context) ([]schemas.TableColumn, error):
		e.tableUsing = columns
	}

	return e
}

// ValidateItemSchema checks fixed table headings against the item schema.
func (e *RepeatableEntry) ValidateItemSchema(componentCount int) error {
	return e.table.ValidateItemSchema(componentCount)
}

// ValidateRequestItemSchema checks the headings from a table callback against each item schema.
func (e *RepeatableEntry) ValidateRequestItemSchema(ctx *filament.Context, componentCount int) error {
	if e.tableUsing == nil {
		return nil
	}
	table, err := e.resolveTable(ctx)
	if err != nil {
		return err
	}

	return table.ValidateItemSchema(componentCount)
}

// LocalItemSupport requires a direct preview without replacement rows.
func (e *RepeatableEntry) LocalItemSupport() filament.LocalItemSupport {
	limit, fixed := e.maxItemsForProcessing.Value()
	if !fixed || e.state != nil || e.fallback != nil || e.tableUsing != nil || e.HasEntryCallbacks() || filament.HasCallbacks(e.contained, e.grid) {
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
	// The grid callback reads the collection, as the entry's other presentation callbacks do.
	grid, err := e.grid.Resolve(e.EntryValueContext(ctx, items.EntryState()))
	if err != nil {
		return filament.DisplayItems{}, err
	}
	if items.Columns, err = checkedColumns(grid); err != nil {
		return filament.DisplayItems{}, fmt.Errorf("filament: repeatable entry %q grid: %w", e.EntryName(), err)
	}

	return items, nil
}

// checkedColumns validates columns from a callback, reporting invalid counts
// and breakpoints as an error instead of panicking during the request.
func checkedColumns(columns filament.Columns) (checked filament.Columns, err error) {
	if len(columns) == 0 {
		return nil, nil
	}
	defer func() {
		if recovered := recover(); recovered != nil {
			err = fmt.Errorf("%v", recovered)
		}
	}()

	return filament.NewColumns(columns), nil
}

// Node returns the entry's type.
func (e *RepeatableEntry) Node() filament.Node { return filament.Node{Type: "repeatable-entry"} }

// ItemType selects the renderer for each read-only item.
func (e *RepeatableEntry) ItemType() string { return "repeatable-item" }

// Render returns the entry's presentation without sending its records to the browser.
func (e *RepeatableEntry) Render(ctx *filament.Context) (filament.Node, error) {
	props, err := e.EntryLabelProps(ctx)
	if err != nil {
		return filament.Node{}, err
	}
	props["contained"] = e.contained
	table, err := e.resolveTable(ctx)
	if err != nil {
		return filament.Node{}, err
	}
	props["table"] = nil
	if len(table) > 0 {
		props["table"] = table
	}

	return filament.Node{Type: "repeatable-entry", Props: props}, nil
}

func (e *RepeatableEntry) resolveTable(ctx *filament.Context) (schemas.TableColumns, error) {
	if e.tableUsing == nil {
		return e.table, nil
	}
	columns, err := e.tableUsing(ctx.Clone())
	if err != nil {
		return nil, err
	}

	return schemas.NewTableColumns(columns), nil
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
