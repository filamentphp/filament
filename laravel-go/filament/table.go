package filament

import (
	"cmp"
	"context"
	"encoding/json"
	"encoding/json/jsontext"
	"errors"
	"maps"
	"net/http"
	"reflect"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/pagination"
	"go.laravel.com/web"
)

// Table is a resource's column and list definition or a schema component
// that displays a model query or custom records.
type Table struct {
	ComponentBase[*Table]
	listTabs
	selectionSettings
	groupingSettings
	reorderSettings
	recordStyleSettings
	picker           *fields.TablePicker
	search           tableSearch
	keySet           bool
	embeddable       Prop[bool]
	columns          []Column
	columnsLayout    tableLayout
	hasColumnsLayout bool
	columnGroups     []*ColumnGroup
	// groupIndexes maps a grouped column's name to its group in columnGroups.
	groupIndexes     map[string]int
	stackedOnMobile  Prop[bool]
	defaults         RecordList
	standaloneList   *RecordList
	relationships    []Relationship
	queryBadges      func(*Context, *Table) (map[string]string, error)
	resource         func(*Context) (ResourceReader, error)
	actionSource     func(*Context) actionRecordSource
	query            func(*Context, listRead, ListOptions) (*RecordPage, *resolvedList, error)
	checkFilters     func([]ListFilter) error
	records          func(*Context, ListOptions) ([]Record, RecordPaginator, error)
	paginatedRecords bool
	recordURL        func(*Context, Record) (string, error)
	customRecordURL  bool
	recordActions    []Component
	modifyUngrouped  func(*Action)
	actionsPosition  Prop[RecordActionsPosition]
	actionsAlignment *Prop[Alignment]
	actionsLabel     anyProp
	recordAction     *Prop[string]
	hasRecordAction  bool
	emptyState       func(*Context, *EmptyState) (Component, error)
	fixedEmptyState  bool
	emptyHeading     *Prop[string]

	heading, description   any // Prop[string] or Prop[HTMLString]
	headingLevel           Prop[HeadingLevel]
	headerActionsPosition  Prop[HeaderActionsPosition]
	filtersLayout          Prop[FiltersLayout]
	filtersFormColumns     Prop[Columns]
	filtersTriggerAction   func(*Context, *Action) (*Action, error)
	deferredFilters        Prop[bool]
	hiddenFilterIndicators Prop[bool]

	columnManager           *Prop[bool]
	reorderableColumns      Prop[bool]
	deferColumnManager      Prop[bool]
	persistColumnsInSession Prop[bool]
	persistFiltersInSession Prop[bool]
	relationship            *tableRelationship
	relationshipReadOnly    bool
	allowDuplicates         Prop[bool]
	modifiers               []any

	// pluralModelLabel names the records in the default empty state heading.
	pluralModelLabel string
	// list identifies the resource list for inspection and cursor validation.
	list *tableList
	// defaultsToRecordDialogs opens a row's view or edit action on a resource list page.
	defaultsToRecordDialogs bool
}

type tableList struct {
	slug, name     string
	paginationMode func(context.Context) (PaginationMode, error)
}

// NewTable starts a table without a data source.
func NewTable() *Table {
	table := &Table{embeddable: fixed(true), deferColumnManager: fixed(true), persistColumnsInSession: fixed(true)}
	table.clearWhenFiltered = fixed(true)
	table.headingLevel = fixed(HeadingLevelH2)
	table.headerActionsPosition = fixed(HeaderActionsPositionAdaptive)
	table.reorderCondition = fixed(true)
	table.WithoutSearchPlaceholder().WithoutSearchDebounce()
	table.ComponentBase = NewLeafComponentBase(table, "a table", "emptyState", "headerActions", "toolbarActions", "header", "footer")
	table.ComponentBase.Key("table")
	table.fieldRestriction = errors.New("filament: a table's header, footer or empty state cannot contain fields bound to the surrounding form")

	return table.WithoutEmptyState().WithoutFiltersLayout().DeferFilters(true).HiddenFilterIndicators(false)
}

// Slot keeps the empty state and action lists ahead of the custom layouts.
func (t *Table) Slot[V SlotContent](name string, content V) *Table {
	t.ComponentBase.Slot(name, content)
	slices.SortStableFunc(t.slots, func(left, right *slot) int {
		return slices.Index(t.leafSlots, left.name) - slices.Index(t.leafSlots, right.name)
	})

	return t
}

// Embeddable controls access to the resource's default table outside its pages.
func (t *Table) Embeddable[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.embeddable = NewProp[bool](condition)

	return t
}

// Key overrides the default key "table", or the resource slug and list name on
// a resource's table.
func (t *Table) Key(key string) *Table {
	t.keySet = true

	return t.ComponentBase.Key(key)
}

// Query selects the models the caller may see. The table applies its own
// filters, searches, ordering and pagination on each read, including opening a row.
func (t *Table) Query[T any, V *model.Builder[T] | func(*Context) (*model.Builder[T], error)](query V) *Table {
	if query == nil {
		panic("filament: use WithoutQuery to remove the table query")
	}
	source := NewProp[*model.Builder[T]](query)
	records := actionRecords[T]()
	records.scope = &source
	t.actionSource = func(ctx *Context) actionRecordSource {
		bound := *records
		bound.tableOwner = ctx

		return &bound
	}
	t.checkFilters = checkFilterModels[T]
	t.queryBadges = func(ctx *Context, table *Table) (map[string]string, error) {
		scope, err := source.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if scope == nil {
			return nil, errors.New("filament: expected a table query, not nil")
		}
		key, _ := modelKey[T]()
		badges := map[string]string{}
		for _, tab := range table.tabs {
			enabled, err := tab.hasBadge.Resolve(ctx)
			if err != nil {
				return nil, err
			}
			if !enabled {
				continue
			}
			list := resolvedList{standaloneQuery: true, definition: &table.defaults, tab: tab, mode: PaginationModeDefault}
			count, err := table.tabCount(ctx, scope, &list, key.Column)
			if err != nil {
				return nil, err
			}
			badges[tab.key] = strconv.Itoa(count)
		}

		return badges, nil
	}
	t.query = func(ctx *Context, read listRead, request ListOptions) (*RecordPage, *resolvedList, error) {
		scope, err := source.Resolve(ctx)
		if err != nil {
			return nil, nil, err
		}
		if scope == nil {
			return nil, nil, errors.New("filament: expected a table query, not nil")
		}

		return tablePage(ctx, scope, nil, nil, read.table.defaults.only, read, request)
	}

	return t
}

// WithoutQuery removes the model query so another source can supply records.
func (t *Table) WithoutQuery() *Table {
	t.query, t.checkFilters, t.actionSource = nil, nil, nil
	t.queryBadges = nil

	return t
}

// Relationships supplies the related model types for columns on a query table.
func (t *Table) Relationships(relationships ...Relationship) *Table {
	t.relationships = slices.Clone(relationships)

	return t
}

// ListTabs replaces the tabs and selects the default by key.
func (t *Table) ListTabs(defaultKey string, tabs ...*ListTab) *Table {
	seen := map[string]bool{}
	for _, tab := range tabs {
		if tab == nil || blank(tab.key) || seen[tab.key] {
			panic("filament: list tabs need unique, non-empty keys")
		}
		seen[tab.key] = true
	}
	if !seen[defaultKey] {
		panic("filament: choose a default tab from the list")
	}
	t.listTabs = listTabs{tabs: slices.Clone(tabs), defaultActiveTab: defaultKey}
	if t.resource != nil {
		t.defaults = RecordList{}
	}

	return t
}

// Records loads a standalone table. Apply the resolved filters, searches and order,
// returning a paginator for paginated tables and a slice otherwise.
func (t *Table) Records[F recordProvider[ListOptions]](load F) *Table {
	if load == nil {
		panic("filament: Records takes a callback, not nil")
	}
	_, all := any(load).(func(*Context, ListOptions) ([]Record, error))
	t.paginatedRecords = !all
	t.records = func(ctx *Context, options ListOptions) ([]Record, RecordPaginator, error) {
		return loadRecords(ctx, options, load)
	}

	return t
}

// recordOptions are the arguments Records receives, each call with its own
// copies, with the descriptions of query builder rules.
func (t *Table) recordOptions(ctx context.Context, selection *resolvedList) (ListOptions, error) {
	options := selection.options
	options.Filters = maps.Clone(options.Filters)
	for _, active := range selection.active {
		if group, ok := options.Filters[active.filter.name].(map[string]any); ok && active.builder != nil {
			described, err := active.builder.describe(ctx, group)
			if err != nil {
				return options, err
			}
			options.Filters[active.filter.name] = described
		}
	}
	options.IsPaginated = t.paginatedRecords && (!options.IsReordering || selection.reordering.paginated)
	options.Cursor, options.PaginationMode = selection.position.Native, selection.mode
	options.ColumnSearches = maps.Clone(options.ColumnSearches)
	if options.Search != nil {
		options.Search = new(*options.Search)
	}

	return options, nil
}

func (t *Table) recordPage(ctx *Context, selection *resolvedList) (*RecordPage, error) {
	options, err := t.recordOptions(ctx, selection)
	if err != nil {
		return nil, err
	}
	if t.picker != nil {
		return t.pickerRecords(ctx, selection, options)
	}
	rows, page, err := t.records(ctx, options)
	if err != nil {
		return nil, err
	}
	if options.IsReordering && page != nil {
		// RecordPage would report the requested window, not the one the provider returned.
		numbered, ok := page.(interface{ CurrentPage() int })
		if !ok || numbered.CurrentPage() != options.Page || options.IsPaginated && page.PerPage() != options.PerPage {
			return nil, orderConflict(ctx)
		}
	}
	if options.IsReordering && !options.IsPaginated {
		if page != nil && (page.HasMorePages() || page.PerPage() < len(rows)) {
			return nil, errors.New("filament: return all records when reordering without pagination")
		}

		return &RecordPage{total: len(rows), items: rows, selection: selection}, nil
	}
	if page == nil {
		page = pagination.New(rows, len(rows), pagination.Page{Number: 1, Size: options.PerPage})
	}

	return customPage(ctx, selection, page)
}

// WithoutRecords removes the custom provider so another source can supply records.
func (t *Table) WithoutRecords() *Table {
	t.records, t.paginatedRecords = nil, false

	return t
}

// List replaces the standalone list without changing explicit table settings.
func (t *Table) List(list *RecordList) *Table {
	if list == nil || t.list != nil {
		panic("filament: configure a resource's list on the resource, or pass a list to a standalone table")
	}
	t.standaloneList = new(*list)

	return t
}

func (t *Table) withStandaloneList() *Table {
	if t.standaloneList == nil {
		return t
	}
	table := *t
	table.defaults = *t.defaults.withDefaults(t.standaloneList)
	// A table can override just the direction of its list's default sort.
	if table.defaults.sort == nil {
		table.defaults.sort = t.standaloneList.sort
	}
	table.standaloneList = nil

	return &table
}

func (t *Table) validateResourceDefinition() {
	if t == nil || t.query != nil || t.records != nil {
		panic("filament: a resource supplies its table's records")
	}
	if t.standaloneList != nil {
		panic("filament: configure the list on the resource")
	}
}

// Columns replaces the columns, column groups and layout groups in display order.
func (t *Table) Columns(columns ...ColumnLayout) *Table {
	t.columns = make([]Column, 0, len(columns))
	t.hasColumnsLayout = false
	t.columnGroups, t.groupIndexes = nil, nil
	components := make([]ColumnLayout, 0, len(columns))
	var groups []*ColumnGroup
	for _, column := range columns {
		group, ok := column.(*ColumnGroup)
		if !ok {
			components = append(components, column)

			continue
		}
		if group == nil {
			panic("filament: a table column cannot be nil")
		}
		groups = append(groups, group)
		for _, child := range group.columns {
			components = append(components, child)
		}
	}
	t.columnsLayout = t.registerColumns(components, map[string]bool{}, map[*columnGroup]bool{})

	// A columns layout has no headings, so its groups contribute only their columns.
	if !t.hasColumnsLayout && len(groups) > 0 {
		t.columnGroups, t.groupIndexes = groups, map[string]int{}
		for index, group := range groups {
			for _, child := range group.columns {
				t.groupIndexes[child.columnBase().name] = index
			}
		}
	}

	return t
}

// ColumnManager overrides whether the Columns menu is available.
func (t *Table) ColumnManager[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.columnManager = new(NewProp[bool](condition))

	return t
}

// AutoColumnManager restores the automatic menu for toggleable or reorderable columns.
func (t *Table) AutoColumnManager() *Table {
	t.columnManager = nil

	return t
}

// ReorderableColumns lets users change the display order of all columns.
func (t *Table) ReorderableColumns[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.reorderableColumns = NewProp[bool](condition)

	return t
}

// DeferColumnManager waits for the user to apply their column changes.
func (t *Table) DeferColumnManager[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.deferColumnManager = NewProp[bool](condition)

	return t
}

// PersistColumnsInSession remembers applied visibility and order across visits.
func (t *Table) PersistColumnsInSession[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.persistColumnsInSession = NewProp[bool](condition)

	return t
}

// PersistFiltersInSession restores the last applied filters on the next visit.
func (t *Table) PersistFiltersInSession[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.persistFiltersInSession = NewProp[bool](condition)

	return t
}

// Filters sets the filters offered by the table and its inferred list.
func (t *Table) Filters[V []ListFilter | func(context.Context, []ListFilter) ([]ListFilter, error)](filters V) *Table {
	t.defaults.Filters(filters)

	return t
}

// Sort adds a named order handled by Records.
func (t *Table) Sort(name string) *Table {
	t.defaults.Sort(name)

	return t
}

// SortQuery adds a named order for the filtered models.
func (t *Table) SortQuery[T any](name string, query func(ctx context.Context, query *model.Builder[T], direction db.Direction) *model.Builder[T]) *Table {
	t.defaults.SortQuery(name, query)

	return t
}

// DefaultSort uses a readable attribute or named order when no sort is requested.
func (t *Table) DefaultSort[V string | func(context.Context) (string, error)](column V) *Table {
	t.defaults.DefaultSort(column)

	return t
}

// DefaultSortDirection sets the direction for the default order.
func (t *Table) DefaultSortDirection[V db.Direction | func(context.Context) (db.Direction, error)](direction V) *Table {
	t.defaults.DefaultSortDirection(direction)

	return t
}

// WithoutDefaultSort restores ascending key order when no sort is requested.
func (t *Table) WithoutDefaultSort() *Table {
	t.defaults.WithoutDefaultSort()

	return t
}

// Paginated sets the permitted page sizes.
func (t *Table) Paginated(sizes ...int) *Table {
	return t.PaginationPageOptions(sizes)
}

// PaginationMode selects counted, simple or cursor pagination for each read.
func (t *Table) PaginationMode[V PaginationMode | func(context.Context) (PaginationMode, error)](mode V) *Table {
	t.defaults.PaginationMode(mode)

	return t
}

// WithoutPaginationMode removes the table's pagination mode.
func (t *Table) WithoutPaginationMode() *Table {
	t.defaults.WithoutPaginationMode()
	if t.list != nil && len(t.tabs) == 0 {
		t.defaults.paginationMode = t.list.paginationMode
	}

	return t
}

// PaginationPageOptions accepts fixed page sizes or a callback for each read.
func (t *Table) PaginationPageOptions[V []int | func(context.Context) ([]int, error)](sizes V) *Table {
	t.defaults.PaginationPageOptions(sizes)

	return t
}

// DefaultPaginationPageOption selects the initial page size.
func (t *Table) DefaultPaginationPageOption[V int | func(context.Context) (int, error)](size V) *Table {
	t.defaults.DefaultPaginationPageOption(size)

	return t
}

// RecordURL resolves the destination only when opening an available record.
func (t *Table) RecordURL[V string | func(ctx *Context, record Record) (string, error)](url V) *Table {
	t.customRecordURL = true
	switch value := any(url).(type) {
	case string:
		t.recordURL = func(*Context, Record) (string, error) { return value, nil }
	case func(*Context, Record) (string, error):
		if value == nil {
			panic("filament: RecordURL takes a callback, not nil")
		}
		t.recordURL = value
	}

	return t
}

// WithoutRecordURL disables navigation.
func (t *Table) WithoutRecordURL() *Table {
	t.customRecordURL = true
	t.recordURL = nil

	return t
}

// EmptyState takes a [Component] or a func(*Context, *EmptyState) (Component, error)
// that customizes the default empty state or returns a replacement.
func (t *Table) EmptyState(state any) *Table {
	// Go doesn't allow an interface with methods such as Component in a union.
	switch value := state.(type) {
	case Component:
		if nilResourceDefinition(value) {
			panic("filament: EmptyState takes a component, not nil")
		}
		t.emptyState, t.fixedEmptyState = func(*Context, *EmptyState) (Component, error) { return value, nil }, true

		return t.Slot("emptyState", []Component{value})
	case func(*Context, *EmptyState) (Component, error):
		if value == nil {
			panic("filament: EmptyState takes a callback, not nil")
		}
		t.emptyState, t.fixedEmptyState = value, false

		return t.Slot("emptyState", t.emptyStateSchema)
	default:
		panic("filament: EmptyState takes a Component or a func(*Context, *EmptyState) (Component, error)")
	}
}

// WithoutEmptyState removes the customization, restoring the default empty state.
func (t *Table) WithoutEmptyState() *Table {
	t.emptyState, t.fixedEmptyState = nil, false

	return t.Slot("emptyState", t.emptyStateSchema)
}

// EmptyStateHeading replaces the default empty state's heading, "No records",
// or "No " followed by the plural model label on a resource's table.
func (t *Table) EmptyStateHeading[V string | func(*Context) (string, error)](heading V) *Table {
	t.emptyHeading = new(NewProp[string](heading))

	return t
}

// Validate checks the source of a table mounted in a schema.
func (t *Table) Validate() error {
	if err := t.ComponentBase.Validate(); err != nil {
		return err
	}
	if (t.query == nil) == (t.records == nil) || len(t.columns) == 0 {
		return errors.New("filament: a table needs columns and either a query or custom records")
	}
	if t.query == nil && (len(t.tabs) > 0 || t.hasBulkActions(nil)) {
		return errors.New("filament: bulk actions and list tabs require a table query")
	}
	if t.queryBadges != nil && slices.ContainsFunc(t.tabs, func(tab *ListTab) bool { return tab.list != "" }) {
		return errors.New("filament: named lists require a resource table")
	}
	t = t.withStandaloneList()
	if t.records != nil && t.paginatedRecords != (t.defaults.sizes != nil) {
		return errors.New("filament: return a paginator for a paginated table and a slice otherwise")
	}
	if debounce, fixed := t.search.debounce.Value(); fixed {
		if err := validateTableDebounce(debounce); err != nil {
			return err
		}
	}
	for _, column := range t.columns {
		if editable, ok := column.(editableColumn); ok {
			if err := editable.validateField(); err != nil {
				return err
			}
		}
	}
	if t.query != nil {
		return t.checkFilters(t.defaults.filters)
	}

	return nil
}

// Node identifies the table without loading records.
func (t *Table) Node() Node { return Node{Type: "table"} }

// Render loads the first page with the configured defaults.
func (t *Table) Render(ctx *Context) (Node, error) {
	props, err := t.read(ctx, tableArguments{}, renderTable)

	return Node{Type: "table", Props: props}, err
}

type tableTriggerCustomizer interface {
	func(*Action) | func(*Action) *Action | func(*Context, *Action) (*Action, error)
}

func tableTriggerCallback[V tableTriggerCustomizer](configure V) func(*Context, *Action) (*Action, error) {
	switch callback := any(configure).(type) {
	case func(*Action):
		return func(_ *Context, action *Action) (*Action, error) { callback(action); return action, nil }
	case func(*Action) *Action:
		return func(_ *Context, action *Action) (*Action, error) { return callback(action), nil }
	default:
		return any(configure).(func(*Context, *Action) (*Action, error))
	}
}

type tableRead uint8

const (
	renderTable tableRead = iota
	getRecords
	openRecord
	getRecord
	resolveRecord
	resolveBulk
	resolveActionFilters
	refreshRecord
	saveOrder
	openCell
)

type tableArguments struct {
	Initialize        bool            `json:"initialize,omitempty"`
	Confirm           bool            `json:"confirm,omitempty"`
	Tab               json.RawMessage `json:"tab,omitempty"`
	Filters           map[string]any  `json:"filters,omitempty"`
	ResetFilters      any             `json:"resetFilters,omitempty"`
	Search            any             `json:"search,omitempty"`
	ColumnSearches    any             `json:"columnSearches,omitempty"`
	Sort              *string         `json:"sort"`
	Direction         *string         `json:"direction"`
	Grouping          jsontext.Value  `json:"grouping,omitempty"`
	GroupingDirection jsontext.Value  `json:"groupingDirection,omitempty"`
	Page              *int            `json:"page"`
	PerPage           *int            `json:"perPage"`
	Cursor            *string         `json:"cursor"`
	Key               string          `json:"key,omitempty"`
	Linked            bool            `json:"linked,omitempty"`
	Selection         *string         `json:"selection"`
	Reordering        bool            `json:"reordering,omitempty"`
	// Column opens that column's cell URL instead of the row's. Any value,
	// even null, asks for a cell, so a malformed one is not found.
	Column jsontext.Value `json:"column,omitempty"`
	// An explicit null is a malformed selection change, not an omitted one.
	Select    jsontext.Value `json:"select,omitempty"`
	Deselect  jsontext.Value `json:"deselect,omitempty"`
	SelectAll jsontext.Value `json:"selectAll,omitempty"`

	ColumnManager json.RawMessage `json:"columnManager,omitempty"`
	ColumnState   json.RawMessage `json:"columnState,omitempty"`
}

// Methods reloads the selected page for reads and row opening. A table with
// record actions also renders one row by key, and a list page with tabs
// offers a separate read for deferred badge counts.
func (t *Table) Methods() map[string]Method {
	methods := map[string]Method{
		"getRecords": NewMethod(func(ctx *Context, arguments tableArguments) (any, error) {
			return t.read(ctx, arguments, getRecords)
		}),
		"openRecord": NewMethod(func(ctx *Context, arguments tableArguments) (any, error) {
			if arguments.Column != nil {
				return t.openCellURL(ctx, arguments)
			}

			return t.read(ctx, arguments, openRecord)
		}),
		"searchTableFilterOptions": {call: t.searchTableFilterOptions},
	}
	if !t.relationshipReadOnly && t.hasEditableColumns() {
		methods["updateTableColumnState"] = Method{isolated: true, call: t.updateTableColumnState}
	}
	if !t.relationshipReadOnly && t.hasOptionSearchColumns() {
		methods["searchTableColumnOptions"] = Method{call: t.searchTableColumnOptions}
	}
	if t.reorderColumn != nil {
		methods["reorderTable"] = Method{isolated: true, call: t.reorderTable}
	}
	if len(t.rowActions()) > 0 {
		methods["getRecord"] = Method{call: t.getRecord}
	}
	if len(t.tabs) > 0 {
		methods["getTabBadges"] = NewMethod(func(ctx *Context, _ struct{}) (map[string]string, error) {
			if t.queryBadges != nil {
				return t.queryBadges(ctx, t.withStandaloneList())
			}
			resource, err := t.resource(ctx)
			if err != nil {
				return nil, err
			}

			return resource.tabBadges(ctx, t)
		})
	}

	return methods
}

// getRecord renders one row, even from another page, so a dialog link can open its action.
func (t *Table) getRecord(ctx *Context, input map[string]any) (any, error) {
	if _, ok := input["key"].(string); !ok {
		return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	arguments, err := decodeMethodArguments[tableArguments](ctx, input)
	if err != nil {
		return nil, err
	}

	return t.read(ctx, arguments, getRecord)
}

// searchTableFilterOptions searches or pages the options of a relationship
// select filter that the caller's list offers.
func (t *Table) searchTableFilterOptions(ctx *Context, input map[string]any) (any, error) {
	notFound := web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	name, _ := input["filter"].(string)
	method, _ := input["method"].(string)
	arguments, ok := input["arguments"].(map[string]any)
	if input["arguments"] == nil {
		arguments, ok = map[string]any{}, true
	}
	if name == "" || method != "search" && method != "optionsPage" || !ok {
		return nil, notFound
	}
	if len(t.columns) == 0 {
		return nil, errors.New("filament: a table needs columns")
	}
	tab, err := t.activeTab(ctx, nil)
	if err != nil {
		return nil, err
	}
	read := listRead{table: t, tab: tab, arguments: &tableArguments{}, controlsOnly: true, describe: true, sortColumns: t.columns}
	_, selection, err := t.load(ctx, ListOptions{Filters: map[string]any{}}, read)
	if err != nil {
		return nil, err
	}
	index := slices.IndexFunc(selection.filters, func(filter ListFilter) bool {
		return filter.Name() == name && relationshipFilterQuery(filter) != nil
	})
	if index < 0 {
		return nil, notFound
	}
	filter := selection.filters[index]
	if restricted, ok := filter.(restrictedFilter); ok {
		filter = restricted.override
	}
	display, ok := filter.(interface {
		ForTable(context.Context) (context.Context, Field, error)
	})
	if !ok {
		return nil, notFound
	}
	_, field, err := display.ForTable(ctx)
	if err != nil {
		return nil, err
	}
	state := NewFormState(nil)
	controls, err := resolveTree(NewSchema(field), nil, resolveMode{live: true, direct: true, ctx: ctx.Context, state: state})
	if err != nil {
		return nil, err
	}
	position := controls.indexOf(name)
	if position < 0 {
		return nil, notFound
	}
	options, ok := controls.entries[position].method(method)
	if !ok {
		return nil, notFound
	}

	return options.call(controls.contextFor(ctx.Context, position, state), arguments)
}

func (t *Table) tabCount[T any](ctx *Context, query *model.Builder[T], list *resolvedList, key string) (int, error) {
	query, err := t.restrictQuery(ctx, query, list, key)
	if err != nil {
		return 0, err
	}
	if list.standaloneQuery {
		query, err = list.pageQuery(ctx, query, key)
		if err != nil {
			return 0, err
		}
	}
	if list.links != nil {
		return list.selectRows(query, []string{key}, key).Count(ctx)
	}

	return query.Reorder().Count(ctx)
}

// clone copies a table so that changing the copy leaves the original unchanged.
func (t *Table) clone() *Table {
	table := *t
	table.self = &table
	table.surfaces = maps.Clone(t.surfaces)
	table.slots = slices.Clone(t.slots)
	table.recordActions = slices.Clip(t.recordActions)
	table.modifiers = slices.Clip(t.modifiers)
	table.extraAttributes = slices.Clip(t.extraAttributes)
	if !table.fixedEmptyState {
		// The default slot reads the original table's settings.
		table.Slot("emptyState", table.emptyStateSchema)
	}

	return &table
}

func (t *Table) emptyStateSchema(ctx *Context) ([]Component, error) {
	configure, heading := t.emptyState, t.emptyHeading
	state := NewEmptyState(localization.Get(ctx, "filament-tables::table.empty.heading", "model", cmp.Or(t.pluralModelLabel, localization.Get(ctx, "filament-tables::table.default_plural_model_label")))).Icon("tables::empty-state").IconColor(ColorGray).Contained(false)
	if heading != nil {
		state.Heading(func(*Context) (string, error) { return heading.Resolve(ctx) })
	}
	if configure == nil {
		return []Component{state}, nil
	}
	component, err := configure(ctx.Clone(), state)
	if err != nil {
		return nil, err
	}
	if nilResourceDefinition(component) {
		component = state
	}

	return []Component{component}, nil
}

func (t *Table) bindings(yield func(*Attribute) bool) {
	for _, column := range t.columns {
		if settings := column.columnBase(); settings.bound() && !yield(settings.Attribute) {
			return
		}
	}
}

func (t *Table) boundAttributes() []ResourceAttribute {
	var attributes []ResourceAttribute
	for attribute := range t.bindings {
		attributes = append(attributes, attribute)
	}

	return attributes
}

func (a tableArguments) options() (ListOptions, error) {
	options := ListOptions{Filters: a.Filters}
	var err error
	// Laravel's ConvertEmptyStrings middleware turns the explicit “no grouping” choice into null.
	if a.Grouping.Kind() == 'n' {
		a.Grouping = jsontext.Value(`""`)
	}
	options.Grouping, options.GroupingDirection, err = parseGrouping(a.Grouping, a.GroupingDirection)
	if err != nil {
		return options, err
	}
	if a.Cursor != nil {
		if *a.Cursor == "" {
			return options, InvalidSelection("cursor")
		}
		options.Cursor = *a.Cursor
	}
	maps.DeleteFunc(options.Filters, func(_ string, value any) bool { return value == nil || value == "" })
	if a.Search != nil {
		term, ok := a.Search.(string)
		if !ok {
			return options, InvalidSelection("search")
		}
		options.Search = &term
	}
	if a.ColumnSearches != nil {
		var err error
		options.ColumnSearches, err = columnSearches(a.ColumnSearches)
		if err != nil {
			return options, err
		}
	}
	if a.Sort != nil {
		if *a.Sort == "" {
			return options, InvalidSelection("sort")
		}
		options.Sort = *a.Sort
	}
	if a.Direction != nil {
		if *a.Direction == "" {
			return options, InvalidSelection("direction")
		}
		options.Direction = *a.Direction
	}
	if a.Page != nil {
		if *a.Page < 1 {
			return options, InvalidSelection("page")
		}
		options.Page = *a.Page
	}
	if a.PerPage != nil {
		if *a.PerPage < 1 {
			return options, InvalidSelection("perPage")
		}
		options.PerPage = *a.PerPage
	}

	return options, nil
}

func (t *Table) activeTab(ctx *Context, argument json.RawMessage) (*ListTab, error) {
	if len(t.tabs) == 0 {
		return nil, nil
	}
	var key string
	if argument != nil {
		if err := json.Unmarshal(argument, &key); err != nil {
			return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
		}
	} else if query := ctx.Request().URL.Query(); query.Has("tab") {
		key = query.Get("tab")
	} else {
		key = t.defaultActiveTab
	}
	for _, tab := range t.tabs {
		if tab.key == key {
			return tab, nil
		}
	}

	return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
}

func (t *Table) listName(tab *ListTab) string {
	if tab != nil {
		return tab.list
	}
	if t.list == nil {
		return ""
	}

	return t.list.name
}

type selectedTablePage struct {
	selection        *resolvedList
	page             *RecordPage
	rows             []Record
	identities       []string
	view             *Page
	relatedRecordURL bool
}

func (p *selectedTablePage) viewKey(ctx *Context) (string, error) {
	if p.view == nil || ctx == nil || ctx.subject == nil || ctx.subject.resource != p.view.resource {
		return "", nil
	}

	return p.view.resource.recordPageKey(ctx, "view")
}

func (t *Table) viewPage(ctx *Context) *Page {
	if t.list == nil || t.customRecordURL || t.recordAction != nil || auth.ID(ctx) == "" {
		return nil
	}
	panel := memoOf(ctx).panel
	resource := panel.resources[t.list.slug]
	for _, page := range panel.pages {
		if page.resource == resource && page.name == "view" && page.viewRecord != nil {
			return page
		}
	}

	return nil
}

func invalidRestoredFilters(err error) bool {
	if field, invalid := errors.AsType[InvalidSelection](err); invalid {
		return strings.HasPrefix(string(field), "filters.")
	}
	input, invalid := errors.AsType[*web.InputError](err)
	if !invalid || len(input.Fields) == 0 {
		return false
	}
	for _, failure := range input.Fields {
		if failure.Field != "arguments.filters" && !strings.HasPrefix(failure.Field, "arguments.filters.") {
			return false
		}
	}

	return true
}

func (t *Table) selectedRecords(ctx *Context, arguments tableArguments, operation tableRead) (*selectedTablePage, error) {
	if len(t.columns) == 0 {
		return nil, errors.New("filament: a table needs columns")
	}
	rendering := operation == renderTable || operation == getRecords || operation == refreshRecord
	var view *Page
	if !arguments.Reordering && (rendering || operation == openRecord) {
		view = t.viewPage(ctx)
	}
	if operation == openRecord && (t.recordURL == nil && view == nil || arguments.Key == "") {
		return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	tab, err := t.activeTab(ctx, arguments.Tab)
	if err != nil {
		return nil, err
	}
	var available *tableReordering
	if rendering || operation == saveOrder {
		available, err = t.resolveReordering(ctx, operation)
		if err != nil {
			return nil, err
		}
		if arguments.Reordering && available == nil && (operation == saveOrder || operation == refreshRecord) {
			return nil, web.Errorf(http.StatusForbidden, "%s", localization.Get(ctx, "filament-tables::table.reordering.unavailable"))
		}
	}
	read := listRead{
		table: t, tab: tab,
		reorderOption: available,
		sortColumns:   t.columns,
		controls:      rendering || operation == resolveBulk,
		controlsOnly:  operation == resolveActionFilters,
		summarize:     rendering,
		withSubjects:  view != nil || operation == refreshRecord || operation == saveOrder || (rendering || operation == getRecord || operation == resolveRecord) && (len(t.recordActions) > 0 || t.cellSubjects()) || operation == openCell && t.relationship != nil,
	}
	if arguments.Linked && (operation == openRecord || operation == openCell || operation == getRecord || operation == resolveRecord) {
		// A dialog link names a record on any page of the filtered list.
		read.key = arguments.Key
	}
	if arguments.Reordering && available != nil {
		arguments.Grouping, arguments.GroupingDirection = nil, nil
		read.reordering = available
		read.withSubjects = operation == refreshRecord || operation == saveOrder
	}
	// A custom URL on a related resource needs the same per-record view check as its View page.
	relatedRecordURL := t.relationship != nil && t.resource != nil && t.recordURL != nil && (rendering || operation == openRecord)
	read.withSubjects = read.withSubjects || relatedRecordURL
	if read.controls && t.picker == nil && t.hasBulkActions(ctx) {
		if t.query == nil {
			return nil, errors.New("filament: bulk actions and list tabs require a table query")
		}
		read.bulkActions = true
	}
	// Cell URLs and actions need the columns the user shows.
	if rendering || operation == getRecord || operation == openCell || operation == resolveRecord && !arguments.Reordering && t.hasCellActions() {
		read.arguments = &arguments
	}
	if arguments.ResetFilters != nil {
		names, ok := arguments.ResetFilters.([]any)
		if !ok {
			return nil, wire.InvalidArguments("arguments.resetFilters", localization.Get(ctx, "filament-tables::validation.invalid_selection"))
		}
		read.resetFilters = make(map[string]bool, len(names))
		for _, value := range names {
			name, ok := value.(string)
			if !ok {
				return nil, wire.InvalidArguments("arguments.resetFilters", localization.Get(ctx, "filament-tables::validation.invalid_selection"))
			}
			read.resetFilters[name] = true
			delete(arguments.Filters, name)
		}
	}
	request, err := arguments.options()
	var page *RecordPage
	var selection *resolvedList
	var restored string
	if err == nil && operation == renderTable {
		restored, err = t.sessionKey(ctx, t.persistFiltersInSession, "filters")
		if restored != "" {
			request.Filters, _ = ctx.Request().Session().Value[map[string]any](restored)
		}
	}
	if err == nil {
		page, selection, err = t.load(ctx, request, read)
	}
	if restored != "" && request.Filters != nil && invalidRestoredFilters(err) {
		ctx.Request().Session().Forget(restored)
		request.Filters = nil
		page, selection, err = t.load(ctx, request, read)
	}
	if err == nil && operation == getRecords && page != nil && !selection.groupsOnly && (request.Page > 1 || request.Cursor != "") && len(page.Items()) == 0 {
		if selection.mode != PaginationModeDefault {
			request.Page, request.Cursor = 1, ""
			page, selection, err = t.load(ctx, request, read)
		} else if last := max(1, (page.total-1)/selection.options.PerPage+1); request.Page > last {
			request.Page = last
			page, selection, err = t.load(ctx, request, read)
		}
	}
	if field, invalid := errors.AsType[InvalidSelection](err); invalid {
		return nil, wire.InvalidArguments("arguments."+string(field), localization.Get(ctx, "filament-tables::validation.invalid_selection"))
	}
	if err != nil {
		return nil, err
	}
	if read.controlsOnly {
		return &selectedTablePage{selection: selection}, nil
	}
	if page == nil {
		return nil, errors.New("filament: expected a table page, not nil")
	}
	rows := page.Items()
	identities := make([]string, len(rows))
	seen := map[string]bool{}
	for index, row := range rows {
		key, err := t.recordKey(row.Key)
		if err != nil {
			return nil, err
		}
		if selection.links != nil {
			key = selection.linkKeys[index]
		}
		if key == "" || seen[key] {
			return nil, errors.New("filament: table records need unique non-empty keys")
		}
		identities[index], seen[key] = key, true
	}

	selected := &selectedTablePage{selection, page, rows, identities, view, relatedRecordURL && selection.reordering == nil}
	if selection.reordering != nil {
		if err := selection.reordering.capture(ctx, t, selected); err != nil {
			return nil, err
		}
	}

	return selected, nil
}

func (t *Table) read(ctx *Context, arguments tableArguments, operation tableRead) (any, error) {
	if resolved := ctx.where.tree; t.picker == nil && operation != openRecord && resolved != nil && (t.reorderColumn != nil || len(t.rowActions()) > 0 || t.hasEditableColumns()) {
		// Row controls and reordering inherit the table's disabled state, including on getRecords reads.
		index := resolved.indexOf(ctx.where.key)
		if operation == getRecords || operation == getRecord {
			var err error
			ctx, err = resolved.contextAround(ctx, index, ctx.State)
			if err != nil {
				return nil, err
			}
		}
		flags, err := resolved.own(ctx, index, ctx.State)
		if err != nil {
			return nil, err
		}
		ctx.where.inheritDisabled(flags)
	}
	selected, err := t.selectedRecords(ctx, arguments, operation)
	if err != nil {
		return nil, err
	}
	if operation == openRecord {
		index := slices.Index(selected.identities, arguments.Key)
		if index < 0 {
			return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
		}
		var here *Context
		if selected.view != nil || selected.relatedRecordURL {
			here, err = selected.actionContext(ctx, index)
			if err != nil {
				return nil, err
			}
			if here == nil {
				return nil, auth.DenyAsNotFound()
			}
		}
		if selected.view != nil {
			key, err := selected.viewKey(here)
			if err != nil {
				return nil, err
			}
			if key == "" {
				return nil, auth.DenyAsNotFound()
			}

			return selected.view.resource.URL().Page("view").Record(key).Build(ctx)
		}
		url, err := t.recordURL(ctx.Clone(), selected.selection.recordFor(selected.rows[index], ""))
		if err == nil && url == "" {
			return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
		}

		return url, err
	}
	if operation == getRecord {
		result := map[string]any{"record": nil}
		index := slices.Index(selected.identities, arguments.Key)
		if index < 0 {
			return result, nil
		}
		here, err := selected.actionContext(ctx, index)
		if err != nil || here == nil {
			return result, err
		}
		result["record"], err = t.renderRecord(ctx, here, selected, index, selected.visibleColumns(), nil)

		return result, err
	}

	props, err := t.props(ctx, arguments, selected)
	if err != nil {
		return nil, err
	}
	if err := t.headerProps(ctx, props); err != nil {
		return nil, err
	}
	if operation == getRecords {
		// Method results bypass the component renderer. The schema already owns the expressions.
		props, _, err = resolveProps(ctx, props)
		if err != nil {
			return nil, err
		}
	}
	if tab := selected.selection.tab; tab != nil {
		tabs := make([]map[string]any, len(t.tabs))
		for index, item := range t.tabs {
			tabs[index], err = item.props(ctx)
			if err != nil {
				return nil, err
			}
		}
		props["tabs"], props["activeTab"] = tabs, tab.key
	}
	if operation == getRecords && t.picker == nil {
		// The draft may have changed since the table's schema last rendered.
		resolved := ctx.where.tree
		slots := resolved.entries[resolved.indexOf(ctx.where.key)].children
		if len(selected.rows) == 0 && len(slots) > 0 {
			props["emptyState"], err = resolved.renderAll(ctx, slots[:1], ctx.State)
		}
		if err == nil && len(slots) > 1 {
			props["layoutSlots"], err = resolved.renderAll(ctx, slots[1:], ctx.State)
		}
	}
	if err == nil && arguments.ColumnManager != nil {
		selected.selection.columns.persist(ctx)
	}
	if err == nil && operation == getRecords && t.picker == nil {
		key, err := t.sessionKey(ctx, t.persistFiltersInSession, "filters")
		if err != nil {
			return nil, err
		}
		if key != "" {
			ctx.Request().Session().Put(key, selected.selection.appliedFilters)
		}
	}

	return props, err
}

func (t *Table) recordKey(key any) (string, error) {
	if t.records == nil {
		return keys.Model(key)
	}
	value := reflect.ValueOf(key)
	if !keys.IsScalar(value.Kind()) {
		return "", errors.New("filament: table records need string or integer keys")
	}

	return keys.String(value), nil
}

func (t *Table) load(ctx *Context, request ListOptions, read listRead) (*RecordPage, *resolvedList, error) {
	t = t.withStandaloneList()
	read.table = t
	if t.query != nil {
		return t.query(ctx, read, request)
	}
	fields := map[string]resourceField{}
	read.denied = map[string]bool{}
	for attribute := range t.bindings {
		denial, err := attributeDenial(ctx, attribute.attributeCase, false, nil)
		if err != nil {
			return nil, nil, err
		}
		if denial == nil {
			fields[attribute.name] = resourceField{attribute: attribute}
		} else {
			read.denied[attribute.name] = true
		}
	}
	if err := read.checkReorderPosition(ctx, nil, fields); err != nil {
		return nil, nil, err
	}
	defaults := t.defaults
	read.only = intersectAllowed(read.only, defaults.only)
	read.groupFields = func(names []string) (map[string]resourceField, error) {
		available := make(map[string]resourceField)
		for _, name := range names {
			if read.denied[name] {
				continue
			}
			field, bound := fields[name]
			if !bound {
				field.attribute = NewAttribute(name)
			}
			available[name] = field
		}

		return available, nil
	}
	if defaults.sizes == nil {
		if request.Page > 1 {
			return nil, nil, InvalidSelection("page")
		}
		defaults.Paginated(10).WithoutPaginationMode()
	}
	selection, err := read.resolveTable(ctx, &defaults, request, fields)
	if err != nil || read.controlsOnly {
		return nil, selection, err
	}
	if groupsOnly, err := t.groupsOnly.Resolve(ctx); err != nil {
		return nil, nil, err
	} else if groupsOnly && t.picker == nil {
		return nil, nil, errors.New("filament: groups-only tables summarize groups in the database, so they need a query")
	}
	if err := selection.resolveCursor(ctx, selection.tableCursorSource(ctx, read)); err != nil {
		return nil, nil, err
	}
	page, err := t.recordPage(ctx.Clone(), selection)
	if err == nil && selection.grouping != nil {
		page.items = slices.Clone(page.items)
		options := selection.groupField.attribute.displayOptions(selection.groupField.columnType)
		// Project only the heading. Edit and action checks still need the original record.
		for index, row := range page.items {
			input := selection.groupRecord(row)
			for _, column := range t.columns {
				name := column.columnBase().name
				field, bound := fields[name]
				if _, present := input.Attributes[name]; !present || !bound || !field.attribute.checksView() {
					continue
				}
				var subject any = row.Attributes
				if _, editable := column.(editableColumn); editable {
					subject = row
				}
				allowed, err := resourceAllowed(field.attribute.ViewAuthorization(ctx, subject))
				if err != nil {
					return nil, nil, err
				}
				if !allowed {
					delete(input.Attributes, name)
				}
			}
			page.items[index].Group, err = selection.grouping.describe(ctx, input, options)
			if err != nil {
				return nil, nil, err
			}
		}
	}
	// Pickers list choices, so they have no summaries.
	if err == nil && read.summarize && selection.columns != nil && selection.reordering == nil && t.picker == nil {
		var options ListOptions
		if options, err = t.recordOptions(ctx, selection); err == nil {
			err = t.summarizeRecords(ctx, selection, page, options)
		}
	}
	if !t.paginatedRecords {
		selection.sizes = []int{}
	}

	return page, selection, err
}

type visibleColumn struct {
	Column
	options []SelectOption
}

func (s *resolvedList) columnVisible(ctx *Context, column Column) (bool, error) {
	settings := column.columnBase()
	if settings.bound() {
		_, readable := s.fields[settings.name]

		return readable, nil
	}
	// Computed cells retain their attribute's checks but skip the list's binding checks.
	if _, editable := column.(editableColumn); editable {
		return resourceAllowed(settings.ViewAuthorization(ctx, nil))
	}

	return true, nil
}

func (p *selectedTablePage) visibleColumns() []visibleColumn {
	columns := p.selection.columns.visible
	visible := make([]visibleColumn, 0, len(columns))
	for _, column := range columns {
		settings := column.columnBase()
		var options []SelectOption
		if _, ok := column.(itemColumn); ok && settings.attributeCase != nil && len(p.rows) > 0 {
			field := p.selection.fields[settings.name]
			options = settings.attributeCase.Attribute().displayOptions(field.columnType)
		}
		visible = append(visible, visibleColumn{column, options})
	}

	return visible
}

// prepareEditableCells gives each editable column the cells of the page it
// may show, before the rows render.
func prepareEditableCells(heres []*Context, selected *selectedTablePage, visible []visibleColumn) error {
	for _, column := range visible {
		editable, ok := column.Column.(editableColumn)
		if !ok || !editable.searchesOptions() {
			continue
		}
		settings := column.columnBase()
		cells := []preparedCell{}
		for index, here := range heres {
			if here == nil {
				continue
			}
			display := selected.selection.recordFor(selected.rows[index], settings.name)
			readable, err := editable.canRead(here, display)
			if err != nil {
				return err
			}
			if !readable {
				continue
			}
			cell, err := settings.cell(here, column.Column, display, column.options)
			if err != nil {
				return err
			}
			cells = append(cells, preparedCell{here: here, state: cell.Props.(map[string]any)["state"]})
		}
		if err := editable.prepareCells(cells); err != nil {
			return err
		}
	}

	return nil
}

func (t *Table) renderRecord(ctx, here *Context, selected *selectedTablePage, index int, visible []visibleColumn, loop *RowLoop) (map[string]any, error) {
	selection := selected.selection
	layoutContext := t.rowLayoutContext(ctx, selected, index, loop)
	hidden, err := t.columnsLayout.hiddenColumns(layoutContext)
	if err != nil {
		return nil, err
	}
	shown := map[string]bool{}
	var visibility map[string]map[string]any
	cells := make([]wireNode, len(visible))
	var canEdit *bool
	for position, column := range visible {
		settings := column.columnBase()
		if hidden[settings.name] {
			cells[position] = hiddenNode(settings.kind)

			continue
		}
		display := selection.recordFor(selected.rows[index], settings.name)
		source := ctx
		editable, ok := column.Column.(editableColumn)
		if ok {
			readable := false
			if here != nil {
				var err error
				readable, err = editable.canRead(here, display)
				if err != nil {
					return nil, err
				}
			}
			if !readable {
				cells[position] = hiddenNode(settings.kind)

				continue
			}
			source = here
			if t.picker != nil || t.relationshipReadOnly {
				canEdit = new(false)
			} else if canEdit == nil {
				allowed, err := resourceAllowed(selected.authorizeEdit(here))
				if err != nil {
					return nil, err
				}
				canEdit = new(allowed && !ctx.where.disabled)
			}
		}
		cell, err := settings.cell(source, column.Column, display, column.options)
		if err != nil {
			return nil, err
		}
		if ok {
			props := cell.Props.(map[string]any)
			if err := editable.editableProps(here, selection.editor, props); err != nil {
				return nil, err
			}
			if !*canEdit {
				props["disabled"] = true
			}
		}
		cells[position] = cell
		if t.hasColumnsLayout {
			shown[settings.name] = true
		} else if layout := column.layoutBase(); layout.hasDynamicBreakpoints() {
			bounds := map[string]any{}
			if err := layout.visibilityProps(layoutContext, bounds); err != nil {
				return nil, err
			}
			if visibility == nil {
				visibility = map[string]map[string]any{}
			}
			// An empty object clears the bounds on the heading for this row.
			visibility[settings.name] = bounds
		}
	}
	key := selected.identities[index]
	record := map[string]any{"key": key, "cells": cells}
	if err := t.recordStyleProps(layoutContext, record); err != nil {
		return nil, err
	}
	if viewKey, err := selected.viewKey(here); err != nil {
		return nil, err
	} else if viewKey != "" || selected.relatedRecordURL && here != nil {
		record["hasRecordUrl"] = true
	}
	if selection.grouping != nil {
		record["group"] = selected.rows[index].Group
	}
	if t.hasColumnsLayout {
		record["layout"], err = t.columnsLayout.render(layoutContext, shown)
		if err != nil {
			return nil, err
		}
	} else if len(visibility) > 0 {
		record["columnVisibility"] = visibility
	}
	if here != nil && len(t.recordActions) > 0 && selection.reordering == nil {
		if err := t.renderRecordActions(here, key, record); err != nil {
			return nil, err
		}
	}
	if t.picker == nil && selection.reordering == nil {
		if err := t.renderCellTargets(ctx, here, selected, index, visible, hidden, record); err != nil {
			return nil, err
		}
	}

	return record, nil
}

// controls resolves the table's columns, filters and filter forms without reading records.
func (t *Table) controls(ctx *Context) (map[string]any, error) {
	if len(t.columns) == 0 {
		return nil, errors.New("filament: a table needs columns")
	}
	tab, err := t.activeTab(ctx, nil)
	if err != nil {
		return nil, err
	}
	read := listRead{table: t, tab: tab, arguments: &tableArguments{}, controls: true, controlsOnly: true, sortColumns: t.columns}
	_, selection, err := t.load(ctx, ListOptions{}, read)
	if err != nil {
		return nil, err
	}

	return selection.controlProps(ctx)
}

func (s *resolvedList) controlProps(ctx *Context) (map[string]any, error) {
	state := NewFormState(s.appliedFilters)
	controls, err := resolveTree(NewSchema(s.controls...), nil, resolveMode{live: true, direct: true, ctx: ctx.Context, state: state})
	if err != nil {
		return nil, err
	}
	filters, err := controls.renderRoots(ctx.Context, state)
	if err != nil {
		return nil, err
	}
	props := map[string]any{"columns": s.columns.headers, "filters": filters}
	if len(s.columns.groups) > 0 {
		props["columnGroups"] = s.columns.groups
	}
	var sorts []map[string]string
	for _, name := range s.namedSorts {
		sorts = append(sorts, map[string]string{"name": name, "label": defaultLabel(name)})
	}
	if s.columns.hiddenSort != nil {
		sorts = append(sorts, s.columns.hiddenSort)
	}
	if len(sorts) > 0 {
		props["sorts"] = sorts
	}
	if len(s.filterForms) > 0 {
		props["filterForms"] = s.filterForms
	}

	return props, nil
}

func (t *Table) props(ctx *Context, arguments tableArguments, selected *selectedTablePage) (map[string]any, error) {
	selection, rows := selected.selection, selected.rows
	props, err := selection.controlProps(ctx)
	if err != nil {
		return nil, err
	}
	manager := selection.columns
	if t.hasColumnsLayout {
		props["hasColumnsLayout"] = true
	} else if stacked, err := t.stackedOnMobile.Resolve(t.layoutContext(ctx)); err != nil {
		return nil, err
	} else if stacked {
		props["stackedOnMobile"] = true
	}
	if striped, err := t.striped.Resolve(t.layoutContext(ctx)); err != nil {
		return nil, err
	} else if striped {
		props["striped"] = true
	}
	visible := selected.visibleColumns()
	records := make([]map[string]any, len(rows))
	if t.picker != nil {
		if err := t.selectionControls(ctx, arguments, selected, records, props); err != nil {
			return nil, err
		}
	}
	withSubjects := selected.view != nil || selected.relatedRecordURL || (len(t.recordActions) > 0 || t.cellSubjects()) && selection.reordering == nil || manager.hasEditable
	heres := make([]*Context, len(rows))
	for index := range rows {
		if withSubjects && (t.picker == nil || records[index] != nil) {
			heres[index], err = selected.actionContext(ctx, index)
			if err != nil {
				return nil, err
			}
		}
	}
	if err := prepareEditableCells(heres, selected, visible); err != nil {
		return nil, err
	}
	for index := range rows {
		if t.picker != nil && records[index] == nil {
			continue
		}
		here := heres[index]
		record, err := t.renderRecord(ctx, here, selected, index, visible, newRowLoop(index, len(rows), nil))
		if err != nil {
			return nil, err
		}
		maps.Copy(record, records[index])
		records[index] = record
	}
	if t.picker != nil {
		records = slices.DeleteFunc(records, func(record map[string]any) bool { return record == nil })
	}

	props["records"] = records
	props["appliedFilters"] = selection.appliedFilters
	props["sort"], props["direction"] = arguments.Sort, *cmp.Or(arguments.Direction, new("asc"))
	props["paginationPageOptions"] = selection.sizes
	props["hasRecordUrl"] = t.recordURL != nil && !selected.relatedRecordURL && selection.reordering == nil
	maps.Copy(props, selected.page.metadata())
	maps.Copy(props, selection.summaryProps)
	if manager.props != nil {
		props["columnManager"] = manager.props
	}
	if selection.canReorder {
		trigger, err := t.renderReorderTrigger(ctx, selection.reordering != nil)
		if err != nil {
			return nil, err
		}
		if trigger != nil {
			props["reorderRecordsTriggerAction"] = trigger
		}
	}
	if selection.reordering != nil {
		props["reordering"], props["reorderToken"] = true, selection.reordering.token
	} else if err := t.recordActionsProps(ctx, props); err != nil {
		return nil, err
	}
	if selection.options.Cursor != "" {
		props["cursor"] = selection.options.Cursor
	}
	if t.picker == nil && selection.tableRecords != nil {
		if err := t.selectionControls(ctx, arguments, selected, records, props); err != nil {
			return nil, err
		}
	}
	if err := t.searchProps(ctx, selection, props); err != nil {
		return nil, err
	}
	if err := t.groupingProps(ctx, selection, props); err != nil {
		return nil, err
	}
	if len(selection.filterDrafts) > 0 {
		props["filterDrafts"] = selection.filterDrafts
	}
	if err := t.renderFilterSettings(ctx, selection, props); err != nil {
		return nil, err
	}

	return props, nil
}
