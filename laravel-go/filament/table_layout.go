package filament

// RowLoop describes a record's position on its page. In an explicit layout it
// describes the top-level child instead, with the record's position in Parent.
type RowLoop struct {
	Index, Iteration, Count, Remaining int
	First, Last, Even, Odd             bool
	Depth                              int
	Parent                             *RowLoop
}

type tableLayoutContext struct {
	table  *Table
	record *Record
	loop   *RowLoop
}

// RowLoop is nil for table-wide settings and direct column updates.
func (c *Context) RowLoop() *RowLoop {
	if layout := c.where.tableLayout; layout != nil && layout.loop != nil {
		loop := *layout.loop
		if loop.Parent != nil {
			loop.Parent = new(*loop.Parent)
		}

		return &loop
	}

	return nil
}

// Table returns the table being configured in a column layout callback.
func (c *Context) Table() *Table {
	if layout := c.where.tableLayout; layout != nil {
		return layout.table.clone()
	}

	return nil
}

// StackedOnMobile stacks ordinary cells with their labels on small screens.
func (t *Table) StackedOnMobile[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.stackedOnMobile = NewProp[bool](condition)

	return t
}

// HasColumnsLayout reports whether Columns includes an explicit layout group.
func (t *Table) HasColumnsLayout() bool { return t.hasColumnsLayout }

// The tree captures the same fixed list of leaves used for query bindings.
type tableLayout []struct {
	settings *columnLayoutSettings
	name     string
	children tableLayout
}

func (t *Table) registerColumns(components []ColumnLayout, seen map[string]bool, ancestors map[*columnGroup]bool) tableLayout {
	layout := make(tableLayout, len(components))
	for index, component := range components {
		if nilResourceDefinition(component) {
			panic("filament: a table column cannot be nil")
		}
		if _, ok := component.(*ColumnGroup); ok {
			panic("filament: list a column group directly in the table's columns")
		}
		settings := component.layoutBase()
		layout[index].settings = settings
		if group := settings.group; group != nil {
			if ancestors[group] {
				panic("filament: a column layout cannot contain itself")
			}
			t.hasColumnsLayout = true
			ancestors[group] = true
			layout[index].children = t.registerColumns(group.children, seen, ancestors)
			delete(ancestors, group)

			continue
		}
		column, ok := component.(Column)
		if !ok || seen[column.columnBase().name] {
			panic("filament: table columns need unique names")
		}
		name := column.columnBase().name
		seen[name] = true
		layout[index].name = name
		t.columns = append(t.columns, column)
	}

	return layout
}

func (t *Table) layoutContext(ctx *Context) *Context {
	here := *ctx
	here.where.tableLayout = &tableLayoutContext{table: t}

	return &here
}

func (t *Table) rowLayoutContext(ctx *Context, selected *selectedTablePage, index int, loop *RowLoop) *Context {
	here := t.layoutContext(ctx)
	here.where.tableLayout.record = new(selected.selection.recordFor(selected.rows[index], ""))
	here.where.tableLayout.loop = loop

	return here
}

func newRowLoop(index, count int, parent *RowLoop) *RowLoop {
	depth := 1
	if parent != nil {
		depth = parent.Depth + 1
	}

	return &RowLoop{
		Index: index, Iteration: index + 1, Count: count, Remaining: count - index - 1,
		First: index == 0, Last: index == count-1, Even: index%2 == 1, Odd: index%2 == 0,
		Depth: depth, Parent: parent,
	}
}

func (c *Context) layoutChild(index, count int) *Context {
	layout := c.where.tableLayout
	if layout.loop == nil || layout.loop.Depth != 1 || !layout.table.hasColumnsLayout {
		return c
	}
	here := *c
	here.where.tableLayout = new(*layout)
	here.where.tableLayout.loop = newRowLoop(index, count, layout.loop)

	return &here
}

func (l tableLayout) hiddenColumns(ctx *Context) (map[string]bool, error) {
	hidden := map[string]bool{}
	err := l.collectHidden(ctx, hidden, false)

	return hidden, err
}

// A group hidden without a record can still show individual rows. Keep those
// columns in the cell plan, but not in table-wide search, sorts or exports.
func (l tableLayout) keepOnlyFixedHidden(hidden map[string]bool) {
	for _, item := range l {
		if value, fixed := item.settings.hidden.Value(); fixed && value {
			continue
		}
		if visible := item.settings.visible; visible != nil {
			if value, fixed := visible.Value(); fixed && !value {
				continue
			}
		}
		if item.children != nil {
			item.children.keepOnlyFixedHidden(hidden)
		} else {
			delete(hidden, item.name)
		}
	}
}

func (l tableLayout) collectHidden(ctx *Context, hidden map[string]bool, parentHidden bool) error {
	for index, item := range l {
		here := ctx.layoutChild(index, len(l))
		omit := parentHidden
		if !omit {
			var err error
			omit, err = item.settings.isHidden(here)
			if err != nil {
				return err
			}
		}
		if item.children != nil {
			if err := item.children.collectHidden(here, hidden, omit); err != nil {
				return err
			}
		} else if omit {
			hidden[item.name] = true
		}
	}

	return nil
}

func (l tableLayout) render(ctx *Context, shown map[string]bool) ([]map[string]any, error) {
	layout := make([]map[string]any, 0, len(l))
	for index, item := range l {
		here := ctx.layoutChild(index, len(l))
		var props map[string]any
		if item.children != nil {
			children, err := item.children.render(here, shown)
			if err != nil {
				return nil, err
			}
			if len(children) == 0 {
				continue
			}
			props = map[string]any{"children": children}
		} else if shown[item.name] {
			props = map[string]any{"name": item.name}
		} else {
			continue
		}
		if err := item.settings.props(here, props); err != nil {
			return nil, err
		}
		layout = append(layout, props)
	}

	return layout, nil
}
