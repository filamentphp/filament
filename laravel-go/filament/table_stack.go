package filament

// TableStack places children one above another.
type TableStack struct{ columnGroupBase[*TableStack] }

// NewTableStack starts a stack aligned to the start with no gap.
func NewTableStack(children ...ColumnLayout) *TableStack {
	stack := &TableStack{}
	stack.columnGroupBase = newColumnGroup(stack, "stack", children)

	return stack
}

// Space sets the gap to 1, 2, 3 or a custom class.
func (s *TableStack) Space[V int | string | func(*Context) (int, error) | func(*Context) (string, error) | func(*Context, Record) (int, error) | func(*Context, Record) (string, error)](space V) *TableStack {
	switch any(space).(type) {
	case int, func(*Context) (int, error), func(*Context, Record) (int, error):
		s.layout.group.space = layoutProp[int](space)
	default:
		s.layout.group.space = layoutProp[string](space)
	}

	return s
}

// WithoutSpace removes the gap.
func (s *TableStack) WithoutSpace() *TableStack {
	s.layout.group.space = nil

	return s
}

// Alignment sets the horizontal alignment or a custom class.
func (s *TableStack) Alignment[V Alignment | func(*Context) (Alignment, error) | func(*Context, Record) (Alignment, error)](alignment V) *TableStack {
	s.layout.group.alignment = layoutProp[Alignment](alignment)

	return s
}

// WithoutAlignment restores the default alignment.
func (s *TableStack) WithoutAlignment() *TableStack {
	s.layout.group.alignment = Prop[Alignment]{}

	return s
}

func (s *TableStack) AlignStart() *TableStack   { return s.Alignment(AlignmentStart) }
func (s *TableStack) AlignCenter() *TableStack  { return s.Alignment(AlignmentCenter) }
func (s *TableStack) AlignEnd() *TableStack     { return s.Alignment(AlignmentEnd) }
func (s *TableStack) AlignLeft() *TableStack    { return s.Alignment(AlignmentLeft) }
func (s *TableStack) AlignRight() *TableStack   { return s.Alignment(AlignmentRight) }
func (s *TableStack) AlignJustify() *TableStack { return s.Alignment(AlignmentJustify) }
func (s *TableStack) AlignBetween() *TableStack { return s.Alignment(AlignmentBetween) }
