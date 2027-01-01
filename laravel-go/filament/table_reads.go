package filament

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/pagination"
)

func (s *resolvedList) tableCursorSource(ctx *Context, read listRead) []any {
	if s.mode != PaginationModeCursor {
		return nil
	}
	source := []any{"table", ctx.where.key}
	if list := read.table.list; list != nil {
		source = append(source, list.slug, list.name)
	}
	if tab := read.tab; tab != nil {
		source = append(source, tab.key, tab.list)
	}
	if request := ctx.Request(); request != nil {
		source = append(source, request.URL.Path, memoOf(ctx).surfacePath)
	}

	return source
}

func (s *resolvedList) recordFor(record Record, name string) Record {
	if len(s.inputs) == 0 {
		return record
	}
	values := map[string]any{}
	for column, value := range record.Attributes {
		if _, bound := s.fields[column]; bound || slices.Contains(s.inputs[name], column) {
			values[column] = value
		}
	}
	record.Attributes = values

	return record
}

func readColumns(key string, fields map[string]resourceField) []string {
	columns := []string{key}
	for _, name := range slices.Sorted(maps.Keys(fields)) {
		if read := fields[name].related; read != nil {
			name = read.local.Column
		}
		if !slices.Contains(columns, name) {
			columns = append(columns, name)
		}
	}

	return columns
}

type tableProjection struct {
	relatedProjection
	public    map[string]resourceField
	bound     map[string]bool
	columns   map[string]*columnSettings
	related   map[string]*relatedValue
	summaries []*relatedValue
	only      []string
}

func (r *Resource[T]) tableFields(ctx *Context, read *listRead, only []string) (*tableProjection, error) {
	table := read.table
	requested := map[string]*Attribute{}
	projection := &tableProjection{bound: map[string]bool{}, columns: map[string]*columnSettings{}, related: map[string]*relatedValue{}, only: only}
	projection.table = table
	for attribute := range table.bindings {
		projection.bound[attribute.name] = true
		if table.defaults.only == nil || slices.Contains(table.defaults.only, attribute.name) {
			requested[attribute.name] = attribute
		}
	}
	if r != nil && r.attributes != nil {
		read.declared = map[string]bool{}
		projection.declared = read.declared
		var err error
		projection.definitions, err = r.attributeDefinitions(ctx, read.declared)
		if err != nil {
			return nil, err
		}
	}
	filters, err := table.defaults.resolvedFilters(ctx)
	if err != nil {
		return nil, err
	}
	// A query builder can compare any related value or aggregate column.
	queriesRelated := slices.ContainsFunc(filters, func(filter ListFilter) bool {
		_, ok := filter.(*QueryBuilder)

		return ok
	})
	// Search all authorized bindings before projecting the visible cells.
	read.searchFields = map[string]bool{}
	for _, column := range table.columns {
		settings := column.columnBase()
		if settings.state == nil && !settings.bound() {
			projection.columns[settings.name] = settings
			if queriesRelated || settings.sortable != nil || settings.sortQuery != nil || settings.search.enabled != nil || slices.ContainsFunc(table.defaults.sortQueries, func(sort listSort) bool { return sort.name == settings.name }) {
				requested[settings.name] = settings.Attribute
			}
			if names, ok := settings.sortQuery.([]string); ok && settings.aggregate == nil {
				for _, name := range names {
					name = settings.mappedName(name)
					if requested[name] == nil {
						requested[name] = NewAttribute(name)
					}
				}
			}
		}
		if settings.search.enabled != nil && settings.state == nil {
			read.searchFields[settings.name] = true
		}
		if settings.search.query == nil {
			for _, name := range settings.search.columns {
				read.searchFields[settings.mappedName(name)] = true
			}
		}
	}
	for _, name := range table.search.extra.columns {
		read.searchFields[name] = true
	}
	for name := range read.searchFields {
		if !projection.bound[name] && requested[name] == nil {
			requested[name] = NewAttribute(name)
		}
	}
	fields, denied, err := projection.resolveFields(ctx, r, requested, read.searchFields)
	if err != nil {
		return nil, err
	}
	read.denied = denied
	read.related = map[string]*relatedValue{}
	for name, value := range projection.related {
		// A decision made on each record cannot be reproduced in a SQL predicate or order.
		if value != nil && !value.field.attribute.checksView() {
			read.related[name] = value
		}
	}
	maps.DeleteFunc(read.searchFields, func(name string, _ bool) bool {
		_, readable := fields[name]

		return !readable && read.related[name] == nil
	})
	// Search-only inputs must not become sortable, filterable or visible to cells.
	maps.DeleteFunc(fields, func(name string, _ resourceField) bool { return !projection.bound[name] })
	projection.public = fields

	return projection, nil
}

func (p *tableProjection) resolveFields[T any](ctx *Context, resource *Resource[T], requested map[string]*Attribute, searchFields map[string]bool) (map[string]resourceField, map[string]bool, error) {
	if len(requested) == 0 {
		return map[string]resourceField{}, map[string]bool{}, nil
	}
	names := intersectAllowed(slices.Sorted(maps.Keys(requested)), p.only)
	// Access to a pivot value depends only on the owner, which the column checks.
	var pivot []string
	names = slices.DeleteFunc(names, func(name string) bool {
		column := p.columns[name]
		if column == nil || !isPivotAttribute(column.attributeCase) {
			return false
		}
		pivot = append(pivot, name)

		return true
	})
	if resource != nil && resource.attributes != nil {
		allowed, err := p.definitions.readable(ctx, names)
		if err != nil {
			return nil, nil, err
		}
		names = nil
		for _, attribute := range allowed {
			names = append(names, attribute.name)
			if p.columns[attribute.name] != nil || strings.Contains(attribute.name, ".") {
				requested[attribute.name] = attribute
				continue
			}
			if attribute.options != nil && requested[attribute.name].options == nil {
				column := *requested[attribute.name]
				column.options = attribute.options
				requested[attribute.name] = &column
			}
			// Resource checks narrow search without changing the column's display or sorting.
			if searchFields[attribute.name] {
				searchFields[attribute.name], err = resourceAllowed(attribute.ViewAuthorization(ctx, nil))
				if err != nil {
					return nil, nil, err
				}
			}
		}
	}
	attributes := make([]*Attribute, 0, len(names)+len(pivot))
	for _, name := range pivot {
		attributes = append(attributes, NewAttribute(name))
	}
	for _, name := range names {
		attribute := requested[name]
		if column := p.columns[name]; column != nil && column.attributeCase != nil {
			declared := NewAttributeFromAttribute(column.attributeCase)
			readable, err := isReadable(ctx, declared.readable, declared.readableUsing)
			if err != nil {
				return nil, nil, err
			}
			if !readable {
				continue
			}
			if attribute != column.Attribute && attribute.checksView() {
				declared.AuthorizeView(func(ctx *Context) error {
					return attribute.ViewAuthorization(ctx, ctx.subjectInstance())
				})
			}
			attributes = append(attributes, declared)

			continue
		}
		attributes = append(attributes, attribute)
	}
	attributes, denied, err := viewableWithoutRecord(ctx, attributes)
	if err != nil {
		return nil, nil, err
	}
	var related []*Attribute
	attributes = slices.DeleteFunc(attributes, func(attribute *Attribute) bool {
		if p.columns[attribute.name] == nil && !strings.Contains(attribute.name, ".") {
			return false
		}
		related = append(related, attribute)

		return true
	})
	fields, err := resource.modelFields(ctx, attributes)
	if err != nil || len(related) == 0 {
		return fields, denied, err
	}
	for _, attribute := range related {
		name := attribute.name
		value, resolved := p.related[name]
		if !resolved {
			var aggregate *columnAggregate
			if column := p.columns[name]; column != nil {
				aggregate = column.aggregate
			}
			value, err = p.target(ctx, resource, name, aggregate, attribute)
			if err != nil {
				return nil, nil, err
			}
			p.related[name] = value
		}
		if value == nil || searchFields != nil {
			continue
		}
		if value.operation == "" {
			fields[name] = value.field
		} else {
			p.summaries = append(p.summaries, value)
		}
	}

	return fields, denied, err
}

func tablePage[T any](ctx *Context, query *model.Builder[T], resource *Resource[T], list *RecordList, only []string, read listRead, request ListOptions) (*RecordPage, *resolvedList, error) {
	table := read.table
	key, keyType := modelKey[T]()
	if read.key != "" {
		request.Page, request.Cursor = 1, ""
	}
	projection, err := resource.tableFields(ctx, &read, only)
	if err != nil {
		return nil, nil, err
	}
	if option := read.reorderOption; option != nil {
		option.column = strings.TrimPrefix(option.column, modelTable[T]()+".")
		if err := read.checkReorderPosition(ctx, projection.definitions, projection.public); err != nil {
			return nil, nil, err
		}
	}
	var position db.Field
	if reorder := read.reordering; reorder != nil {
		field, err := persistenceColumn[T](reorder.column)
		if err != nil || field.Column == key.Column {
			return nil, nil, errors.New("filament: reorder records by a position column on the model")
		}
		position = field
		if resource == nil && !reflect.DeepEqual(query, query.On(nil)) {
			return nil, nil, errors.New("filament: reordering requires a query on the request connection")
		}
	}
	public := projection.public
	read.checkModel = checkFilterModels[T]
	read.modelColumn = persistenceColumn[T]
	read.groupFields = func(names []string) (map[string]resourceField, error) {
		return resource.groupingFields(ctx, names, only, projection.definitions, table)
	}
	selection, err := read.resolveTable(ctx, &table.defaults, request, public)
	if err != nil || read.controlsOnly && table.picker == nil {
		return nil, selection, err
	}
	if err := table.checkGroupsOnly(ctx, selection); err != nil {
		return nil, nil, err
	}
	if resource != nil {
		query, err = resource.tableQuery(ctx, list, read.tab, selection.mode)
		if err != nil {
			return nil, nil, err
		}
	}
	if picker := table.picker; picker != nil {
		if picker.Query != nil && picker.Query != query {
			related, ok := picker.Query.(*model.Builder[T])
			if !ok || !reflect.DeepEqual(query, query.On(nil)) {
				return nil, nil, errors.New("filament: the table and relationship must use the same model and connection")
			}
			query = restrictQuery(related, query.Reorder().Select(key.Column), key.Column, selection.mode)
		}
	}
	fields := public
	if manager := selection.columns; manager != nil {
		selection.inputs = map[string][]string{}
		private := map[string]*Attribute{}
		fields = map[string]resourceField{}
		// A user preference must not change the inputs of a visibility,
		// state or default callback. Requires still adds inputs only to its own column.
		if table.hasColumnsLayout || table.stylesRecordsByRecord() || slices.ContainsFunc(manager.visible, func(column Column) bool {
			layout := column.layoutBase()

			return column.columnBase().stateCallback || column.columnBase().fallbackCallback || layout.hidden.hasCallback() ||
				layout.visible != nil && layout.visible.hasCallback() || layout.hasDynamicBreakpoints()
		}) {
			maps.Copy(fields, public)
		}
		for _, column := range manager.visible {
			settings := column.columnBase()
			if field, ok := public[settings.name]; ok {
				fields[settings.name] = field
			}
			names, err := settings.requires.Resolve(ctx)
			if err != nil {
				return nil, nil, err
			}
			if settings.state == nil && !settings.bound() {
				names = append(slices.Clip(names), settings.name)
			}
			for _, name := range names {
				if strings.TrimSpace(name) == "" {
					return nil, nil, errors.New("filament: Requires needs non-empty attribute names")
				}
				if !projection.bound[name] {
					private[name] = NewAttribute(name)
					selection.inputs[settings.name] = append(selection.inputs[settings.name], name)
				}
			}
		}
		if len(private) > 0 {
			additional, _, err := projection.resolveFields(ctx, resource, private, nil)
			if err != nil {
				return nil, nil, err
			}
			maps.Copy(fields, additional)
		}
	}
	selection.source = selection.tableCursorSource(ctx, read)
	selection.standaloneQuery = resource == nil
	selection.scopeQueryKeys = resource == nil && (read.bulkActions || read.unpaginated || len(table.relationships) > 0)
	if selection.scopeQueryKeys && !reflect.DeepEqual(query, query.On(nil)) {
		return nil, nil, errors.New("filament: selection, exports and related columns require a query on the request connection")
	}
	// Visible columns resolve their related values after sorts and searches chose theirs.
	summaryValues := map[string]*relatedValue{}
	for name, value := range projection.related {
		if value != nil && !value.field.attribute.checksView() {
			summaryValues[name] = value
		}
	}
	if read.summarize {
		if selection.summaries, err = table.tableSummaryPlan(ctx, selection, summaryValues); err != nil {
			return nil, nil, err
		}
	}
	if selection.columns != nil && selection.columns.hasEditable || read.reordering != nil && read.reordering.operation == saveOrder {
		read.withSubjects = true
		selection.editor = newTableEditor(resource, key.Column)
	}
	if read.withSubjects {
		selection.actionSubjects = make(map[string]func(*Context) (*Context, error))
		// On overrides the request connection, which registered handlers use to reload a key.
		selection.explicitConnection = resource == nil && !reflect.DeepEqual(query, query.On(nil))
	}
	query, err = table.restrictQuery(ctx, query, selection, key.Column)
	if err != nil {
		return nil, nil, err
	}
	if relation := table.relationship; relation != nil {
		selection.source = []any{selection.source, relation.name, relation.owner, selection.links != nil}
	}
	// Select leaves the model builder, losing With and On. Only project an
	// untouched standalone builder: Laravel doesn't expose those settings.
	// tenantquery:allow model.Query: Compare with a fresh builder without executing it.
	grouped := resource == nil && table.relationship == nil && read.reordering == nil && !selection.scopeQueryKeys && !reflect.DeepEqual(query, model.Query[T]())
	if read.key != "" {
		if selection.links != nil {
			selection.links = selection.links.WhereEq(table.relationship.linkColumn, read.key)
		} else if lookup, ok := parseKey(keyType, read.key); ok {
			query = query.WhereEq(key.Column, lookup)
		} else {
			query = query.WhereRaw("0 = 1")
		}
	}
	if grouped {
		// Deduplicate joined models without comparing JSON. Match the cursor's
		// index order so SQLite can stop grouping as soon as the page is full.
		group := []string{key.Column}
		if sort := selection.cursorColumn; sort != "" && sort != key.Column {
			group = []string{sort, key.Column}
		}
		query = query.Reorder().GroupBy(group...)

		if table.picker == nil {
			return paginateModels(ctx, query, key, selection, fields, nil)
		}
	}
	query, outer, err := selection.listQuery(ctx, query, key.Column)
	if err != nil {
		return nil, nil, err
	}
	if table.picker != nil {
		// Recheck the fixed list and tenant scope, not the current page or filters.
		fixed := query.Reorder()
		if outer != nil {
			fixed = restrictQuery(outer, fixed.Select(key.Column), key.Column, selection.mode)
		}
		selection.tableRecords = newTableSource(ctx, table, resource, selection, fixed)
		if read.controlsOnly {
			return nil, selection, nil
		}
	}
	query, err = selection.filteredPageQuery(ctx, query, outer, key.Column)
	if err != nil {
		return nil, nil, err
	}
	summarized, err := bindSummaries(ctx, selection, query)
	if err != nil {
		return nil, nil, err
	}
	if reorder := read.reordering; reorder != nil && reorder.operation == saveOrder {
		if err := reorder.prepareWrite(ctx, query.Reorder(), resource, key.Column); err != nil {
			return nil, nil, err
		}
	}
	if read.bulkActions || read.unpaginated {
		// Capture the mounted table's actual predicates, before the cursor or page bounds.
		if read.unpaginated {
			selection.tableRecords = newTableSource(ctx, table, resource, selection, query)

			return nil, selection, nil
		}
		selection.tableRecords = newTableSource(ctx, table, resource, selection, query.Reorder())
	}
	output := fields
	fields = selection.groupInputs(fields)
	summaries := projection.summaries
	columns := readColumns(key.Column, fields)
	if read.withSubjects || read.reordering != nil || checksRecords(fields) || slices.ContainsFunc(summaries, func(value *relatedValue) bool { return value.field.attribute.checksView() }) {
		// Actions and an attribute's view decision get the whole record.
		for _, field := range db.Fields(reflect.TypeFor[T]()) {
			if !slices.Contains(columns, field.Column) {
				columns = append(columns, field.Column)
			}
		}
	}
	page := pagination.Page{Number: selection.options.Page, Size: selection.options.PerPage}
	if sort := selection.cursorColumn; sort != "" && !slices.Contains(columns, sort) {
		columns = append(columns, sort)
	}
	var positions []cursorPosition
	var pickerModels []T
	load := func(_ context.Context, bounded *db.Query) ([]Record, error) {
		if read.reordering != nil && read.reordering.operation == saveOrder {
			bounded = bounded.LockForUpdate()
		}
		models := pickerModels
		var values []map[string]any
		if table.picker == nil || len(summaries) > 0 {
			if table.picker != nil {
				bounded = bounded.WhereIn(key.Column, model.Keys(models))
			}
			models, values, err = tableModels[T](ctx, bounded, columns, summaries, selection)
			if err != nil {
				return nil, err
			}
		}
		if reorder := read.reordering; reorder != nil {
			// Simple pagination reads one extra record to detect the next page.
			count := len(models)
			if reorder.paginated {
				count = min(count, page.Size)
			}
			reorder.slots, reorder.versions = make([]any, count), make([]string, count)
			for index := range count {
				reorder.slots[index] = displayValue(position.Value(reflect.ValueOf(models[index])))
				if resource != nil {
					reorder.versions[index], err = resource.readIdentifier(ctx, &models[index])
					if err != nil {
						return nil, err
					}
				}
			}
		}
		if selection.mode == PaginationModeCursor {
			boundaries, err := selection.positions(models, key)
			if err != nil {
				return nil, err
			}
			if selection.links != nil {
				for index := range boundaries {
					boundaries[index].Link = selection.linkKeys[len(positions)+index]
				}
			}
			positions = append(positions, boundaries...)
		}
		rows := make([]Record, len(models))
		for index, record := range models {
			if rows[index], err = selection.projectRow(ctx, record, key, fields, resource); err != nil {
				return nil, err
			}
			if values != nil {
				maps.Copy(rows[index].Attributes, values[index])
			}
		}

		if err := loadRelated(ctx, models, rows, fields); err != nil {
			return nil, err
		}

		return rows, selection.describeGroups(ctx, rows, output)
	}
	selected := selection.selectRows(query, columns, key.Column)
	if table.picker != nil {
		var total int
		pickerModels, total, err = table.pickerModels(ctx, query, selection)
		if err != nil {
			return nil, nil, err
		}
		rows, err := load(ctx, selected)
		if err != nil {
			return nil, nil, err
		}
		result, err := selection.finishPage(ctx, rows, positions)
		if err != nil {
			return nil, nil, err
		}
		result.total = total

		return result, selection, nil
	}
	if read.reordering != nil && !read.reordering.paginated {
		rows, err := load(ctx, selected)

		return &RecordPage{total: len(rows), items: rows, selection: selection}, selection, err
	}
	if summarized != nil && summarized.groupsOnly {
		result, err := summarized.groupsOnlyPage(ctx, selection, func(records []any) ([]Record, error) {
			return load(ctx, query.Reorder().WhereIn(key.Column, records).Select(columns...))
		})

		return result, selection, err
	}
	var result *RecordPage
	if selection.mode != PaginationModeDefault {
		rows, err := selection.loadUncounted(ctx, query, key.Column, func(bounded *model.Builder[T]) ([]Record, error) {
			return load(ctx, selection.selectRows(bounded, columns, key.Column))
		})
		if err != nil {
			return nil, nil, err
		}
		if result, err = selection.finishPage(ctx, rows, positions); err != nil {
			return nil, nil, err
		}
	} else {
		results, err := selected.PaginateFunc(ctx, page, load)
		if err != nil {
			return nil, nil, err
		}
		result = countedPage(results, selection)
	}

	return result, selection, summarized.finish(ctx, selection, result)
}

// Keep model instances out of the projected records that columns and URLs see.
// Check view access only for rows on the final page, not the cursor lookahead.
func (s *resolvedList) projectRow[T any](ctx context.Context, record T, key db.Field, fields map[string]resourceField, resource *Resource[T]) (Record, error) {
	row, err := projectModel(ctx, record, key, fields)
	if err != nil || s.actionSubjects == nil {
		return row, err
	}
	identity, err := keys.Model(row.Key)
	if err != nil {
		return Record{}, err
	}
	s.actionSubjects[identity] = func(ctx *Context) (*Context, error) {
		if resource != nil {
			if err := resource.AuthorizeView(ctx, &record); err != nil {
				if s.reordering == nil || s.reordering.operation != saveOrder {
					_, err = resourceAllowed(err)
				}

				return nil, err
			}
			if source, ok := s.tableRecords.(*tableSource[T]); ok && source.visible != nil {
				source.visible[identity] = record
			}
		}
		here := recordContext(ctx, &record)
		here.subject.resource = resource
		here.subject.explicitConnection = s.explicitConnection

		return here, nil
	}

	return row, nil
}

func modelTable[T any]() string {
	if named, ok := any(new(T)).(interface{ TableName() string }); ok {
		return named.TableName()
	}

	return db.TableName(reflect.TypeFor[T]().Name())
}

// Scan summaries alongside the page, without requiring synthetic attributes
// or aggregate fields on the application's model.
func tableModels[T any](ctx *Context, query *db.Query, columns []string, summaries []*relatedValue, selection *resolvedList) ([]T, []map[string]any, error) {
	// Groups-only headings load one representative model, not its individual links.
	links := selection != nil && selection.links != nil && !selection.groupsOnly
	if len(summaries) == 0 && !links {
		models, err := query.Get[T](ctx)

		return models, nil, err
	}
	parent := reflect.TypeFor[T]()
	var fields []db.Field
	var scan []reflect.StructField
	for _, field := range db.Fields(parent) {
		if slices.Contains(columns, field.Column) {
			fields = append(fields, field)
			scan = append(scan, reflect.StructField{Name: fmt.Sprintf("Column%d", len(scan)), Type: parent.FieldByIndex(field.Index).Type, Tag: reflect.StructTag(fmt.Sprintf("db:%q", field.Column))})
		}
	}
	for index, summary := range summaries {
		sub, err := summary.scalar()
		if err != nil {
			return nil, nil, err
		}
		alias := fmt.Sprintf("filament_aggregate_%d", index)
		query = query.SelectSub(sub, alias)
		valueType := reflect.TypeFor[int64]()
		switch summary.operation {
		case "exists":
			valueType = reflect.TypeFor[bool]()
		case "pivot":
			valueType = summary.field.columnType
			for valueType.Kind() == reflect.Pointer {
				valueType = valueType.Elem()
			}
			valueType = reflect.PointerTo(valueType)
		case "count":
		default:
			valueType = reflect.TypeFor[*float64]()
			if summary.operation != "avg" {
				columnType := summary.field.columnType
				if columnType.Kind() == reflect.Pointer {
					columnType = columnType.Elem()
				}
				switch columnType.Kind() {
				case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
					valueType = reflect.TypeFor[*int64]()
				case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64:
					valueType = reflect.TypeFor[*uint64]()
				}
			}
		}
		scan = append(scan, reflect.StructField{Name: fmt.Sprintf("Summary%d", index), Type: valueType, Tag: reflect.StructTag(fmt.Sprintf("db:%q", alias))})
	}
	if links {
		scan = append(scan, reflect.StructField{Name: "Link", Type: reflect.TypeFor[string](), Tag: `db:"filament_link_key"`})
	}
	rows := reflect.New(reflect.SliceOf(reflect.StructOf(scan)))
	if err := query.GetInto(ctx, rows.Interface()); err != nil {
		return nil, nil, err
	}
	models := make([]T, rows.Elem().Len())
	values := make([]map[string]any, len(models))
	for index := range models {
		row := rows.Elem().Index(index)
		if links {
			selection.linkKeys = append(selection.linkKeys, row.Field(len(scan)-1).String())
		}
		for position, field := range fields {
			field.Value(reflect.ValueOf(&models[index]).Elem()).Set(row.Field(position))
		}
		values[index] = map[string]any{}
		for position, summary := range summaries {
			if attribute := summary.field.attribute; attribute.checksView() {
				allowed, err := resourceAllowed(attribute.ViewAuthorization(ctx, &models[index]))
				if err != nil {
					return nil, nil, err
				}
				if !allowed {
					continue
				}
			}
			values[index][summary.name] = displayValue(row.Field(len(fields) + position))
		}
	}

	return models, values, nil
}
