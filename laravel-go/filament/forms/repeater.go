package forms

import (
	"context"
	"errors"
	"fmt"
	"slices"
	"unicode"
	"unicode/utf8"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/grid"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/web"
)

// Repeater is a list of items that each hold the same fields, which the user
// adds, deletes and reorders, unless [Repeater.Addable], [Repeater.Deletable]
// or [Repeater.Reorderable] prevent it, and clones once [Repeater.Cloneable]
// allows it. Their fields stay editable either way.
//
// Each item gets a key when the form fills or the user adds it. The key follows
// the repeater's key and state path: a `name` field in the item `k3f9` of a
// `members` repeater has the state path
// `members.k3f9.name`. Callbacks inside an item read its fields with
// [filament.Context.Get], such as ctx.Get("name"), and the fields beside the repeater
// with `../../`. In ctx.State, the repeater's value is its [filament.Items]. The submit
// handler receives the items as a list in order, without their keys, and
// [Form.FillUsing] fills them from a list.
type Repeater struct {
	filament.CollectionBase[*Repeater]
	repeatingField[*Repeater]

	itemLabel       filament.Prop[string]
	hasItemLabel    bool
	compact         filament.Prop[bool]
	grid            filament.Prop[filament.Columns]
	defaultItems    filament.Prop[int]
	defaults        defaultItems
	orderColumn     string
	recordIdentity  bool
	table           schemas.TableColumns
	tableFromSchema bool
}

type repeatingCollection[Self any] interface {
	itemCollection
	CopyItem(*filament.Context, filament.Item, string) filament.Item
	ItemsFull(*filament.Context, filament.Items) (bool, error)
	HasLabelExpression() bool
}

type repeatingField[Self repeatingCollection[Self]] struct {
	self                       Self
	actionTranslations         string
	addActionLabel             filament.Prop[string]
	addBetweenActionLabel      filament.Prop[string]
	addActionAlignment         filament.Prop[filament.Alignment]
	addable                    filament.Prop[bool]
	addBetween                 filament.Prop[bool]
	deletable                  filament.Prop[bool]
	cloneable                  filament.Prop[bool]
	reorderable                filament.Prop[bool]
	hasReorderable             bool
	reorderableWithDragAndDrop filament.Prop[bool]
	reorderableWithButtons     filament.Prop[bool]
	collapsible                filament.Prop[bool]
	hasCollapsible             bool
	collapsed                  filament.Prop[bool]
	itemNumbers                filament.Prop[bool]
	itemHeaders                filament.Prop[bool]
	truncateItemLabel          filament.Prop[bool]
	labelBetweenItems          filament.Prop[string]
	itemCount                  itemCount
	invalidActions             invalidActions
}

var (
	_ filament.Field               = (*Repeater)(nil)
	_ filament.ItemSchemaValidator = (*Repeater)(nil)
)

// NewRepeater returns a repeater for the form value name, which starts with
// one empty item until [Repeater.DefaultItems] or [Repeater.Default] says
// otherwise. Until [Repeater.Label] sets one, its label comes from the name.
func NewRepeater(name string) *Repeater {
	repeater := &Repeater{}
	repeater.repeatingField = newRepeatingField(repeater, "filament-forms::components.repeater.actions.")
	repeater.CollectionBase = filament.NewCollectionBase(repeater, "repeater", name)
	fields.CollectionGuards(repeater, func(itemContext context.Context) (bool, error) {
		return repeater.deletable.Resolve(itemContext.(*filament.Context))
	}, func(ctx context.Context) (bool, error) {
		return repeater.reorderableSetting().Resolve(ctx.(*filament.Context))
	})

	return repeater.DefaultItems(1)
}

// NewRepeaterFromAttribute returns a repeater named after the case, with its
// attribute's label and rules.
func NewRepeaterFromAttribute(attributeCase filament.HasAttribute) *Repeater {
	return filament.FromAttribute(attributeCase, NewRepeater)
}

func newRepeatingField[Self repeatingCollection[Self]](self Self, translations string) repeatingField[Self] {
	return repeatingField[Self]{
		self:                       self,
		actionTranslations:         translations,
		addActionAlignment:         filament.NewProp[filament.Alignment](filament.AlignmentCenter),
		addable:                    filament.NewProp[bool](true),
		deletable:                  filament.NewProp[bool](true),
		reorderableWithDragAndDrop: filament.NewProp[bool](true),
		itemHeaders:                filament.NewProp[bool](true),
		truncateItemLabel:          filament.NewProp[bool](true),
	}
}

func (r *repeatingField[Self]) customizeAction[V actionCustomizer](method, operation string, label *filament.Prop[string], configure V) Self {
	customizeItemAction(r.self, &r.invalidActions, method, operation, label, configure)

	return r.self
}

// AddAction customizes the button beneath the items with a callback, or
// restores the default with true. The other button customizers take the same.
func (r *repeatingField[Self]) AddAction[V actionCustomizer](configure V) Self {
	return r.customizeAction("AddAction", addOperation, &r.addActionLabel, configure)
}

// AddBetweenAction customizes the button that adds an item after the current one.
func (r *repeatingField[Self]) AddBetweenAction[V actionCustomizer](configure V) Self {
	return r.customizeAction("AddBetweenAction", "addBetween", &r.addBetweenActionLabel, configure)
}

// CloneAction customizes the button that copies the current item.
func (r *repeatingField[Self]) CloneAction[V actionCustomizer](configure V) Self {
	return r.customizeAction("CloneAction", cloneOperation, nil, configure)
}

// DeleteAction customizes removal in each item's own state scope.
func (r *repeatingField[Self]) DeleteAction[V actionCustomizer](configure V) Self {
	return r.customizeAction("DeleteAction", deleteOperation, nil, configure)
}

// MoveUpAction customizes the move button disabled on the first item.
func (r *repeatingField[Self]) MoveUpAction[V actionCustomizer](configure V) Self {
	return r.customizeAction("MoveUpAction", "moveUp", nil, configure)
}

// MoveDownAction customizes the move button disabled on the last item.
func (r *repeatingField[Self]) MoveDownAction[V actionCustomizer](configure V) Self {
	return r.customizeAction("MoveDownAction", "moveDown", nil, configure)
}

// ReorderAction customizes the drag handle, which sends the new order as
// `{ "items": [keys] }`.
func (r *repeatingField[Self]) ReorderAction[V actionCustomizer](configure V) Self {
	return r.customizeAction("ReorderAction", reorderOperation, nil, configure)
}

// CollapseAction customizes the button that collapses an item. Collapsing
// happens in the browser, so the action can't open a modal.
func (r *repeatingField[Self]) CollapseAction[V actionCustomizer](configure V) Self {
	return r.customizeAction("CollapseAction", "collapse", nil, configure)
}

// ExpandAction customizes the button that expands an item, as
// [Repeater.CollapseAction] does.
func (r *repeatingField[Self]) ExpandAction[V actionCustomizer](configure V) Self {
	return r.customizeAction("ExpandAction", "expand", nil, configure)
}

// CollapseAllAction customizes the button that collapses every item, as
// [Repeater.CollapseAction] does.
func (r *repeatingField[Self]) CollapseAllAction[V actionCustomizer](configure V) Self {
	return r.customizeAction("CollapseAllAction", "collapseAll", nil, configure)
}

// ExpandAllAction customizes the button that expands every item, as
// [Repeater.CollapseAction] does.
func (r *repeatingField[Self]) ExpandAllAction[V actionCustomizer](configure V) Self {
	return r.customizeAction("ExpandAllAction", "expandAll", nil, configure)
}

// ExtraItemActions adds actions to each item's header, shown as links: a
// list, or a callback that runs in each item. An empty list or a nil
// callback removes them.
func (r *Repeater) ExtraItemActions[V itemActionList](extra V) *Repeater {
	return r.ExtraItemActionsUsing(itemActionLinks(extra))
}

type itemActionList interface {
	[]*filament.Action | func(ctx *filament.Context) ([]*filament.Action, error)
}

func itemActionLinks[V itemActionList](extra V) func(*filament.Context) ([]filament.Component, error) {
	links := func(actions []*filament.Action) []filament.Component {
		components := make([]filament.Component, len(actions))
		for index, action := range actions {
			components[index] = action.Link()
		}

		return components
	}
	switch extra := any(extra).(type) {
	case []*filament.Action:
		if len(extra) == 0 {
			return nil
		}
		components := links(extra)

		return func(*filament.Context) ([]filament.Component, error) { return components, nil }
	case func(ctx *filament.Context) ([]*filament.Action, error):
		if extra == nil {
			return nil
		}

		return func(ctx *filament.Context) ([]filament.Component, error) {
			resolved, err := extra(ctx)

			return links(resolved), err
		}
	}

	return nil
}

// Table displays one column per immediate item component, including hidden ones.
// A nonempty table replaces Simple, keeping its field as an ordinary schema.
// It replaces [Repeater.TableFromSchema].
func (r *Repeater) Table(columns []schemas.TableColumn) *Repeater {
	r.table = schemas.NewTableColumns(columns)
	r.tableFromSchema = false
	if len(r.table) > 0 {
		r.keepSimpleFieldAsSchema()
	}

	return r
}

// TableFromSchema displays one column per field in a fixed [Repeater.Schema],
// headed by the field's label and its required mark: MarkAsRequired when the
// field sets it, and Required otherwise. Startup rejects a schema callback,
// a component that isn't a field, and a label or required setting that is a
// callback or expression; pass a [schemas.TableColumn] per component to
// [Repeater.Table] for those. It replaces [Repeater.Table] and
// [Repeater.Simple].
func (r *Repeater) TableFromSchema() *Repeater {
	r.table = nil
	r.tableFromSchema = true
	r.keepSimpleFieldAsSchema()

	return r
}

func (r *Repeater) keepSimpleFieldAsSchema() {
	if r.SimpleItem() != "" {
		schema, _ := r.ItemSchema().Value()
		r.Schema(schema)
	}
}

// tableColumns returns the headings [Repeater.Table] or
// [Repeater.TableFromSchema] sets.
func (r *Repeater) tableColumns() (schemas.TableColumns, error) {
	if !r.tableFromSchema {
		return r.table, nil
	}
	problem := "a schema callback"
	if schema, fixed := r.ItemSchema().Value(); fixed {
		var headings []fields.TableHeading
		if headings, problem = fields.TableHeadings(schema); problem == "" {
			columns := make([]schemas.TableColumn, len(headings))
			for index, heading := range headings {
				columns[index] = schemas.NewTableColumn(heading.Label).MarkAsRequired(heading.Required)
			}

			return schemas.NewTableColumns(columns), nil
		}
	}

	return nil, fmt.Errorf("its TableFromSchema can't build a column from %s: pass a schemas.TableColumn per component to Table instead", problem)
}

// Simple replaces the table and schema with a flat list of field values.
func (r *Repeater) Simple(field filament.Field) *Repeater {
	r.table = nil
	r.tableFromSchema = false

	return r.CollectionBase.Simple(field)
}

// ValidateItemSchema checks table headings against the item schema.
func (r *Repeater) ValidateItemSchema(componentCount int) error {
	return r.table.ValidateItemSchema(componentCount)
}

// Default sets the items the repeater starts with when the form has none,
// such as []any{map[string]any{"name": "Dan"}}: a fixed list, or a
// func(ctx *filament.Context) (any, error). It replaces [Repeater.DefaultItems].
func (r *Repeater) Default[V []any | []map[string]any | func(ctx *filament.Context) (any, error)](items V) *Repeater {
	r.defaults = newDefaultItems(r, items)

	return r
}

// DefaultItems sets how many empty items the repeater starts with when the
// form has none, 1 until it's set: an int, or a callback. It replaces
// [Repeater.Default].
func (r *Repeater) DefaultItems[V int | func(ctx *filament.Context) (int, error)](count V) *Repeater {
	r.defaultItems = filament.NewProp[int](count)
	r.defaults = defaultItems{}
	_, fixed := r.defaultItems.Value()
	fields.FixedItemDefaults(r, fixed)

	return r
}

// DefaultState returns the items of [Repeater.Default], or as many empty
// items as [Repeater.DefaultItems] says.
func (r *Repeater) DefaultState(ctx *filament.Context) (any, error) {
	if r.defaults.set {
		return r.defaults.resolve(ctx, r)
	}

	count, err := r.defaultItems.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if err := r.CheckDefaultItems(ctx, count); err != nil {
		return nil, err
	}

	items := make([]any, count)
	if r.SimpleItem() == "" {
		for index := range items {
			items[index] = map[string]any{}
		}
	}

	return items, nil
}

// LocalDefaultItemCount lets the browser start a new surrounding item with a
// fixed number of empty items.
func (r *Repeater) LocalDefaultItemCount() (int, bool) {
	count, fixed := r.defaultItems.Value()
	if r.defaults.set || !fixed || r.HasFillUsing() || (r.SimpleItem() != "" && count != 0) {
		return 0, false
	}

	return count, true
}

// AddActionLabel sets the label of the button that adds an item, which is
// "Add to" and the repeater's label until it's set, or while it's blank: a
// string, a callback that works it out from ctx each time the form renders,
// such as from how many items there are, or an [filament.Expression] the
// browser follows. [Repeater.AddAction]'s own label wins over it.
func (r *repeatingField[Self]) AddActionLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) Self {
	r.addActionLabel = filament.NewProp[string](label)

	return r.self
}

// AddActionAlignment sets where the add button sits under the items,
// [filament.AlignmentCenter] until it's set: an Alignment, a callback, or an
// [filament.Expression] the browser follows.
func (r *repeatingField[Self]) AddActionAlignment[V filament.Alignment | func(ctx *filament.Context) (filament.Alignment, error) | filament.Expression[filament.Alignment]](alignment V) Self {
	r.addActionAlignment = filament.NewProp[filament.Alignment](alignment)

	return r.self
}

// Addable sets whether the user can add items, true until it's set: a bool,
// a callback that works it out from ctx each time, such as from how many
// items there are, or an [filament.Expression] the browser follows. The server checks
// it again before adding, so a request that adds anyway changes nothing.
func (r *repeatingField[Self]) Addable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](addable V) Self {
	r.addable = filament.NewProp[bool](addable)

	return r.self
}

// AddBetween sets whether the user can add an item between two others, false
// until it's set: a bool, a callback, or an [filament.Expression] the browser
// follows. It needs [Repeater.Addable] too.
func (r *repeatingField[Self]) AddBetween[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](addBetween V) Self {
	r.addBetween = filament.NewProp[bool](addBetween)

	return r.self
}

// AddBetweenActionLabel sets the label of the buttons that add an item
// between two others, which is "Insert between" until it's set, or while it's
// blank: a string, a callback, or an [filament.Expression] the browser follows.
func (r *repeatingField[Self]) AddBetweenActionLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) Self {
	r.addBetweenActionLabel = filament.NewProp[string](label)

	return r.self
}

// Deletable sets whether the user can delete an item, true until it's set:
// a bool, a callback, or an [filament.Expression] the browser follows. It's worked
// out for each item, inside it, so ctx.Get("status") reads the item's
// status. The server checks it again before deleting.
func (r *repeatingField[Self]) Deletable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](deletable V) Self {
	r.deletable = filament.NewProp[bool](deletable)

	return r.self
}

// Cloneable sets whether the user can clone an item, false until it's set,
// for each item as [Repeater.Deletable] is. Copies start without record selectors.
func (r *repeatingField[Self]) Cloneable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](cloneable V) Self {
	r.cloneable = filament.NewProp[bool](cloneable)

	return r.self
}

// OrderColumn stores each item's position, starting at 1, in an integer
// column of the related model, such as "position", when Relationship saves,
// and loads the items in that order. It lets a relationship repeater be
// reordered. No field is needed for the column.
func (r *Repeater) OrderColumn(column string) *Repeater {
	r.orderColumn = column

	return r.CollectionBase.OrderColumn(column)
}

// Reorderable sets whether the user can reorder the items: a bool, a
// callback, or an [filament.Expression] the browser follows. Until it's set,
// the items are reorderable unless the repeater has a Relationship without an
// [Repeater.OrderColumn]. The server checks it again before reordering.
func (r *repeatingField[Self]) Reorderable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](reorderable V) Self {
	r.reorderable, r.hasReorderable = filament.NewProp[bool](reorderable), true

	return r.self
}

// ReorderableWithDragAndDrop sets whether the user can drag items to reorder
// them, true until it's set: a bool, a callback, or an [filament.Expression]
// the browser follows.
func (r *repeatingField[Self]) ReorderableWithDragAndDrop[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](reorderable V) Self {
	r.reorderableWithDragAndDrop = filament.NewProp[bool](reorderable)

	return r.self
}

// ReorderableWithButtons sets whether each item shows move up and move down
// buttons, false until it's set: a bool, a callback, or an
// [filament.Expression] the browser follows.
func (r *repeatingField[Self]) ReorderableWithButtons[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](reorderable V) Self {
	r.reorderableWithButtons = filament.NewProp[bool](reorderable)

	return r.self
}

// Collapsible sets whether the user can collapse and expand items in the
// browser, false until it's set or [Repeater.Collapsed] is called: a bool, a
// callback, or an [filament.Expression] the browser follows.
func (r *repeatingField[Self]) Collapsible[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](collapsible V) Self {
	r.collapsible, r.hasCollapsible = filament.NewProp[bool](collapsible), true

	return r.self
}

// Collapsed collapses every item when the page loads, and makes the items
// collapsible unless [Repeater.Collapsible] is set.
func (r *repeatingField[Self]) Collapsed[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](collapsed V) Self {
	r.collapsed = filament.NewProp[bool](collapsed)
	if !r.hasCollapsible {
		r.collapsible = filament.NewProp[bool](true)
	}

	return r.self
}

// ItemLabel sets each item's label in its header: a string, a callback, or an
// [filament.Expression] the browser follows. It's worked out for each item,
// inside it, so ctx.Get("name") reads the item's name. A blank label shows none.
func (r *Repeater) ItemLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *Repeater {
	r.itemLabel, r.hasItemLabel = filament.NewProp[string](label), true

	return r
}

// ItemNumbers sets whether each item's header shows its position, false
// until it's set.
func (r *Repeater) ItemNumbers[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](itemNumbers V) *Repeater {
	r.itemNumbers = filament.NewProp[bool](itemNumbers)

	return r
}

// ItemHeaders sets whether items have a header for their label and actions,
// true until it's set.
func (r *Repeater) ItemHeaders[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](itemHeaders V) *Repeater {
	r.itemHeaders = filament.NewProp[bool](itemHeaders)

	return r
}

// TruncateItemLabel sets whether a long item label is cut short on one line,
// true until it's set.
func (r *Repeater) TruncateItemLabel[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](truncate V) *Repeater {
	r.truncateItemLabel = filament.NewProp[bool](truncate)

	return r
}

// LabelBetweenItems sets text shown between items, none until it's set or
// while it's empty: a string, a callback, or an [filament.Expression] the
// browser follows.
func (r *repeatingField[Self]) LabelBetweenItems[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) Self {
	r.labelBetweenItems = filament.NewProp[string](label)

	return r.self
}

// Grid places the items in columns, such as 2 from the `lg` breakpoint or
// [filament.Columns] for each breakpoint, or a callback that works them out.
// 1 places them in one column, as until it's set.
func (r *Repeater) Grid[V int | filament.Columns | func(ctx *filament.Context) (filament.Columns, error)](columns V) *Repeater {
	r.grid = grid.Setting(columns)

	return r
}

// Compact sets whether a table repeater uses less padding, false until it's set.
func (r *Repeater) Compact[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](compact V) *Repeater {
	r.compact = filament.NewProp[bool](compact)

	return r
}

// MinItems sets the fewest items the form accepts, none until it's set: an
// int, a callback, or an [filament.Expression] the browser follows. Its
// message is "min" in [filament.FieldBase.ValidationMessages], in which
// `:min` is the minimum.
func (r *repeatingField[Self]) MinItems[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](count V) Self {
	r.itemCount.min = filament.NewProp[int](count)

	return r.self
}

// MaxItems sets the most items the form accepts, none until it's set: an
// int, a callback, or an [filament.Expression] the browser follows. At the
// maximum, the user can't add or clone items, and the server refuses to.
// Its message is "max" in [filament.FieldBase.ValidationMessages], in
// which `:max` is the maximum. It doesn't raise
// [filament.FieldBase.MaxItemsForProcessing].
func (r *repeatingField[Self]) MaxItems[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](count V) Self {
	r.itemCount.max = filament.NewProp[int](count)

	return r.self
}

// RecordIdentity carries each item's untrusted _record selector for an owned
// collection mapping. It does not load or save records.
func (r *Repeater) RecordIdentity(enabled bool) *Repeater {
	r.recordIdentity = enabled
	return r
}

// ItemIdentity exposes the reserved selector for Relationship or RecordIdentity.
func (r *Repeater) ItemIdentity() string {
	if r.recordIdentity {
		return "_record"
	}

	return r.FieldBase.ItemIdentity()
}

// Validate reports item limits no count can satisfy, a negative DefaultItems,
// a button customizer given false or a nil callback and a schema that
// TableFromSchema can't build columns from, besides the collection's own
// problems.
func (r *Repeater) Validate() error {
	problems := r.itemCount.problems()
	if count, fixed := r.defaultItems.Value(); fixed && !r.defaults.set && count < 0 {
		problems = append(problems, "its DefaultItems is negative")
	}
	problems = append(problems, r.invalidActions.problems()...)
	if _, err := r.tableColumns(); err != nil {
		problems = append(problems, err.Error())
	}

	return errors.Join(r.CollectionBase.Validate(), joinProblems(problems))
}

// ValidateState requires an item when the repeater is required, and a count
// within [Repeater.MinItems] and [Repeater.MaxItems].
func (r *Repeater) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	if message := field.RequiredError(value); message != "" {
		return message, nil
	}
	items, _ := value.(filament.Items)

	return r.itemCount.error(ctx, field, len(items))
}

// LocalItemSupport requires the browser to follow every permission. Even a
// deletion can change whether another item may be added or moved.
func (r *Repeater) LocalItemSupport() filament.LocalItemSupport {
	if filament.HasCallbacks(r.addable, r.addBetween, r.deletable, r.cloneable, r.reorderable, r.itemLabel, r.itemCount.max) {
		return filament.LocalItemSupport{}
	}

	_, fixedDefaultItems := r.defaultItems.Value()

	return filament.LocalItemSupport{
		Component: r,
		ExistingOnly: r.defaults.set || !fixedDefaultItems || filament.HasCallbacks(
			r.addActionLabel, r.addBetweenActionLabel, r.addActionAlignment, r.reorderableWithDragAndDrop, r.reorderableWithButtons,
			r.collapsible, r.collapsed, r.itemNumbers, r.itemHeaders, r.truncateItemLabel, r.labelBetweenItems, r.compact, r.grid, r.itemCount.min,
		),
	}
}

// Methods returns the methods that change the repeater's items, which the
// browser sends in turn with the form's other changes: add with `{}`, or
// `{ "after": key }` to add the item after that one, delete and clone
// with `{ "item": key }`, and reorder with `{ "items": [keys] }`. An item
// that's gone, such as one deleted in another request, changes nothing,
// reorder puts the items it names first, in that order, and the others after
// them, as they were, and add and clone change nothing once the repeater
// holds its most items. Each checks the setting that allows it again, for
// the state the request holds, and changes nothing when it doesn't.
func (r *Repeater) Methods() map[string]filament.Method {
	methods := r.itemMethods(r.reorderableSetting(), r.deletable, r.cloneable)
	methods[addOperation] = addItemMethod(r, r.addable, r.addBetween, r.full)

	return methods
}

func (r *repeatingField[Self]) itemMethods(reorderable, deletable, cloneable filament.Prop[bool]) map[string]filament.Method {
	return map[string]filament.Method{
		deleteOperation: deleteItemMethod(r.self, deletable, false),
		cloneOperation: filament.NewWriteMethod(func(ctx *filament.Context, arguments itemArguments) (any, error) {
			if allowed, fixed := r.cloneable.Value(); fixed && !allowed && r.self.ItemIdentity() != "" {
				return nil, web.Errorf(403, "%s", localization.Get(ctx, "filament::errors.http.403"))
			}
			items := r.self.Items(ctx)

			index := itemIndex(items, arguments.Item)
			if index < 0 {
				return nil, nil
			}

			if err := arguments.checkIdentity(ctx, r.self, items[index]); err != nil {
				return nil, err
			}
			if full, err := r.full(ctx, items); full || err != nil {
				return nil, err
			}

			if allowed, err := cloneable.Resolve(r.self.ItemContext(ctx, arguments.Item)); !allowed || err != nil {
				return nil, err
			}

			copied := r.self.CopyItem(ctx, items[index], items.NewKey())
			r.self.SetItems(ctx, slices.Insert(items, index+1, copied))

			return nil, nil
		}),
		reorderOperation: reorderItemsMethod(r.self, reorderable),
	}
}

func (r *repeatingField[Self]) repeatingProps(ctx *filament.Context, field filament.ResolvedField, reorderable filament.Prop[bool]) (map[string]any, error) {
	alignment, err := filament.AlignmentProp(ctx, r.addActionAlignment)
	if err != nil {
		return nil, err
	}

	fallback := ""
	if !r.self.HasLabelExpression() {
		fallback = localization.Get(ctx, r.actionTranslations+"add.label", "label", lcfirstPreservingAcronyms(field.Label()))
	}
	cloneable, fixed := r.cloneable.Value()
	props := map[string]any{
		"addActionLabel":             filament.OrIfBlank(r.addActionLabel, fallback),
		"addBetweenActionLabel":      filament.OrIfBlank(r.addBetweenActionLabel, localization.Get(ctx, r.actionTranslations+"add_between.label")),
		"addable":                    r.addable,
		"cloneable":                  cloneable || !fixed,
		"reorderable":                reorderable,
		"reorderableWithDragAndDrop": r.reorderableWithDragAndDrop,
		"reorderableWithButtons":     r.reorderableWithButtons,
		"addBetween":                 r.addBetween,
		"addActionAlignment":         alignment,
		"collapsible":                r.collapsible,
		"collapsed":                  r.collapsed,
		"itemNumbers":                r.itemNumbers,
		"itemHeaders":                r.itemHeaders,
		"truncateItemLabel":          r.truncateItemLabel,
		"labelBetweenItems":          filament.MapProp(r.labelBetweenItems, wire.TextOrNull),
		"simple":                     r.self.SimpleItem() != "",
	}
	for name, count := range r.itemCount.props() {
		props[name] = count
	}

	return props, nil
}

// Props returns the repeater's settings, including the item layout.
func (r *Repeater) Props(ctx *filament.Context, field filament.ResolvedField) (any, error) {
	props, err := r.repeatingProps(ctx, field, r.reorderableSetting())
	if err != nil {
		return nil, err
	}
	props["compact"] = r.compact

	columns, err := r.grid.Resolve(ctx)
	if err != nil {
		return nil, fmt.Errorf("filament: repeater %q grid: %w", field.StatePath(), err)
	}
	if len(columns) > 0 {
		props["grid"] = columns
	}

	table, err := r.tableColumns()
	if err != nil {
		return nil, fmt.Errorf("filament: repeater %q: %w", field.StatePath(), err)
	}
	if len(table) > 0 {
		props["table"] = table
	}

	return props, nil
}

// ItemType selects the renderer for the repeater's item actions.
func (r *Repeater) ItemType() string { return "repeater-item" }

// ShouldRenderWithItem keeps table headings and cells together on partial renders.
func (r *Repeater) ShouldRenderWithItem() bool { return r.tableFromSchema || len(r.table) > 0 }

// ItemProps returns the item's label, whether it can be deleted unless it
// always can, and whether it can be cloned when the repeater's own
// `cloneable` doesn't cover it.
func (r *Repeater) ItemProps(*filament.Context) (map[string]any, error) {
	props := r.itemProps()
	if r.hasItemLabel {
		props["label"] = filament.MapProp(r.itemLabel, wire.TextOrNull)
	}

	return props, nil
}

func (r *repeatingField[Self]) itemProps() map[string]any {
	props := map[string]any{}

	if allowed, always := r.deletable.Value(); !always || !allowed {
		props["deletable"] = r.deletable
	}

	if _, fixed := r.cloneable.Value(); !fixed {
		props["cloneable"] = r.cloneable
	}

	return props
}

// reorderableSetting allows reordering until Reorderable prevents it, except
// for a relationship without an OrderColumn.
func (r *Repeater) reorderableSetting() filament.Prop[bool] {
	if r.hasReorderable {
		return r.reorderable
	}

	// The base's identity is "_record" exactly when the repeater has a relationship.
	return filament.NewProp[bool](r.FieldBase.ItemIdentity() == "" || r.orderColumn != "")
}

// full reports whether the repeater can't hold another item, at its
// [Repeater.MaxItems] or its processing limit.
func (r *repeatingField[Self]) full(ctx *filament.Context, items filament.Items) (bool, error) {
	maximum, err := r.itemCount.max.Resolve(ctx)
	if err != nil || (maximum > 0 && len(items) >= maximum) {
		return true, err
	}

	return r.self.ItemsFull(ctx, items)
}

// lcfirstPreservingAcronyms lowercases the label's first letter for use in a
// sentence, keeping a leading acronym such as "URL" or "VAT number" intact.
func lcfirstPreservingAcronyms(label string) string {
	first, size := utf8.DecodeRuneInString(label)
	if second, _ := utf8.DecodeRuneInString(label[size:]); size == 0 || unicode.IsUpper(second) || unicode.Is(unicode.Other_Uppercase, second) {
		return label
	}

	return string(unicode.ToLower(first)) + label[size:]
}
