package filament

import (
	"maps"
	"slices"
)

// TableFilters places a set of filter controls in a table header or footer.
type TableFilters struct {
	ComponentBase[*TableFilters]

	names         []string
	layout        FiltersLayout
	columns       Columns
	triggerAction func(*Context, *Action) (*Action, error)
}

// NewTableFilters displays the named filters inline, or all remaining filters without names.
func NewTableFilters(names ...string) *TableFilters {
	filters := &TableFilters{names: slices.Clone(names)}
	filters.ComponentBase = NewLeafComponentBase(filters, "table filters")

	return filters
}

// Dropdown opens these filters in a dropdown.
func (f *TableFilters) Dropdown() *TableFilters {
	f.layout = FiltersLayoutDropdown

	return f
}

// Modal opens these filters in a modal.
func (f *TableFilters) Modal() *TableFilters {
	f.layout = FiltersLayoutModal

	return f
}

// WithoutLayout restores the inline controls.
func (f *TableFilters) WithoutLayout() *TableFilters {
	f.layout = ""

	return f
}

// Columns updates individual breakpoints. An integer sets the count from lg up.
func (f *TableFilters) Columns[V int | Columns](columns V) *TableFilters {
	next := filterColumns(columns)
	if f.columns == nil {
		f.columns = next
	} else {
		maps.Copy(f.columns, next)
	}

	return f
}

// WithoutColumns restores the table's column settings.
func (f *TableFilters) WithoutColumns() *TableFilters {
	f.columns = nil

	return f
}

// TriggerAction customizes this button after the table has configured it.
func (f *TableFilters) TriggerAction[V tableTriggerCustomizer](configure V) *TableFilters {
	if configure == nil {
		panic("filament: use WithoutTriggerAction to remove the callback")
	}
	f.triggerAction = tableTriggerCallback(configure)

	return f
}

// WithoutTriggerAction restores the table's trigger for this set of filters.
func (f *TableFilters) WithoutTriggerAction() *TableFilters {
	f.triggerAction = nil

	return f
}

// Node identifies the filter controls.
func (f *TableFilters) Node() Node { return Node{Type: "table-filters"} }

// Render describes the placement without duplicating the table's filter fields.
func (f *TableFilters) Render(ctx *Context) (Node, error) {
	props := map[string]any{}
	if f.names != nil {
		props["names"] = f.names
	}
	if f.layout != "" {
		props["layout"] = f.layout
		if table := ctx.where.table; table != nil && f.triggerAction != nil {
			trigger, err := table.renderFiltersTrigger(ctx, f.triggerAction)
			if err != nil {
				return Node{}, err
			}
			props["triggerAction"] = trigger
		}
	}
	if f.columns != nil {
		props["columns"] = f.columns
	}

	return Node{Type: "table-filters", Props: props}, nil
}
