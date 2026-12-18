package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/pagination"
	"go.laravel.com/web"
)

// Table is a resource's column and list definition or a schema component
// that displays a resource list, a model query or custom records.
type Table struct {
	ComponentBase[*Table]
	keySet           bool
	resource, list   string
	resourceModel    reflect.Type
	columns          []Column
	defaults         RecordList
	query            func(*Context, listRead, ListOptions) (*pagination.Paginator[Record], *resolvedList, error)
	records          func(*Context, ListOptions) (*pagination.Paginator[Record], error)
	paginatedRecords bool
	recordURL        func(*Context, Record) (string, error)
	recordURLSet     bool
	emptyState       func(*Context, *EmptyState) (Component, error)
	emptyHeading     *Prop[string]
}

// NewTable starts a table without a data source.
func NewTable() *Table {
	table := &Table{}
	table.ComponentBase = NewLeafComponentBase(table, "a table", "emptyState")
	table.ComponentBase.Key("table")
	table.ownsDataState = true
	table.fieldRestriction = errors.New("filament: a table's empty state cannot contain fields bound to the surrounding form")

	return table.WithoutEmptyState()
}

// Key overrides the resource slug or the standalone key "table".
func (t *Table) Key(key string) *Table {
	t.keySet = true

	return t.ComponentBase.Key(key)
}

// List selects a named list instead of the resource's default list.
func (t *Table) List(name string) *Table {
	t.list = name

	return t
}

// Query selects the models the caller may see. The table applies its own
// filters, ordering and pagination on each read, including opening a row.
func (t *Table) Query[T any, V *model.Builder[T] | func(*Context) (*model.Builder[T], error)](query V) *Table {
	if query == nil {
		panic("filament: use WithoutQuery to remove the table query")
	}
	t.ensureNotFromResource("records")
	source := NewProp[*model.Builder[T]](query)
	key, _ := modelKey[T]()
	t.query = func(ctx *Context, read listRead, request ListOptions) (*pagination.Paginator[Record], *resolvedList, error) {
		scope, err := source.Resolve(ctx)
		if err != nil {
			return nil, nil, err
		}
		if scope == nil {
			return nil, nil, errors.New("filament: expected a table query, not nil")
		}

		fields, err := modelFields[T](ctx, read.table.boundAttributes(), nil)
		if err != nil {
			return nil, nil, err
		}
		selection, err := read.table.defaults.resolve(ctx, request, fields, read)
		if err != nil {
			return nil, nil, err
		}

		// Count each joined model once without comparing columns such as PostgreSQL JSON.
		return paginateModels(ctx, scope.Reorder().GroupBy(key.Column), key, selection)
	}

	return t
}

// WithoutQuery removes the model query so another source can supply records.
func (t *Table) WithoutQuery() *Table {
	t.query = nil

	return t
}

// Records loads a standalone table. Apply the resolved filters and order,
// returning a paginator for paginated tables and a slice otherwise.
func (t *Table) Records[T []Record | *pagination.Paginator[Record]](load func(ctx *Context, options ListOptions) (T, error)) *Table {
	if load == nil {
		panic("filament: Records takes a callback, not nil")
	}
	t.ensureNotFromResource("records")
	switch callback := any(load).(type) {
	case func(*Context, ListOptions) (*pagination.Paginator[Record], error):
		t.records, t.paginatedRecords = callback, true
	case func(*Context, ListOptions) ([]Record, error):
		t.paginatedRecords = false
		t.records = func(ctx *Context, options ListOptions) (*pagination.Paginator[Record], error) {
			rows, err := callback(ctx, options)

			return pagination.New(rows, len(rows), pagination.Page{Number: 1, Size: options.PerPage}), err
		}
	}

	return t
}

// WithoutRecords removes the custom provider so another source can supply records.
func (t *Table) WithoutRecords() *Table {
	t.records, t.paginatedRecords = nil, false

	return t
}

// Columns replaces the columns in display order.
func (t *Table) Columns(columns ...Column) *Table {
	seen := map[string]bool{}
	for _, column := range columns {
		if nilResourceDefinition(column) || seen[column.columnBase().name] {
			panic("filament: table columns need unique names")
		}
		seen[column.columnBase().name] = true
	}
	t.columns = append([]Column{}, columns...)

	return t
}

// Filters sets the filters offered by the table and its inferred list.
func (t *Table) Filters[V []ListFilter | func(context.Context, []ListFilter) ([]ListFilter, error)](filters V) *Table {
	t.ensureNotFromResource("filters")
	t.defaults.Filters(filters)

	return t
}

// DefaultSort orders records by a readable attribute when no sort is requested.
func (t *Table) DefaultSort[V string | func(context.Context) (string, error)](column V) *Table {
	t.ensureNotFromResource("sorting")
	t.defaults.DefaultSort(column)

	return t
}

// DefaultSortDirection sets the direction for the default order.
func (t *Table) DefaultSortDirection[V db.Direction | func(context.Context) (db.Direction, error)](direction V) *Table {
	t.ensureNotFromResource("sorting")
	t.defaults.DefaultSortDirection(direction)

	return t
}

// Paginated sets the permitted page sizes.
func (t *Table) Paginated(sizes ...int) *Table {
	return t.PaginationPageOptions(sizes)
}

// PaginationPageOptions accepts fixed page sizes or a callback for each read.
func (t *Table) PaginationPageOptions[V []int | func(context.Context) ([]int, error)](sizes V) *Table {
	t.ensureNotFromResource("page sizes")
	t.defaults.PaginationPageOptions(sizes)

	return t
}

// DefaultPaginationPageOption selects the initial page size.
func (t *Table) DefaultPaginationPageOption[V int | func(context.Context) (int, error)](size V) *Table {
	t.ensureNotFromResource("page sizes")
	t.defaults.DefaultPaginationPageOption(size)

	return t
}

// RecordURL resolves the destination only when opening an available record.
func (t *Table) RecordURL[V string | func(ctx *Context, record Record) (string, error)](url V) *Table {
	switch value := any(url).(type) {
	case string:
		t.recordURL = func(*Context, Record) (string, error) { return value, nil }
	case func(*Context, Record) (string, error):
		if value == nil {
			panic("filament: RecordURL takes a callback, not nil")
		}
		t.recordURL = value
	}
	t.recordURLSet = true

	return t
}

// WithoutRecordURL disables navigation even when the resource supplies a URL.
func (t *Table) WithoutRecordURL() *Table {
	t.recordURL, t.recordURLSet = nil, true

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
		t.emptyState = func(*Context, *EmptyState) (Component, error) { return value, nil }

		return t.Slot("emptyState", []Component{value})
	case func(*Context, *EmptyState) (Component, error):
		if value == nil {
			panic("filament: EmptyState takes a callback, not nil")
		}
		t.emptyState = value

		return t.Slot("emptyState", t.emptyStateSchema)
	default:
		panic("filament: EmptyState takes a Component or a func(*Context, *EmptyState) (Component, error)")
	}
}

// WithoutEmptyState removes the customization, restoring the resource or table default.
func (t *Table) WithoutEmptyState() *Table {
	t.emptyState = nil

	return t.Slot("emptyState", t.emptyStateSchema)
}

// EmptyStateHeading replaces "No records" in the default empty state.
func (t *Table) EmptyStateHeading[V string | func(*Context) (string, error)](heading V) *Table {
	t.emptyHeading = new(NewProp[string](heading))

	return t
}

// Validate checks the source of a table mounted in a schema.
func (t *Table) Validate() error {
	if err := t.ComponentBase.Validate(); err != nil {
		return err
	}
	if t.resource != "" {
		return nil
	}
	if (t.query == nil) == (t.records == nil) || t.list != "" || len(t.columns) == 0 {
		return errors.New("filament: a standalone table needs columns and either a query or custom records")
	}
	if t.records != nil && t.paginatedRecords != (t.defaults.sizes != nil) {
		return errors.New("filament: return a paginator for a paginated table and a slice otherwise")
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

type tableRead uint8

const (
	renderTable tableRead = iota
	getRecords
	openRecord
)

type tableArguments struct {
	Filters   map[string]any `json:"filters,omitempty"`
	Sort      *string        `json:"sort"`
	Direction *string        `json:"direction"`
	Page      *int           `json:"page"`
	PerPage   *int           `json:"perPage"`
	Key       string         `json:"key,omitempty"`
}

// Methods reloads the selected page for both reads, including opening a row.
func (t *Table) Methods() map[string]Method {
	return map[string]Method{
		"getRecords": NewMethod(func(ctx *Context, arguments tableArguments) (any, error) {
			return t.read(ctx, arguments, getRecords)
		}),
		"openRecord": NewMethod(func(ctx *Context, arguments tableArguments) (any, error) {
			return t.read(ctx, arguments, openRecord)
		}),
	}
}

func (t *Table) ensureNotFromResource(setting string) {
	if t.resource != "" {
		panic("filament: configure " + setting + " on the table passed to the resource's Table method, not on the table GetTable returns")
	}
}

// registeredResource reads through the resource on the request's panel, which
// carries the panel's restrictions and tenancy, never through the resource
// that returned the table.
func (t *Table) registeredResource(ctx *Context) (ResourceReader, error) {
	resource, err := memoOf(ctx).panel.Resource(t.resource)
	if err != nil {
		return nil, err
	}
	if resource.resourceModel() != t.resourceModel {
		return nil, fmt.Errorf("filament: the panel's %q resource isn't for the %s model this table belongs to", t.resource, t.resourceModel)
	}

	return resource, nil
}

func (t *Table) emptyStateSchema(ctx *Context) ([]Component, error) {
	if t.statePath != "" {
		// The slot is inside StatePath, but both callbacks belong to the table.
		ctx.where.container, _ = relativeScope(ctx.where.container, nil, "../")
	}
	configure, heading := t.emptyState, t.emptyHeading
	if t.resource != "" {
		resource, err := t.registeredResource(ctx)
		if err != nil {
			return nil, err
		}
		if defaults := resource.resourceTable(); defaults != nil {
			if configure == nil {
				configure = defaults.emptyState
			}
			heading = cmp.Or(heading, defaults.emptyHeading)
		}
	}

	state := NewEmptyState("No records").Icon("tables::empty-state").IconColor(ColorGray).Contained(false)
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
		if settings := column.columnBase(); settings.state == nil && !yield(settings.Attribute) {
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
	maps.DeleteFunc(options.Filters, func(_ string, value any) bool { return value == nil || value == "" })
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

func (t Table) read(ctx *Context, arguments tableArguments, operation tableRead) (any, error) {
	var resource ResourceReader
	if t.resource != "" {
		var err error
		resource, err = t.registeredResource(ctx)
		if err != nil {
			return nil, err
		}
		if defaults := resource.resourceTable(); defaults != nil {
			if t.columns == nil {
				t.columns = defaults.columns
			}
			if !t.recordURLSet {
				t.recordURL = defaults.recordURL
			}
		}
	}
	if len(t.columns) == 0 {
		return nil, errors.New("filament: a table needs columns")
	}
	if operation == openRecord && (t.recordURL == nil || arguments.Key == "") {
		return nil, web.Errorf(http.StatusNotFound, "Not found")
	}
	request, err := arguments.options()
	if err != nil {
		return nil, wire.InvalidArguments("arguments", "The table selection is invalid.")
	}
	request.List = t.list
	page, selection, err := t.load(ctx, resource, request, operation != openRecord)
	if field, invalid := errors.AsType[InvalidSelection](err); invalid {
		return nil, wire.InvalidArguments("arguments."+string(field), "The table selection is invalid.")
	}
	if err != nil {
		return nil, err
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
		if key == "" || seen[key] {
			return nil, errors.New("filament: table records need unique non-empty keys")
		}
		identities[index], seen[key] = key, true
	}
	if operation == openRecord {
		index := slices.Index(identities, arguments.Key)
		if index < 0 {
			return nil, web.Errorf(http.StatusNotFound, "Not found")
		}
		row := rows[index]
		if resource != nil {
			found, err := resource.Find(ctx, row.Key, []string{}...)
			if err != nil {
				return nil, err
			}
			if found == nil {
				return nil, web.Errorf(http.StatusNotFound, "Not found")
			}
			key, err := keys.Model(found.Key)
			if err != nil {
				return nil, err
			}
			if key != arguments.Key {
				return nil, web.Errorf(http.StatusNotFound, "Not found")
			}
		}
		url, err := t.recordURL(ctx.Clone(), row)
		if err == nil && url == "" {
			return nil, web.Errorf(http.StatusNotFound, "Not found")
		}

		return url, err
	}

	props, err := t.props(ctx, request, selection, rows, identities, page.Total())
	if err != nil {
		return nil, err
	}
	if operation == getRecords && len(rows) == 0 {
		// The draft may have changed since the table's schema last rendered.
		resolved := ctx.where.tree
		children := resolved.entries[resolved.indexOf(ctx.where.key)].children
		props["emptyState"], err = resolved.renderAll(ctx, children, ctx.State)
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

func (t *Table) load(ctx *Context, resource ResourceReader, request ListOptions, controls bool) (*pagination.Paginator[Record], *resolvedList, error) {
	read := listRead{table: t, controls: controls}
	if resource != nil {
		return resource.paginate(ctx, read, request)
	}
	if t.query != nil {
		return t.query(ctx, read, request)
	}
	fields := map[string]resourceField{}
	for attribute := range t.bindings {
		fields[attribute.name] = resourceField{attribute: attribute}
	}
	defaults := t.defaults
	if defaults.sizes == nil {
		if request.Page > 1 {
			return nil, nil, InvalidSelection("page")
		}
		defaults.Paginated(10)
	}
	selection, err := defaults.resolve(ctx, request, fields, read)
	if err != nil {
		return nil, nil, err
	}
	page, err := t.records(ctx.Clone(), selection.options)
	if !t.paginatedRecords {
		selection.sizes = []int{}
	}

	return page, selection, err
}

func (t *Table) props(ctx *Context, request ListOptions, selection *resolvedList, rows []Record, identities []string, total int) (map[string]any, error) {
	state := NewFormState(request.Filters)
	controls, err := resolveTree(NewSchema(selection.controls...), nil, resolveMode{live: true, ctx: ctx.Context, state: state})
	if err != nil {
		return nil, err
	}
	filters, err := controls.renderRoots(ctx.Context, state)
	if err != nil {
		return nil, err
	}
	headers := make([]map[string]any, 0, len(t.columns))
	visible := make([]Column, 0, len(t.columns))
	for _, column := range t.columns {
		settings := column.columnBase()
		sortable, readable := selection.sortable[settings.name]
		if settings.state == nil && !readable {
			continue
		}
		label, err := settings.label.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		headers = append(headers, map[string]any{"name": settings.name, "label": label, "sortable": sortable})
		visible = append(visible, column)
	}
	records := make([]map[string]any, len(rows))
	for index, row := range rows {
		cells := make([]wireNode, len(visible))
		for position, column := range visible {
			cells[position], err = column.columnBase().cell(ctx, column, row)
			if err != nil {
				return nil, err
			}
		}
		records[index] = map[string]any{"key": identities[index], "cells": cells}
	}

	return map[string]any{
		"columns": headers, "records": records, "filters": filters,
		"sort": wire.TextOrNull(request.Sort), "direction": cmp.Or(request.Direction, "asc"),
		"page": selection.options.Page, "perPage": selection.options.PerPage,
		"paginationPageOptions": selection.sizes, "total": total,
		"hasRecordUrl": t.recordURL != nil,
	}, nil
}
