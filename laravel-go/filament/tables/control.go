package tables

import "github.com/filamentphp/filament-laravel-go"

// Control places part of the table's interface in a custom header or footer.
type Control struct {
	filament.ComponentBase[*Control]
	kind string
}

// NewHeading displays the heading and description.
func NewHeading() *Control { return newControl("table-heading") }

// NewHeaderActions displays the actions configured with Table.HeaderActions.
func NewHeaderActions() *Control { return newControl("table-header-actions") }

// NewSearch places the table search input.
func NewSearch() *Control { return newControl("table-search") }

// NewSorting places the sort controls.
func NewSorting() *Control { return newControl("table-sorting") }

// NewGrouping places the grouping controls.
func NewGrouping() *Control { return newControl("table-grouping") }

// NewColumnManager places the column manager.
func NewColumnManager() *Control { return newControl("table-column-manager") }

// NewFilterIndicators displays the applied filter indicators.
func NewFilterIndicators() *Control { return newControl("table-filter-indicators") }

// NewSelectionIndicator displays the current selection.
func NewSelectionIndicator() *Control { return newControl("table-selection-indicator") }

// NewReorderRecordsTrigger places the action that starts or finishes reordering.
func NewReorderRecordsTrigger() *Control { return newControl("table-reorder-trigger") }

// NewReorderingIndicator displays instructions and save progress while reordering.
func NewReorderingIndicator() *Control { return newControl("table-reordering-indicator") }

// NewToolbarActions displays the actions configured with Table.ToolbarActions.
func NewToolbarActions() *Control { return newControl("table-toolbar-actions") }

// NewPagination places the table pagination controls.
func NewPagination() *Control { return newControl("table-pagination") }

// Node identifies the control to render against the surrounding table.
func (c *Control) Node() filament.Node { return filament.Node{Type: c.kind} }

func newControl(kind string) *Control {
	control := &Control{kind: kind}
	control.ComponentBase = filament.NewLeafComponentBase(control, kind)

	return control
}
