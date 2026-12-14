package infolists

import "github.com/filamentphp/filament-laravel-go"

// RepeatableEntry displays an ordinary read-only schema for each item in a collection.
type RepeatableEntry struct {
	filament.RepeatableEntryBase[*RepeatableEntry]

	contained filament.Prop[bool]
	table     []tableColumnProps
}

var _ filament.RepeatableEntry = (*RepeatableEntry)(nil)

// NewRepeatableEntry uses name as the collection path and the source of its label.
func NewRepeatableEntry(name string) *RepeatableEntry {
	entry := &RepeatableEntry{contained: filament.NewProp[bool](true)}
	entry.RepeatableEntryBase = filament.NewRepeatableEntryBase(entry, name)

	return entry
}

// Contained sets whether each item has its own container, true by default.
func (e *RepeatableEntry) Contained[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](contained V) *RepeatableEntry {
	e.contained = filament.NewProp[bool](contained)

	return e
}

// Table displays one column per immediate item component, including hidden ones.
// Pass nil to return to the list layout.
func (e *RepeatableEntry) Table(columns []TableColumn) *RepeatableEntry {
	e.table = make([]tableColumnProps, len(columns))
	for index, column := range columns {
		if column.props.Label == "" {
			panic("filament: table columns require a nonblank label")
		}
		e.table[index] = column.props
	}

	return e
}

// TableColumnCount gives the schema checker the required number of cells, or zero for a list.
func (e *RepeatableEntry) TableColumnCount() int { return len(e.table) }

// Node returns the entry's type.
func (e *RepeatableEntry) Node() filament.Node { return filament.Node{Type: "repeatable-entry"} }

// Render returns the entry's presentation without sending its records to the browser.
func (e *RepeatableEntry) Render(ctx *filament.Context) (filament.Node, error) {
	props := e.RepeatableEntryProps(ctx)
	props["contained"] = e.contained
	props["table"] = nil
	if len(e.table) > 0 {
		props["table"] = e.table
	}

	return filament.Node{Type: "repeatable-entry", Props: props}, nil
}
