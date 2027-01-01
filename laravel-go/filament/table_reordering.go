package filament

import (
	"context"
	"crypto/hmac"
	"encoding/json/v2"
	"errors"
	"net/http"
	"reflect"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

type reorderSettings struct {
	reorderColumn                     *Prop[string]
	reorderCondition                  Prop[bool]
	reorderDirection                  Prop[db.Direction]
	paginatedWhileReordering          Prop[bool]
	reorderPolicy                     func(*Context) error
	authorizeReorder                  func(*Context) error
	reorderTrigger                    func(*Context, *Action, bool) *Action
	reorderAction                     *Action
	beforeReordering, afterReordering func(*Context, []string) error
}

// AuthorizeReorderUsing sets the resource policy independently of record access.
func (r *Resource[T]) AuthorizeReorderUsing(authorize func(context.Context) error) *Resource[T] {
	if authorize == nil {
		panic("filament: AuthorizeReorderUsing takes a callback, not nil")
	}
	r.authorizeReorder = authorize

	return r
}

// AuthorizeReorder returns the policy's original denial or error.
func (r *Resource[T]) AuthorizeReorder(ctx context.Context) error {
	if r.authorizeReorder == nil {
		return nil
	}

	return r.authorizeReorder(ctx)
}

// CanReorder reports denials as false and preserves policy errors.
func (r *Resource[T]) CanReorder(ctx context.Context) (bool, error) {
	return resourceAllowed(r.AuthorizeReorder(ctx))
}

// Reorderable stores the displayed order in column, ascending by default.
func (t *Table) Reorderable[V string | func(*Context) (string, error)](column V) *Table {
	t.reorderColumn = new(NewProp[string](column))
	t.reorderDirection = fixed(db.Asc)

	return t
}

// WithoutReordering removes the position column and the reorder method.
func (t *Table) WithoutReordering() *Table {
	t.reorderColumn = nil

	return t
}

// ReorderableCondition enables reordering independently of authorization.
func (t *Table) ReorderableCondition[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.reorderCondition = NewProp[bool](condition)

	return t
}

// ReorderableDirection sets the displayed direction for position and key.
func (t *Table) ReorderableDirection[V db.Direction | func(*Context) (db.Direction, error)](direction V) *Table {
	t.reorderDirection = NewProp[db.Direction](direction)

	return t
}

// PaginatedWhileReordering restricts each move to the current page.
func (t *Table) PaginatedWhileReordering[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.paginatedWhileReordering = NewProp[bool](condition)

	return t
}

// AuthorizeReorder adds a table-level decision to the resource and attribute checks.
func (t *Table) AuthorizeReorder[V bool | func(*Context) error | func(*Context) (bool, error)](decision V) *Table {
	if check, ok := any(decision).(func(*Context) error); ok {
		if check == nil {
			panic("filament: AuthorizeReorder takes a decision, not nil")
		}
		t.authorizeReorder = check
	} else {
		allowed := NewProp[bool](decision)
		t.authorizeReorder = func(ctx *Context) error {
			ok, err := allowed.Resolve(ctx)
			if err != nil {
				return err
			}

			return auth.Allow(ok)
		}
	}

	return t
}

// ReorderRecordsTriggerAction customizes or replaces the start and finish buttons.
func (t *Table) ReorderRecordsTriggerAction[V func(*Context, *Action, bool) | func(*Context, *Action, bool) *Action](configure V) *Table {
	if configure == nil {
		panic("filament: use WithoutReorderRecordsTriggerAction to restore the default trigger")
	}
	switch callback := any(configure).(type) {
	case func(*Context, *Action, bool):
		t.reorderTrigger = func(ctx *Context, action *Action, active bool) *Action {
			callback(ctx, action, active)

			return action
		}
	case func(*Context, *Action, bool) *Action:
		t.reorderTrigger = callback
	}

	return t
}

// WithoutReorderRecordsTriggerAction restores the default icon button.
func (t *Table) WithoutReorderRecordsTriggerAction() *Table {
	t.reorderTrigger = nil

	return t
}

// ReorderRecordsUsing replaces the model update with a registered InputHandler.
func (t *Table) ReorderRecordsUsing(action *Action) *Table {
	if action == nil || action.lookup == nil || action.isRegistered == nil || action.recordBinding != nil || action.handler.call == nil || action.resourceAction != nil {
		panic("filament: ReorderRecordsUsing requires a shared input action from actions.Lookup")
	}
	t.reorderAction = action.snapshot()

	return t
}

// WithoutReorderRecordsUsing restores the model update.
func (t *Table) WithoutReorderRecordsUsing() *Table {
	t.reorderAction = nil

	return t
}

// BeforeReordering runs with the new display order after checking the entire window.
func (t *Table) BeforeReordering(callback func(*Context, []string) error) *Table {
	if callback == nil {
		panic("filament: use WithoutBeforeReordering to remove the callback")
	}
	t.beforeReordering = callback

	return t
}

// WithoutBeforeReordering removes the before hook.
func (t *Table) WithoutBeforeReordering() *Table {
	t.beforeReordering = nil

	return t
}

// AfterReordering runs after the save, before a model transaction commits.
func (t *Table) AfterReordering(callback func(*Context, []string) error) *Table {
	if callback == nil {
		panic("filament: use WithoutAfterReordering to remove the callback")
	}
	t.afterReordering = callback

	return t
}

// WithoutAfterReordering removes the after hook.
func (t *Table) WithoutAfterReordering() *Table {
	t.afterReordering = nil

	return t
}

func (t *Table) resolveReordering(ctx *Context, operation tableRead) (*tableReordering, error) {
	if t.reorderColumn == nil || ctx.where.disabled || auth.ID(ctx) == "" {
		return nil, nil
	}
	column, err := t.reorderColumn.Resolve(ctx)
	if err != nil || strings.TrimSpace(column) == "" {
		return nil, err
	}
	enabled, err := t.reorderCondition.Resolve(ctx)
	if err != nil || !enabled {
		return nil, err
	}
	if action := t.reorderAction; action != nil {
		if !action.isRegistered(ctx) {
			if operation == saveOrder {
				return nil, auth.DenyAsNotFound()
			}

			return nil, nil
		}
		// The registered handler's Run checks the caller, not the UI placement.
		if authorize := action.authorizer(); authorize != nil {
			if allowed, err := resourceAllowed(authorize(ctx.Clone())); err != nil || !allowed {
				return nil, err
			}
		}
	}
	for _, authorize := range []func(*Context) error{t.authorizeReorder, t.reorderPolicy} {
		if authorize == nil {
			continue
		}
		if err := authorize(ctx.Clone()); err != nil {
			if operation != saveOrder {
				_, err = resourceAllowed(err)
			}

			return nil, err
		}
	}
	if t.records != nil && t.reorderAction == nil {
		return nil, errors.New("filament: custom records require a ReorderRecordsUsing action")
	}
	direction, err := t.reorderDirection.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if direction != db.Asc && direction != db.Desc {
		return nil, errors.New("filament: the reorder direction must be db.Asc or db.Desc")
	}
	paginated, err := t.paginatedWhileReordering.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return &tableReordering{column: column, direction: direction, paginated: paginated && (t.query != nil || t.paginatedRecords), operation: operation}, nil
}

func (t *Table) renderReorderTrigger(ctx *Context, active bool) (*wireNode, error) {
	label, icon := "filament-tables::table.actions.enable_reordering.label", "tables::actions.enable-reordering"
	if active {
		label, icon = "filament-tables::table.actions.disable_reordering.label", "tables::actions.disable-reordering"
	}
	action := NewAction("reorderRecords").Label(localization.Get(ctx, label)).IconButton().Icon(icon).Color(ColorGray)
	if t.reorderTrigger != nil {
		if replacement := t.reorderTrigger(ctx.Clone(), action, active); replacement != nil {
			action = replacement
		}
	}
	resolved, err := resolveTableActions(ctx, ctx.where.key, false, action)
	if err != nil {
		return nil, err
	}
	nodes, err := resolved.renderRoots(ctx, ctx.State)
	if err != nil || len(nodes) == 0 || nodes[0].Hidden {
		return nil, err
	}

	return &nodes[0], nil
}

type tableReordering struct {
	column, token      string
	direction          db.Direction
	operation          tableRead
	paginated, partial bool
	slots              []any
	versions           []string
	attributes         []*Attribute
	key                string
	scoped, update     *db.Query
}

// The public projection drops denied bindings and may exclude the position
// entirely. Check the original column and the resource declaration independently.
func (read *listRead) checkReorderPosition(ctx *Context, definitions attributeDefinitions, fields map[string]resourceField) error {
	reorder := read.reorderOption
	if reorder == nil {
		return nil
	}
	var err error
	reorder.attributes = nil
	if read.declared[reorder.column] {
		reorder.attributes, err = definitions.readable(ctx, []string{reorder.column})
		if err != nil {
			return err
		}
		if len(reorder.attributes) == 0 {
			err = auth.Allow(false)
		}
	}
	for _, column := range read.table.columns {
		if settings := column.columnBase(); settings.name == reorder.column && settings.attributeCase != nil {
			reorder.attributes = append(reorder.attributes, settings.attributeCase.Attribute())
		}
	}
	for _, attribute := range reorder.attributes {
		if err != nil {
			break
		}
		err = attribute.ViewAuthorization(ctx, nil)
	}
	if err == nil && read.denied[reorder.column] {
		err = auth.Allow(false)
	}
	if err == nil {
		return nil
	}
	// Saves and inline edits must never fall back to the ordinary page.
	if read.reordering != nil && (reorder.operation == saveOrder || reorder.operation == refreshRecord) {
		return err
	}
	if _, err := resourceAllowed(err); err != nil {
		return err
	}
	delete(fields, reorder.column)
	delete(read.searchFields, reorder.column)
	read.denied[reorder.column] = true
	read.reordering, read.reorderOption = nil, nil
	read.withSubjects = read.withSubjects || len(read.table.recordActions) > 0 || read.table.cellSubjects()

	return nil
}

func (r *tableReordering) capture(ctx *Context, table *Table, page *selectedTablePage) error {
	panel, tenant, err := recordScope(ctx)
	if err != nil {
		return err
	}
	var slug, list, tab string
	if table.list != nil {
		slug, list = table.list.slug, table.listName(page.selection.tab)
	}
	if page.selection.tab != nil {
		tab = page.selection.tab.key
	}
	if table.records != nil {
		r.slots, r.versions = make([]any, len(page.rows)), make([]string, len(page.rows))
		for index, row := range page.rows {
			r.slots[index], r.versions[index] = row.Attributes[r.column], row.ReadIdentifier
		}
	}
	options := page.selection.options
	// A ternary filter's blank query hides records without a value.
	r.partial = r.paginated || list != "" || tab != "" || len(options.Filters) > 0 || len(page.selection.ternaries) > 0 || options.Search != nil || len(options.ColumnSearches) > 0
	window, err := json.Marshal([]any{
		ctx.where.container, memoOf(ctx).surfacePath, slug, list, tab, r.column, r.direction, r.paginated, options.Page, options.PerPage,
		options.Filters, options.Search, options.ColumnSearches, page.identities, r.slots, r.versions,
	}, json.Deterministic(true))
	if err != nil {
		return err
	}
	r.token, err = subjects.Digest(ctx, "table-reordering", panel, tenant, auth.ID(ctx), ctx.Request().URL.Path, ctx.where.key, string(window))

	return err
}

func (t *Table) reorderTable(ctx *Context, input map[string]any) (any, error) {
	_, keyed := input["key"]
	_, bulk := input["selection"]
	token, ok := input["reorderToken"].(string)
	if !ok || keyed || bulk || input["reordering"] != true || input["movedKey"] == nil || input["toIndex"] == nil {
		return nil, wire.InvalidArguments("arguments", localization.Get(ctx, "filament-forms::validation.items.invalid_arguments"))
	}
	arguments, err := decodeMethodArguments[struct {
		tableArguments
		MovedKey string `json:"movedKey"`
		ToIndex  int    `json:"toIndex"`
	}](ctx, input)
	if err != nil {
		return nil, err
	}
	save := func(ctx *Context) error {
		page, err := t.selectedRecords(ctx, arguments.tableArguments, saveOrder)
		if err != nil {
			return err
		}

		return t.saveOrder(ctx, page, token, arguments.MovedKey, arguments.ToIndex)
	}
	if t.query == nil {
		return nil, save(ctx)
	}

	return nil, db.Transaction(ctx.Context, func(transaction context.Context) error {
		here := *ctx
		here.Context = transaction

		return save(&here)
	})
}

func (t *Table) saveOrder(ctx *Context, page *selectedTablePage, token, movedKey string, toIndex int) error {
	reorder := page.selection.reordering
	fromIndex := slices.Index(page.identities, movedKey)
	if reorder == nil || !hmac.Equal([]byte(token), []byte(reorder.token)) || fromIndex < 0 || toIndex < 0 || toIndex >= len(page.rows) {
		return orderConflict(ctx)
	}
	for index := range page.rows {
		here, err := page.actionContext(ctx, index)
		if err != nil {
			return err
		}
		if here == nil {
			return auth.Allow(false)
		}
		if err := page.authorizeEdit(here); err != nil {
			return err
		}
		for _, attribute := range reorder.attributes {
			if err := attribute.ViewAuthorization(here, here.subjectInstance()); err != nil {
				return err
			}
			if err := attribute.UpdateAuthorization(here, here.subjectInstance()); err != nil {
				return err
			}
		}
	}
	if fromIndex == toIndex {
		return nil
	}
	order := slices.Delete(slices.Clone(page.identities), fromIndex, fromIndex+1)
	order = slices.Insert(order, toIndex, movedKey)
	positions, err := reorder.positions(ctx)
	if err != nil {
		return err
	}
	if reorder.paginated && t.records != nil {
		if err := t.checkAdjacentPositions(ctx, page, positions); err != nil {
			return err
		}
	}
	if t.beforeReordering != nil {
		if err := t.beforeReordering(ctx, slices.Clone(order)); err != nil {
			return err
		}
	}
	if action := t.reorderAction; action != nil {
		if _, err := action.handler.call(ctx, map[string]any{"order": order, "positions": positions}); err != nil {
			return err
		}
	} else if err := reorder.persist(ctx, page, order, positions); err != nil {
		return err
	}
	if t.afterReordering != nil {
		return t.afterReordering(ctx, order)
	}

	return nil
}

func orderConflict(ctx *Context) error {
	return web.Errorf(http.StatusConflict, "%s", localization.Get(ctx, "filament-tables::table.reordering.conflict"))
}

func ambiguousOrder(ctx *Context) error {
	return web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-tables::table.reordering.unavailable"))
}

func (t *Table) checkAdjacentPositions(ctx *Context, page *selectedTablePage, positions []int) error {
	for _, offset := range []int{-1, 1} {
		neighbor := *page.selection
		neighbor.options.Page += offset
		if neighbor.options.Page < 1 || offset == 1 && !page.page.HasMorePages() {
			continue
		}
		other, err := t.recordPage(ctx.Clone(), &neighbor)
		if err != nil {
			return err
		}
		rows := other.Items()
		if len(rows) == 0 {
			return ambiguousOrder(ctx)
		}
		row, edge := rows[0], positions[len(positions)-1]
		if offset < 0 {
			row, edge = rows[len(rows)-1], positions[0]
		}
		if position, valid := integerPosition(row.Attributes[neighbor.reordering.column]); !valid || position == edge {
			return ambiguousOrder(ctx)
		}
	}

	return nil
}

func integerPosition(slot any) (int, bool) {
	value := reflect.ValueOf(slot)
	if !keys.IsScalar(value.Kind()) {
		return 0, false
	}
	text := keys.String(value)
	position, err := strconv.Atoi(text)

	return position, err == nil && strconv.Itoa(position) == text
}

func (r *tableReordering) positions(ctx *Context) ([]int, error) {
	positions := make([]int, len(r.slots))
	if !r.partial {
		for index := range positions {
			positions[index] = index + 1
		}
		if r.direction == db.Desc {
			slices.Reverse(positions)
		}

		return positions, nil
	}
	seen := make(map[int]bool, len(positions))
	for index, slot := range r.slots {
		position, valid := integerPosition(slot)
		if !valid || seen[position] {
			return nil, ambiguousOrder(ctx)
		}
		positions[index], seen[position] = position, true
	}
	if r.paginated && r.scoped != nil {
		// A repeated slot can straddle two pages even if each page looks unambiguous.
		edges := []int{positions[0], positions[len(positions)-1]}
		matches, err := r.scoped.WhereIn(r.column, edges).LockForUpdate().Pluck[int](ctx, r.column)
		if err != nil {
			return nil, err
		}
		if len(matches) != len(edges) {
			return nil, ambiguousOrder(ctx)
		}
	}

	return positions, nil
}

func (r *tableReordering) prepareWrite[T any](ctx *Context, scoped *model.Builder[T], resource *Resource[T], key string) error {
	ownership, err := scopedOwnership[T](ctx)
	if err != nil {
		return err
	}
	if ownership.ownsColumn(r.column) {
		return auth.Allow(false)
	}
	if resource != nil {
		owner, err := resource.tenantOwnership(ctx)
		if err != nil {
			return err
		}
		if owner.ownsColumn(r.column) {
			return auth.Allow(false)
		}
	}
	r.key, r.scoped = key, scoped.Select(key)
	// Materialize the exact filtered keys so MySQL can read the target table in an update.
	// tenantquery:allow db.TableSub: The inner query includes resource, parent and list constraints.
	listed := db.TableSub(r.scoped.Distinct(), "filament_listed").Select(key)
	r.update = ownership.newQuery().WhereIn(key, listed).Select(key)

	return nil
}

func (r *tableReordering) persist(ctx *Context, page *selectedTablePage, order []string, positions []int) error {
	indices := make(map[string]int, len(order))
	for index, key := range order {
		indices[key] = index
	}
	var changed []int
	for index, key := range page.identities {
		if current, valid := integerPosition(r.slots[index]); !valid || current != positions[indices[key]] {
			changed = append(changed, index)
		}
	}
	for chunk := range slices.Chunk(changed, 400) {
		var expression strings.Builder
		expression.WriteString("case " + db.From(ctx).Dialect().Quote(r.key))
		bindings := make([]any, len(chunk))
		for offset, index := range chunk {
			position := positions[indices[page.identities[index]]]
			expression.WriteString(" when ? then " + strconv.Itoa(position))
			bindings[offset] = page.rows[index].Key
		}
		expression.WriteString(" end")
		updated, err := r.update.WhereIn(r.key, bindings).Update(ctx, db.Values{r.column: db.Raw(expression.String(), bindings...)})
		if err != nil {
			return err
		}
		if updated != int64(len(chunk)) {
			return orderConflict(ctx)
		}
	}

	return nil
}
