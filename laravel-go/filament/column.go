package filament

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strconv"
	"strings"

	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/str"
)

// Column displays a scalar cell. Embed [ColumnBase] and optionally override
// Props to send additional settings to a custom renderer.
type Column interface {
	ColumnLayout
	columnBase() *columnSettings
	headingBase() *headingSettings
	Props(ctx *Context, state any) (map[string]any, error)
}

// itemColumn builds its own cell from the state, such as a text column that
// formats each item of a list. The table checks every displayed state. A
// cell that sends items without a state shows the placeholder when its value,
// or every item of its list, is blank.
type itemColumn interface {
	CellProps(ctx *Context, state any, options []SelectOption) (map[string]any, error)
}

// ColumnState returns the unformatted value in a column callback, or the
// current item in an item callback. Editable controls use the displayed
// value for Disabled, Authorize, tooltips and attributes, and the submitted
// value for update hooks.
func (c *Context) ColumnState() any { return cloneValue(c.where.columnState) }

// ColumnRecord returns the row a column's cell displays in its presentation
// callbacks, with the attributes the column reads, or a zero Record
// elsewhere. Use [ColumnBase.Requires] to read other attributes of a
// resource's model.
func (c *Context) ColumnRecord() Record {
	if c.where.columnRecord == nil {
		return Record{}
	}
	record := *c.where.columnRecord
	record.Attributes, _ = cloneValue(record.Attributes).(map[string]any)

	return record
}

type columnSettings struct {
	*Attribute
	kind                   string
	label                  Prop[string]
	toggleable             Prop[bool]
	toggledHiddenByDefault Prop[bool]
	state                  func(*Context, Record) (any, error)
	stateCallback          bool
	fallback               func(*Context, Record) (any, error)
	fallbackCallback       bool
	placeholder            Prop[string]
	format                 func(*Context, any) (any, error)
	requires               Prop[[]string]
	aggregate              *columnAggregate
	sortQuery              any
	search                 columnSearch
	splitIndividual        func(context.Context) (bool, error)
	url                    func(*Context, Record) (string, error)
	openURLInNewTab        func(*Context, Record) (bool, error)
	action                 actionComponent
	clickDisabled          func(*Context, Record) (bool, error)
	verticalAlignment      Prop[VerticalAlignment]
	width                  Prop[string]
	headerTooltip          Prop[string]

	attributeCase HasAttribute
}

type columnSearch struct {
	enabled    func(context.Context) (bool, error)
	columns    []string
	query      any
	individual bool
	global     bool
}

type columnAggregate struct {
	operation            string
	relationship, column Prop[string]
	condition            any
}

type aggregateCondition[T any] = func(ctx *Context, query *model.Builder[T]) *model.Builder[T]

type aggregateName interface {
	string | func(*Context) (string, error)
}

// ColumnBase binds a column to its named attribute unless State is set.
type ColumnBase[Self any] struct {
	columnCore[Self]
}

// columnCore holds the settings that editable columns share. Only
// [ColumnBase] makes cells clickable, since an editable cell keeps its
// control's own click.
type columnCore[Self any] struct {
	columnLayoutBase[Self]
	columnHeading[Self]
	settings columnSettings
}

type cellFlag interface {
	bool | func(ctx *Context, record Record) (bool, error)
}

// NewColumnBase uses kind as the registered cell type and derives a label from name.
func NewColumnBase[Self any](self Self, kind, name string) ColumnBase[Self] {
	label := defaultLabel(str.BeforeLast(name, "."))
	if strings.TrimSpace(kind) == "" || strings.TrimSpace(label) == "" {
		panic("filament: a table column needs a type and name")
	}

	return ColumnBase[Self]{columnCore[Self]{
		columnLayoutBase: columnLayoutBase[Self]{self: self},
		columnHeading:    columnHeading[Self]{owner: self},
		settings:         columnSettings{kind: kind, Attribute: NewAttribute(name), label: fixed(label)},
	}}
}

// URL opens a trusted destination when the cell is clicked, instead of the
// row's URL or action. An empty text leaves that record's cell without a link.
func (c *ColumnBase[Self]) URL[V string | func(ctx *Context, record Record) (string, error)](url V) Self {
	c.settings.url = cellSetting[string](url)

	return c.self
}

// OpenURLInNewTab sets whether the cell's URL opens in a new tab.
func (c *ColumnBase[Self]) OpenURLInNewTab[V cellFlag](condition V) Self {
	c.settings.openURLInNewTab = cellSetting[bool](condition)

	return c.self
}

// Action runs an actions.Action for the row's record when the cell is
// clicked, instead of the row's URL or action. A URL takes precedence.
func (c *ColumnBase[Self]) Action(action actionComponent) Self {
	if nilResourceDefinition(action) {
		panic("filament: a column action cannot be nil")
	}
	c.settings.action = action

	return c.self
}

// DisabledClick stops the cell from opening its URL, running its action or
// triggering the row's.
func (c *ColumnBase[Self]) DisabledClick[V cellFlag](condition V) Self {
	c.settings.clickDisabled = cellSetting[bool](condition)

	return c.self
}

func cellSetting[T any](value any) func(*Context, Record) (T, error) {
	if callback, ok := value.(func(*Context, Record) (T, error)); ok {
		if callback == nil {
			panic("filament: a cell setting takes a callback, not nil")
		}

		return callback
	}
	fixedValue := value.(T)

	return func(*Context, Record) (T, error) { return fixedValue, nil }
}

// Label changes the column heading. The server works out an [Expression].
func (c *columnCore[Self]) Label[V string | func(*Context) (string, error) | Expression[string]](label V) Self {
	c.settings.label = NewProp[string](label)

	return c.self
}

// Toggleable lets users hide or show this column and resets its default to visible.
func (c *columnCore[Self]) Toggleable[V bool | func(*Context) (bool, error) | Expression[bool]](condition V) Self {
	c.settings.toggleable = NewProp[bool](condition)
	c.settings.toggledHiddenByDefault = Prop[bool]{}

	return c.self
}

// ToggledHiddenByDefault hides a toggleable column until the user shows it.
func (c *columnCore[Self]) ToggledHiddenByDefault[V bool | func(*Context) (bool, error) | Expression[bool]](condition V) Self {
	c.settings.toggledHiddenByDefault = NewProp[bool](condition)

	return c.self
}

// AttributeCase returns the case the column was built from, such as by
// tables.NewTextColumnFromAttribute, or nil for a column made with a name.
func (c *columnCore[Self]) AttributeCase() HasAttribute {
	return publicAttributeCase(c.settings.attributeCase)
}

// Sortable allows sorting by this binding or by the given model columns in order.
func (c *columnCore[Self]) Sortable[V bool | []string | func(context.Context) (bool, error)](condition V) Self {
	c.settings.sortQuery = nil
	if columns, ok := any(condition).([]string); ok {
		if len(columns) == 0 || slices.ContainsFunc(columns, func(name string) bool {
			return strings.TrimSpace(name) == "" || strings.Contains(name, ".")
		}) {
			panic("filament: expected one or more sort columns on the model")
		}
		c.settings.sortQuery = slices.Clone(columns)
		c.settings.Sortable(true)
	} else {
		c.settings.sortable = resourceSetting[bool](condition)
	}

	return c.self
}

// SortableQuery orders the filtered models when this column is selected.
// Call Sortable first to make the sort conditional.
func (c *columnCore[Self]) SortableQuery[T any](query func(ctx context.Context, query *model.Builder[T], direction db.Direction) *model.Builder[T]) Self {
	if query == nil {
		panic("filament: SortableQuery takes a callback, not nil")
	}
	c.settings.sortQuery = query

	return c.self
}

// Searchable searches this column globally by default, optionally using other model fields.
func (c *columnCore[Self]) Searchable[V bool | func(context.Context) (bool, error) | string | []string](condition V) Self {
	search := columnSearch{global: true, enabled: resourceSetting[bool](true)}
	switch value := any(condition).(type) {
	case string:
		search.columns = []string{value}
	case []string:
		search.columns = append([]string{}, value...)
	default:
		search.enabled = resourceSetting[bool](condition)
	}
	c.settings.search = search

	return c.self
}

// SearchableQuery matches each term with a grouped alternative instead of matching fields.
func (c *columnCore[Self]) SearchableQuery[T any](query searchQuery[T]) Self {
	if query == nil {
		panic("filament: SearchableQuery takes a callback, not nil")
	}
	c.searchSettings().query = query

	return c.self
}

// SearchableIsIndividual offers a separate search input for this column.
func (c *columnCore[Self]) SearchableIsIndividual(condition bool) Self {
	c.searchSettings().individual = condition

	return c.self
}

// SearchableIsGlobal controls whether global searches include this searchable column.
func (c *columnCore[Self]) SearchableIsGlobal(condition bool) Self {
	c.searchSettings().global = condition

	return c.self
}

// SplitIndividualSearchTerms overrides the table's term splitting for this input only.
func (c *columnCore[Self]) SplitIndividualSearchTerms[V bool | func(context.Context) (bool, error)](condition V) Self {
	c.settings.splitIndividual = resourceSetting[bool](condition)

	return c.self
}

// WithoutSplitIndividualSearchTerms restores the table's term splitting.
func (c *columnCore[Self]) WithoutSplitIndividualSearchTerms() Self {
	c.settings.splitIndividual = nil

	return c.self
}

// State replaces the binding with a fixed value or a callback on the projected record.
func (c *columnCore[Self]) State(state any) Self {
	c.settings.aggregate = nil
	c.settings.state, c.settings.stateCallback = columnStateSetting(c.self, state, "state")

	return c.self
}

// Default displays a fixed value, or a callback's value for the projected
// record, when the record's value is nil, blank text or an empty list.
// Sorting, searching and filtering still use the record's value.
func (c *columnCore[Self]) Default(state any) Self {
	c.settings.fallback, c.settings.fallbackCallback = columnStateSetting(c.self, state, "default")

	return c.self
}

// Placeholder sets the text shown while the cell has no value, without
// changing it. Blank text shows none.
func (c *columnCore[Self]) Placeholder[V string | func(ctx *Context) (string, error) | Expression[string]](placeholder V) Self {
	c.settings.placeholder = NewProp[string](placeholder)

	return c.self
}

// VerticalAlignment aligns every cell of the column within its row, once for
// the whole table. Cells are centered by default.
func (c *columnCore[Self]) VerticalAlignment[V VerticalAlignment | func(ctx *Context) (VerticalAlignment, error)](alignment V) Self {
	c.settings.verticalAlignment = NewProp[VerticalAlignment](alignment)

	return c.self
}

// VerticallyAlignStart aligns the cells to the top of their row.
func (c *columnCore[Self]) VerticallyAlignStart() Self {
	return c.VerticalAlignment(VerticalAlignmentStart)
}

// VerticallyAlignCenter centers the cells in their row, as by default.
func (c *columnCore[Self]) VerticallyAlignCenter() Self {
	return c.VerticalAlignment(VerticalAlignmentCenter)
}

// VerticallyAlignEnd aligns the cells to the bottom of their row.
func (c *columnCore[Self]) VerticallyAlignEnd() Self {
	return c.VerticalAlignment(VerticalAlignmentEnd)
}

// Width sets the heading's width as a CSS length such as "6rem", or in
// pixels for an int. Blank text removes it. A column with a width doesn't grow.
func (c *columnCore[Self]) Width[V int | string | func(ctx *Context) (int, error) | func(ctx *Context) (string, error)](width V) Self {
	switch width := any(width).(type) {
	case int:
		c.settings.width = fixed(strconv.Itoa(width) + "px")
	case func(*Context) (int, error):
		pixels := NewProp[int](width)
		c.settings.width = NewProp[string](func(ctx *Context) (string, error) {
			value, err := pixels.Resolve(ctx)

			return strconv.Itoa(value) + "px", err
		})
	default:
		c.settings.width = NewProp[string](width)
	}

	return c.self
}

// HeaderTooltip sets plain text shown when the user hovers over or focuses
// the heading. Blank text removes it.
func (c *columnCore[Self]) HeaderTooltip[V string | func(ctx *Context) (string, error)](tooltip V) Self {
	c.settings.headerTooltip = NewProp[string](tooltip)

	return c.self
}

// ColumnValueContext returns a copy of ctx whose [Context.ColumnState]
// returns value, for presentation callbacks that run for one item of a list.
func (c *columnCore[Self]) ColumnValueContext(ctx *Context, value any) *Context {
	scope := *ctx
	scope.where.columnState = value

	return &scope
}

func columnStateSetting(column, state any, name string) (func(*Context, Record) (any, error), bool) {
	if callback, ok := state.(func(*Context, Record) (any, error)); ok {
		if callback == nil {
			panic("filament: expected a column " + name + " callback, not nil")
		}

		return callback, true
	}
	if !validColumnState(column, state) {
		panic("filament: column " + name + " must be scalar, nil or a record callback")
	}

	return func(*Context, Record) (any, error) { return state, nil }, false
}

// Requires adds readable inputs to this column's record only.
func (c *columnCore[Self]) Requires[V requiredInput](attributes ...V) Self {
	c.settings.requires = requiredAttributes(attributes)

	return c.self
}

// WithoutRequires removes this column's additional inputs.
func (c *columnCore[Self]) WithoutRequires() Self {
	c.settings.requires = Prop[[]string]{}

	return c.self
}

// WithoutAggregate removes the summary and restores the named binding.
func (c *columnCore[Self]) WithoutAggregate() Self {
	c.settings.aggregate = nil

	return c.self
}

// Counts displays the number of related records.
func (c *columnCore[Self]) Counts[R aggregateName](relationship R) Self {
	return c.aggregate("count", relationship, "")
}

// Exists displays whether any related record exists.
func (c *columnCore[Self]) Exists[R aggregateName](relationship R) Self {
	return c.aggregate("exists", relationship, "")
}

// Sum displays the sum of a related column.
func (c *columnCore[Self]) Sum[R, C aggregateName](relationship R, column C) Self {
	return c.aggregate("sum", relationship, column)
}

// Avg displays the average of a related column.
func (c *columnCore[Self]) Avg[R, C aggregateName](relationship R, column C) Self {
	return c.aggregate("avg", relationship, column)
}

// Min displays the minimum of a related column.
func (c *columnCore[Self]) Min[R, C aggregateName](relationship R, column C) Self {
	return c.aggregate("min", relationship, column)
}

// Max displays the maximum of a related column.
func (c *columnCore[Self]) Max[R, C aggregateName](relationship R, column C) Self {
	return c.aggregate("max", relationship, column)
}

// CountsWhere counts the related records matching the condition.
func (c *columnCore[Self]) CountsWhere[R aggregateName, T any](relationship R, condition aggregateCondition[T]) Self {
	c.Counts(relationship)
	return c.where(condition)
}

// ExistsWhere checks whether a related record matches the condition.
func (c *columnCore[Self]) ExistsWhere[R aggregateName, T any](relationship R, condition aggregateCondition[T]) Self {
	c.Exists(relationship)
	return c.where(condition)
}

// SumWhere totals a column of the matching related records.
func (c *columnCore[Self]) SumWhere[R, C aggregateName, T any](relationship R, column C, condition aggregateCondition[T]) Self {
	c.Sum(relationship, column)
	return c.where(condition)
}

// AvgWhere averages a column of the matching related records.
func (c *columnCore[Self]) AvgWhere[R, C aggregateName, T any](relationship R, column C, condition aggregateCondition[T]) Self {
	c.Avg(relationship, column)
	return c.where(condition)
}

// MinWhere shows the lowest value among the matching related records.
func (c *columnCore[Self]) MinWhere[R, C aggregateName, T any](relationship R, column C, condition aggregateCondition[T]) Self {
	c.Min(relationship, column)
	return c.where(condition)
}

// MaxWhere shows the highest value among the matching related records.
func (c *columnCore[Self]) MaxWhere[R, C aggregateName, T any](relationship R, column C, condition aggregateCondition[T]) Self {
	c.Max(relationship, column)
	return c.where(condition)
}

func (c *columnCore[Self]) where[T any](condition aggregateCondition[T]) Self {
	c.settings.aggregate.constrain(condition)
	return c.self
}

func (a *columnAggregate) constrain[T any](condition aggregateCondition[T]) {
	if condition == nil {
		panic("filament: an aggregate condition needs a callback")
	}
	a.condition = condition
}

func (c *columnCore[Self]) aggregate[R, C aggregateName](operation string, relationship R, column C) Self {
	c.settings.state = nil
	c.settings.stateCallback = false
	c.settings.aggregate = &columnAggregate{operation: operation, relationship: NewProp[string](relationship), column: NewProp[string](column)}

	return c.self
}

// headerProps adds the heading and cell settings shared by every record,
// leaving defaults out.
func headerProps(ctx *Context, column Column, props map[string]any) error {
	settings := column.columnBase()
	if err := column.headingBase().props(ctx, props); err != nil {
		return err
	}
	verticalAlignment, err := settings.verticalAlignment.Resolve(ctx)
	if err != nil {
		return err
	}
	switch verticalAlignment {
	case "", VerticalAlignmentCenter:
	case VerticalAlignmentStart, VerticalAlignmentEnd:
		props["verticalAlignment"] = verticalAlignment
	default:
		return fmt.Errorf("filament: unsupported column vertical alignment %q", verticalAlignment)
	}
	width, err := settings.width.Resolve(ctx)
	if err != nil {
		return err
	}
	if strings.TrimSpace(width) != "" {
		props["width"] = width
	} else if grow := column.layoutBase().grow; grow != nil {
		growing, err := grow.Resolve(ctx)
		if err != nil {
			return err
		}
		if growing {
			props["grow"] = true
		}
	}
	tooltip, err := settings.headerTooltip.Resolve(ctx)
	if err != nil {
		return err
	}
	if strings.TrimSpace(tooltip) != "" {
		props["headerTooltip"] = tooltip
	}

	return nil
}

func (c *columnSettings) bound() bool {
	return c.state == nil && c.aggregate == nil && !strings.Contains(c.name, ".")
}

// Bare search and sort fields on a related column belong to its relationship.
func (c *columnSettings) mappedName(name string) string {
	if relation, _, related := strings.Cut(c.name, "."); related && c.state == nil && c.aggregate == nil && !strings.Contains(name, ".") {
		return relation + "." + name
	}

	return name
}

// FormatStateUsing changes only the displayed value, not its source or ordering.
func (c *columnCore[Self]) FormatStateUsing(format func(ctx *Context, state any) (any, error)) Self {
	if format == nil {
		panic("filament: FormatStateUsing takes a callback, not nil")
	}
	c.settings.format = format

	return c.self
}

// Props receives the formatted Go value. The table sends state separately.
func (c *columnCore[Self]) Props(*Context, any) (map[string]any, error) { return nil, nil }

func (c *columnCore[Self]) columnBase() *columnSettings { return &c.settings }

func (c *columnCore[Self]) searchSettings() *columnSearch {
	if c.settings.search.enabled == nil {
		c.Searchable(true)
	}

	return &c.settings.search
}

// fromAttribute copies the label and sortability as Label and Sortable would,
// and gives the resource attribute the column binds the case's decisions.
func (c *columnCore[Self]) fromAttribute(attributeCase HasAttribute, attribute *Attribute) {
	c.settings.attributeCase = attributeCase
	c.settings.Attribute.attributeCase = attributeCase
	if attribute.label != nil {
		c.settings.label = *attribute.label
	}
	if attribute.sortable != nil {
		c.settings.sortable = attribute.sortable
	}
}

func (c *columnSettings) cell(ctx *Context, column Column, record Record, options []SelectOption) (wireNode, error) {
	state := record.Attributes[c.name]
	var err error
	if c.state != nil {
		record.Attributes = cloneValue(record.Attributes).(map[string]any)
		state, err = c.state(ctx.Clone(), record)
		if err != nil {
			return wireNode{}, err
		}
	}
	if c.fallback != nil && blank(state) {
		if state, err = c.fallback(ctx.Clone(), record); err != nil {
			return wireNode{}, err
		}
	}
	here := *ctx
	here.where.columnState = state
	here.where.columnRecord = &record
	var props map[string]any
	presenter, presents := column.(itemColumn)
	if presents {
		if props, err = presenter.CellProps(here.Clone(), state, options); err != nil {
			return wireNode{}, err
		}
		if err := checkCellStates(column, props); err != nil {
			return wireNode{}, err
		}
	} else {
		if c.format != nil {
			state, err = c.format(here.Clone(), cloneValue(state))
			if err != nil {
				return wireNode{}, err
			}
		}
		state = columnDisplayValue(state)
		wireState, ok := columnWireState(column, state)
		if !ok {
			return wireNode{}, errors.New("filament: table cells must display a scalar or nil")
		}
		extra, err := column.Props(here.Clone(), state)
		if err != nil {
			return wireNode{}, err
		}
		props = make(map[string]any, len(extra)+2)
		maps.Copy(props, extra)
		props["state"] = wireState
	}
	// A text column sends nil only for a missing value, not for a value its format empties.
	_, isList := props["items"]
	missing := (props["state"] == nil || !presents && blank(props["state"])) && !isList
	if _, hasState := props["state"]; presents && !hasState {
		// A cell of items without a state, such as an icon column's, is
		// missing only when its value is, not when it leaves out every item,
		// unless the column shows its placeholder whenever it has no items,
		// as an image column does when none of its files can be shown.
		missing = blankCell(state)
		if column, ok := column.(interface{ PlaceholderWithoutItems() bool }); ok && column.PlaceholderWithoutItems() {
			items, _ := props["items"].([]map[string]any)
			missing = len(items) == 0
		}
	}
	if missing {
		placeholder, err := c.placeholder.Resolve(here.Clone())
		if err != nil {
			return wireNode{}, err
		}
		if strings.TrimSpace(placeholder) != "" {
			props["placeholder"] = placeholder
		}
	}

	return wireNode{Type: c.kind, Props: props}, nil
}

// checkCellStates checks the state of a cell and of each of its items that
// has one, as an image column's items don't. HTML is the only text that isn't
// a scalar.
func checkCellStates(column Column, props map[string]any) error {
	check := func(item map[string]any) error {
		if _, hasState := item["state"]; !hasState {
			return nil
		}
		if _, isHTML := item["state"].(HTMLString); isHTML {
			return nil
		}
		value, ok := columnWireState(column, columnDisplayValue(item["state"]))
		if !ok {
			return errors.New("filament: table cells must display a scalar or nil")
		}
		item["state"] = value

		return nil
	}
	if items, ok := props["items"].([]map[string]any); ok {
		for _, item := range items {
			if err := check(item); err != nil {
				return err
			}
		}
	}
	if _, ok := props["state"]; !ok {
		return nil
	}

	return check(props)
}

// blankCell reports whether a value, or every item of a list, is blank.
func blankCell(state any) bool {
	state = columnDisplayValue(state)
	list := reflect.ValueOf(state)
	if list.Kind() != reflect.Slice && list.Kind() != reflect.Array {
		return blank(state)
	}
	for index := range list.Len() {
		if !blank(columnDisplayValue(list.Index(index).Interface())) {
			return false
		}
	}

	return true
}

func columnDisplayValue(state any) any {
	value := reflect.Indirect(reflect.ValueOf(state))
	if !value.IsValid() {
		return nil
	}

	return value.Interface()
}

func validColumnState(column, state any) bool {
	list := reflect.ValueOf(state)
	if _, ok := column.(itemColumn); ok && (list.Kind() == reflect.Slice || list.Kind() == reflect.Array) {
		for index := range list.Len() {
			if _, valid := columnWireState(column, list.Index(index).Interface()); !valid {
				return false
			}
		}

		return true
	}
	_, ok := columnWireState(column, state)

	return ok
}

func columnWireState(column, state any) (any, bool) {
	if normalizer, ok := column.(interface{ NormalizeColumnState(any) any }); ok {
		state = normalizer.NormalizeColumnState(state)
	}

	return entryWireState(state)
}
