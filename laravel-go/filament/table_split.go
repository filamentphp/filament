package filament

// TableSplit arranges children side by side.
type TableSplit struct{ columnGroupBase[*TableSplit] }

// NewTableSplit starts a row at every viewport width.
func NewTableSplit(children ...ColumnLayout) *TableSplit {
	split := &TableSplit{}
	split.columnGroupBase = newColumnGroup(split, "split", children)

	return split
}

// From stacks the children below this breakpoint.
func (s *TableSplit) From[V Breakpoint | func(*Context) (Breakpoint, error) | func(*Context, Record) (Breakpoint, error)](breakpoint V) *TableSplit {
	s.layout.group.from = layoutProp[Breakpoint](breakpoint)

	return s
}

// WithoutFrom restores a row at every viewport width.
func (s *TableSplit) WithoutFrom() *TableSplit {
	s.layout.group.from = Prop[Breakpoint]{}

	return s
}
