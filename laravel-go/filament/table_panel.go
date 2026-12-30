package filament

// TablePanel groups children in a bordered panel.
type TablePanel struct{ columnGroupBase[*TablePanel] }

// NewTablePanel starts a panel with the given columns and nested layouts.
func NewTablePanel(children ...ColumnLayout) *TablePanel {
	panel := &TablePanel{}
	panel.columnGroupBase = newColumnGroup(panel, "panel", children)

	return panel
}
