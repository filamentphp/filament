package filament

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"maps"
	"net/http"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	laravel "go.laravel.com"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

// BulkActionHandler is a resource action with a per-record or whole-selection handler.
type BulkActionHandler interface {
	bulkAction() *BulkAction
}

// BulkAction runs an inline callback or a registered record handler on a selection.
type BulkAction struct {
	ActionBase[*BulkAction]
	template                *Action
	deselectAfterCompletion Prop[bool]
	// individualRecords is a func(*Context, *T) error for the table's model.
	individualRecords any
	chunkSize         *Prop[int]
	callback          bool
	deletion          bulkDeletion
}

// NewBulkAction takes a key for an inline callback or a registered BulkActionHandler.
func NewBulkAction(handler any) *BulkAction {
	switch value := handler.(type) {
	case BulkActionHandler:
		return value.bulkAction()
	case string:
		return newBulkAction(value)
	default:
		panic("filament: pass an action key or a registered record handler to NewBulkAction")
	}
}

// Action receives the remaining models once, along with the validated form input.
func (a *BulkAction) Action[T, Input any](handle func(*Context, []T, Input) error) *BulkAction {
	if a.template != nil || handle == nil {
		panic("filament: provide a callback on a named bulk action, not a registered handler")
	}
	a.callback = true
	a.handler = NewWriteMethod(func(ctx *Context, input Input) (any, error) {
		if err := a.checkDeletion(); err != nil {
			return nil, err
		}
		resource, selection, err := resolveTableSelection[T](ctx)
		if err != nil {
			return nil, err
		}
		// A delete bulk action's own callback replaces the registered delete for the selection.
		if resource != nil && !a.deletion.enabled && resource.action(a.GetKey()).template != nil {
			return nil, errors.New("filament: a bulk callback cannot replace a registered action")
		}
		authorize, err := bulkRecordAccess(ctx, a, resource)
		if err != nil {
			return nil, err
		}
		size, err := a.selectedRecordsChunkSize(ctx)
		if err != nil {
			return nil, err
		}
		query, err := selection.tableQuery()
		if err != nil {
			return nil, err
		}
		// load returns a chunk's statuses and the records that pass their checks.
		load := func(chunk []string) ([]T, []string, int, error) {
			records, err := selection.selectedModels(ctx, query, chunk)
			if err != nil {
				return nil, nil, 0, err
			}
			models := make([]T, 0, len(records))
			statuses := make([]string, len(chunk))
			denied := 0
			for index, key := range chunk {
				statuses[index] = "rejected"
				record, ok := records[key]
				if !ok {
					continue
				}
				if authorize != nil {
					allowed, err := resourceAllowed(authorize(&record))
					if err != nil {
						return nil, nil, 0, err
					}
					if !allowed {
						denied++

						continue
					}
				}
				models = append(models, record)
				statuses[index] = "completed"
			}

			return models, statuses, denied, nil
		}
		keys := slices.Sorted(maps.Keys(selection.targets))
		results := make([]BulkActionResult, 0, len(keys))
		var denied int
		ran, stopped := false, false
		for chunk := range slices.Chunk(keys, max(cmp.Or(size, len(keys)), 1)) {
			if stopped {
				for _, key := range chunk {
					results = append(results, BulkActionResult{Key: key, Status: "unattempted"})
				}

				continue
			}
			models, statuses, chunkDenied, err := load(chunk)
			if err != nil {
				if !ran {
					return nil, err
				}
				// Earlier chunks may have committed. Keep their results and attempt nothing more.
				laravel.Report(ctx, err)
				for _, key := range chunk {
					results = append(results, BulkActionResult{Key: key, Status: "unattempted"})
				}
				stopped = true

				continue
			}
			denied += chunkDenied
			if len(models) > 0 {
				ran = true
				if err := handle(ctx, models, input); err != nil {
					if size == 0 {
						return nil, err
					}
					// Continue after a rejected or failed chunk, but stop once an outcome is unknown.
					status := bulkStatus(err)
					if status == "unknown" {
						laravel.Report(ctx, err)
					}
					for index := range statuses {
						if statuses[index] == "completed" {
							statuses[index] = status
						}
					}
					stopped = status == "unknown"
				}
			}
			for index, key := range chunk {
				results = append(results, BulkActionResult{Key: key, Status: statuses[index]})
			}
		}

		return a.withResultsMessage(ctx, a.completed(ctx, results), results, denied), nil
	})
	a.isRegistered = func(ctx *Context) bool {
		table, _ := owningTable(ctx)
		return table != nil && table.query != nil
	}
	a.options.set("bulk", true)

	return a
}

// Modal replaces the dialog or customizes a copy of the current or default dialog.
func (a *BulkAction) Modal[V *Modal | func(*Modal) *Modal | func(*Modal)](modal V) *BulkAction {
	return a.configureModal(modal, footerActions(NewAction))
}

// WithoutModal clears the dialog without changing the schema or confirmation condition.
func (a *BulkAction) WithoutModal() *BulkAction { return a.WithoutSurface("modal") }

// DeselectRecordsAfterCompletion clears the selection after a bulk run, including partial results.
func (a *BulkAction) DeselectRecordsAfterCompletion[V bool | func(*Context) (bool, error)](condition V) *BulkAction {
	a.deselectAfterCompletion = NewProp[bool](condition)

	return a
}

// AuthorizeIndividualRecords checks each selected record. Denied records are
// rejected and left out of the callback's records. On a delete bulk action, it
// replaces the record's delete access.
func (a *BulkAction) AuthorizeIndividualRecords[T any](authorize func(ctx *Context, record *T) error) *BulkAction {
	if a.template != nil || authorize == nil {
		panic("filament: authorize each record in the registered action, or pass a non-nil callback")
	}
	a.individualRecords = authorize

	return a
}

// ChunkSelectedRecords loads the selected records size at a time and runs the
// callback once for each chunk. Records it never reaches are unattempted.
func (a *BulkAction) ChunkSelectedRecords[V int | func(*Context) (int, error)](size V) *BulkAction {
	if a.template != nil {
		panic("filament: chunk the selection on a bulk action with its own callback")
	}
	if fixed, ok := any(size).(int); ok && fixed < 1 {
		panic("filament: the chunk size must be a positive integer")
	}
	a.chunkSize = new(NewProp[int](size))

	return a
}

// selectedRecordsChunkSize is zero without chunks.
func (a *BulkAction) selectedRecordsChunkSize(ctx *Context) (int, error) {
	if a.chunkSize == nil {
		return 0, nil
	}
	size, err := a.chunkSize.Resolve(ctx)
	if err != nil {
		return 0, err
	}
	if size < 1 {
		return 0, errors.New("filament: the chunk size must be a positive integer")
	}

	return size, nil
}

// bulkRecordAccess is the check for each selected record, or nil when there is none.
func bulkRecordAccess[T any](ctx *Context, a *BulkAction, resource *Resource[T]) (func(*T) error, error) {
	if a.individualRecords != nil {
		authorize, ok := a.individualRecords.(func(*Context, *T) error)
		if !ok {
			return nil, errors.New("filament: AuthorizeIndividualRecords must match the table's model type")
		}

		return func(record *T) error { return authorize(recordContext(ctx, record), record) }, nil
	}
	if !a.deletion.enabled {
		return nil, nil
	}
	if resource == nil {
		return nil, errors.New("filament: a delete bulk action on a table without a resource requires AuthorizeIndividualRecords")
	}

	return func(record *T) error { return resource.AuthorizeDelete(ctx, record) }, nil
}

func newBulkAction(key string) *BulkAction {
	action := &BulkAction{}
	action.ActionBase = NewActionBase(action, key, newBulkAction)

	return action.DeselectRecordsAfterCompletion(true)
}

func (a *BulkAction) completed(ctx *Context, results []BulkActionResult) map[string]any {
	markActionUncertain(ctx)
	clear, err := a.deselectAfterCompletion.Resolve(ctx)
	if err != nil {
		// The writes have already committed. Preserve the known per-key outcomes.
		laravel.Report(ctx, err)
		clear = true
	}

	return map[string]any{"bulkResults": results, "deselectRecordsAfterCompletion": clear}
}

func (h *recordHandler[T, Input, Result]) bulkAction() *BulkAction {
	// The registered action's presentation and hooks may expect a single record.
	action := newBulkAction(h.template.GetKey())
	action.template = h.template
	action.ActionBase.Action(NewWriteMethod(func(ctx *Context, input Input) (any, error) {
		resource, selection, err := resolveTableSelection[T](ctx)
		if err != nil {
			return nil, err
		}
		if resource == nil {
			return nil, InvalidSelection("scope")
		}
		results, err := h.RunBulk(ctx.Context, resource, selection, input)
		if err != nil {
			return nil, err
		}

		return action.completed(ctx, results), nil
	}))
	action.isRegistered = func(ctx *Context) bool {
		table, _ := owningTable(ctx)
		if table == nil || table.list == nil {
			return false
		}
		resource, err := registeredResource[T](ctx, table.list.slug)

		return err == nil && resource.action(h.template.GetKey()).template == h.template
	}
	action.options.set("bulk", true)

	return action
}

type selectionSettings struct {
	selectable                  func(*Context, Record) (bool, error)
	maximum                     *Prop[int]
	pageOnly, clearWhenFiltered Prop[bool]
}

// CheckIfRecordIsSelectableUsing checks the displayed attributes before selection and execution.
func (t *Table) CheckIfRecordIsSelectableUsing(check func(*Context, Record) (bool, error)) *Table {
	if check == nil {
		panic("filament: use WithoutCheckIfRecordIsSelectableUsing to remove the check")
	}
	t.selectable = check

	return t
}

// WithoutCheckIfRecordIsSelectableUsing removes the additional eligibility check.
func (t *Table) WithoutCheckIfRecordIsSelectableUsing() *Table {
	t.selectable = nil

	return t
}

// MaxSelectableRecords limits the selection across all pages. One replaces the previous record.
func (t *Table) MaxSelectableRecords[V int | func(*Context) (int, error)](maximum V) *Table {
	t.maximum = new(NewProp[int](maximum))

	return t
}

// WithoutMaxSelectableRecords removes the selection limit.
func (t *Table) WithoutMaxSelectableRecords() *Table {
	t.maximum = nil

	return t
}

// SelectCurrentPageOnly restricts selection to records still on this page.
func (t *Table) SelectCurrentPageOnly[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.pageOnly = NewProp[bool](condition)

	return t
}

// DeselectAllRecordsWhenFiltered clears the selection when applied filters or searches change.
func (t *Table) DeselectAllRecordsWhenFiltered[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.clearWhenFiltered = NewProp[bool](condition)

	return t
}

type tableRecords interface {
	resourceModel() reflect.Type
	collectTargets(context.Context, *selectedTablePage, bool, int) (map[string]string, error)
	collectKeys(context.Context, []string) (map[string]string, error)
}

type tableSource[T any] struct {
	*modelRecords[T]
	filtered   *model.Builder[T]
	selectable func(context.Context, T) (bool, error)
	visible    map[string]T
}

func newTableSource[T any](ctx *Context, table *Table, resource *Resource[T], list *resolvedList, filtered *model.Builder[T]) *tableSource[T] {
	source := &tableSource[T]{filtered: filtered}
	if resource != nil {
		source.modelRecords = resource.recordsForActions()
	} else {
		source.modelRecords = table.actionSource(ctx).(*modelRecords[T])
	}
	if list.actionSubjects != nil && !list.standaloneQuery {
		source.visible = make(map[string]T)
	}
	if check := table.selectable; check != nil {
		source.selectable = func(transaction context.Context, record T) (bool, error) {
			projected, err := projectModel(transaction, record, source.key, list.fields)
			if err != nil {
				return false, err
			}
			here := ctx.Clone()
			here.Context = transaction

			return check(here, projected)
		}
	}

	return source
}

func (s *tableSource[T]) collectKeys(ctx context.Context, keys []string) (map[string]string, error) {
	selection := RecordSelection[T]{records: s.modelRecords, selectable: s.selectable, targets: map[string]string{}}
	err := selection.collect(ctx, s.filtered, keys, false, 0)

	return selection.targets, err
}

func (s *tableSource[T]) matches(records *modelRecords[T]) bool {
	return s.host == records.host && s.scope == records.scope
}

func (s *tableSource[T]) collectTargets(ctx context.Context, page *selectedTablePage, all bool, maximum int) (map[string]string, error) {
	selection := RecordSelection[T]{records: s.modelRecords, selectable: s.selectable, targets: map[string]string{}}
	if !all && s.visible != nil {
		// Row actions already loaded and authorized the models on this page.
		for _, key := range page.identities {
			if record, ok := s.visible[key]; ok {
				if err := selection.captureVisible(ctx, key, record, 0); err != nil {
					return nil, err
				}
			}
		}

		return selection.targets, nil
	}
	var keys []any
	if !all {
		for _, row := range page.rows {
			keys = append(keys, row.Key)
		}
	}
	err := selection.collect(ctx, s.filtered, keys, all, maximum)

	return selection.targets, err
}

// Check fixed children at registration. On a request, reuse the resolved tree
// so dynamic layouts and groups run only once and cannot change between checks.
func (t *Table) hasBulkActions(ctx *Context) bool {
	if t.usesLinkKeys() {
		return false
	}
	if ctx != nil && ctx.where.tree != nil {
		resolved := ctx.where.tree
		if index := resolved.indexOf(ctx.where.key); index >= 0 {
			return containsBulkActions(resolved.entries[index].children, func(index int) (Component, []int) {
				entry := &resolved.entries[index]

				return entry.component, entry.children
			})
		}
	}
	for _, slot := range t.slots {
		if slot.isTableActions() && containsBulkActions(slot.schema.value.children(), func(component Component) (Component, []Component) {
			if settings := settingsOf(component); settings != nil {
				return component, settings.schema.value.children()
			}

			return component, nil
		}) {
			return true
		}
	}

	return false
}

func isBulkAction(component Component) bool {
	if _, ok := component.(*BulkAction); ok {
		return true
	}
	action, ok := component.(*Action)

	return ok && action.export != nil && action.export.bulk
}

func containsBulkActions[N any](nodes []N, resolve func(N) (Component, []N)) bool {
	for _, node := range nodes {
		component, children := resolve(node)
		if isBulkAction(component) {
			return true
		}
		switch action := component.(type) {
		case *Table, actionComponent:
			continue
		case *slot:
			if action.name == "emptyState" {
				continue
			}
		}
		if containsBulkActions(children, resolve) {
			return true
		}
	}

	return false
}

func (s *slot) isTableActions() bool {
	return s.name == "headerActions" || s.name == "toolbarActions" || s.name == "header" || s.name == "footer"
}

// Only an ancestor table can supply filters or records; the browser's key just confirms the placement.
func owningTable(ctx *Context) (*Table, int) {
	resolved := ctx.where.tree
	memo := memoOf(ctx)
	if resolved == nil || memo == nil || memo.method == nil {
		return nil, -1
	}
	table, index := resolved.actionTable(resolved.indexOf(ctx.where.key))
	if table == nil || resolved.entries[index].key != memo.method.Table["component"] {
		return nil, -1
	}

	return table, index
}

func (t *tree) actionTable(index int) (*Table, int) {
	for ; index >= 0 && t.entries[index].parent >= 0; index = t.entries[index].parent {
		entry := &t.entries[index]
		if table, ok := t.entries[entry.parent].component.(*Table); ok {
			if slot, ok := entry.component.(*slot); !ok || !slot.isTableActions() {
				break
			}

			return table, entry.parent
		}
	}

	return nil, -1
}

// A missing or expired snapshot must never fall back to all matches.
func resolveTableSelection[T any](ctx *Context) (*Resource[T], *RecordSelection[T], error) {
	table, index := owningTable(ctx)
	input := memoOf(ctx).method.Table
	if _, row := input["key"]; table == nil || row {
		return nil, nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	raw, err := json.Marshal(input)
	if err != nil {
		return nil, nil, err
	}
	var arguments tableArguments
	if err := json.Unmarshal(raw, &arguments); err != nil {
		return nil, nil, wire.InvalidArguments("table", localization.Get(ctx, "filament-tables::validation.invalid_selection"))
	}
	here := ctx.where.tree.contextFor(ctx, index, ctx.State)
	selected, err := table.selectedRecords(here, arguments, resolveBulk)
	if err != nil {
		return nil, nil, err
	}
	list := selected.selection
	source, ok := list.tableRecords.(*tableSource[T])
	if !ok {
		return nil, nil, errors.New("filament: the bulk action must use the table model")
	}
	settings, snapshot, err := table.restoreSelection(here, list, arguments)
	if err != nil {
		return nil, nil, err
	}
	if len(snapshot.Targets) == 0 || (settings.pageOnly && snapshot.restrictToPage(selected.identities)) {
		return nil, nil, web.Errorf(http.StatusConflict, "%s", localization.Get(ctx, "filament-tables::validation.select_again"))
	}
	if err := snapshot.checkLimit(ctx, settings.maximum); err != nil {
		return nil, nil, err
	}
	name := table.listName(list.tab)
	// Earlier writes may have changed the list, filter choices or permission to search.
	filters := func(ctx context.Context) (*resolvedList, error) {
		current := &resolvedList{definition: source.host.listDefinition(name), tab: list.tab}
		if current.definition == nil {
			return nil, InvalidSelection("list")
		}
		current.fields = list.fields
		read := listRead{table: table, describe: true, activeFilters: map[string]listCondition{}, checkModel: checkFilterModels[T]}
		transaction := here.Clone()
		transaction.Context = ctx
		definitions, err := table.defaults.resolvedFilters(ctx)
		if err != nil {
			return nil, err
		}
		// Search and query builder rules compare the related values the projection resolves.
		var projection *tableProjection
		if len(snapshot.SearchTargets) > 0 || slices.ContainsFunc(definitions, func(filter ListFilter) bool {
			_, ok := filter.(*QueryBuilder)

			return ok
		}) {
			projection, err = source.host.tableFields(transaction, &read, source.host.tableOnly(name, current.definition))
			if err != nil {
				return nil, err
			}
		}
		if len(snapshot.SearchTargets) > 0 {
			read.hiddenColumns, err = table.columnsLayout.hiddenColumns(table.layoutContext(transaction))
			if err != nil {
				return nil, err
			}
			current.fields = projection.public
			current.options.Search, current.options.ColumnSearches = list.options.Search, list.options.ColumnSearches
			if err := current.resolveSearch(ctx, read); err != nil {
				return nil, err
			}
		}
		if len(list.activeFilters) > 0 || len(snapshot.Columns) > 0 {
			// Validate the original input, not the value converted for the database.
			current.options.Filters = cloneValue(list.appliedFilters).(map[string]any)
			if err := list.definition.resolveFilters(ctx, current, read); err != nil {
				return nil, err
			}
		}
		if !reflect.DeepEqual(read.activeFilters, list.activeFilters) || !snapshot.matchesColumns(current) {
			return nil, InvalidSelection("filters")
		}
		if !settings.clear && !settings.pageOnly {
			// Keep exact keys across filter and search edits, but never relax the list or tab.
			current.conditions, current.ternaries, current.active = nil, nil, nil
			current.options.Search, current.options.ColumnSearches = nil, nil
		}

		return current, nil
	}
	selection := &RecordSelection[T]{
		records: source.modelRecords, owner: settings.owner, targets: snapshot.Targets,
		searchTargets: snapshot.SearchTargets,
		request:       ListOptions{List: name, Filters: list.options.Filters},
		table:         table, tableContext: here, tableFilters: filters, selectable: source.selectable,
	}
	selection.tableQuery = func() (*model.Builder[T], error) {
		if settings.clear || settings.pageOnly {
			return source.filtered, nil
		}
		// Retained keys can span filters, but never the host query, list or tab.
		_, current, err := table.load(here, ListOptions{Filters: map[string]any{}}, listRead{tab: list.tab, controls: true, unpaginated: true})
		if err != nil {
			return nil, err
		}
		fresh, ok := current.tableRecords.(*tableSource[T])
		if !ok || !fresh.matches(source.modelRecords) {
			return nil, web.Errorf(http.StatusConflict, "%s", localization.Get(ctx, "filament-tables::validation.select_again"))
		}

		return fresh.filtered.Reorder(), nil
	}

	return source.host, selection, nil
}
