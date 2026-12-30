package filament

import (
	"context"
	"encoding/json"
	"errors"
	"maps"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

type exportInput struct {
	Component, List, Tab string
	Filters              map[string]any
	Search               *string
	ColumnSearches       map[string]string
	SearchTargets        map[string]selectionSearchTargets
	Sort, Direction      *string
	Targets              map[string]string
	Format               ExportFormat
	Headers              map[string]string
	Options              json.RawMessage
	Limits               fileLimits
}

type resolvedExport[T any] struct {
	settings *exportSettings
	input    exportInput
	formats  []ExportFormat
	columns  []resolvedExportColumn
	mapping  bool
	visible  map[string]bool
	source   *tableSource[T]
}

type resolvedExportColumn struct {
	*ExportColumn
	field   resourceField
	summary *relatedValue
	parent  *Attribute
}

func (r *modelRecords[T]) resolveExport(ctx *Context, settings *exportSettings, stored *exportInput) (*resolvedExport[T], error) {
	tree := ctx.where.tree
	action := tree.indexOf(ctx.where.key)
	if action < 0 || stored != nil && stored.Limits.ChunkSize < 1 {
		return nil, auth.DenyAsNotFound()
	}
	table, index := tree.actionTable(action)
	export := &resolvedExport[T]{settings: settings}
	if table != nil {
		if err := export.resolveTable(ctx, table, index, r, stored); err != nil {
			return nil, err
		}
	} else {
		if r.scope != nil || settings.bulk || stored != nil && (stored.Component != "" || stored.Targets != nil) {
			return nil, auth.DenyAsNotFound()
		}
		// An unsupported table slot must not fall back to the entire model.
		for _, ancestor := range tree.ancestors(action) {
			if _, inside := tree.entries[ancestor].component.(*Table); inside {
				return nil, auth.DenyAsNotFound()
			}
		}
		if method := memoOf(ctx).method; stored == nil && (method == nil || method.Table != nil) {
			return nil, auth.DenyAsNotFound()
		}
		query, err := r.query(ctx, nil)
		if err != nil {
			return nil, err
		}
		export.source = &tableSource[T]{modelRecords: r, filtered: query.OrderBy(r.key.Column)}
		if stored != nil {
			export.input = *stored
		}
	}
	var only []string
	if table != nil && r.host == nil {
		only = table.withStandaloneList().defaults.only
	} else if r.host != nil {
		// Only an explicit list projection limits the exporter, not the displayed columns.
		only = r.host.tableOnly(export.input.List, r.host.listDefinition(export.input.List))
	}
	if err := export.resolveColumns(ctx, table, only); err != nil {
		return nil, err
	}
	formats, err := settings.availableFormats(ctx)
	if err != nil {
		return nil, err
	}
	export.formats = formats
	if stored != nil {
		if len(export.columns) == 0 || !slices.Contains(formats, stored.Format) {
			return nil, auth.DenyAsNotFound()
		}

		return export, nil
	}
	export.mapping, err = settings.mapping.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if table == nil {
		visibleOnly, err := settings.visibleOnly.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if visibleOnly {
			return nil, errors.New("filament: visible export columns require a table")
		}
	}

	return export, nil
}

func (e *resolvedExport[T]) resolveTable(ctx *Context, table *Table, index int, records *modelRecords[T], stored *exportInput) error {
	tree := ctx.where.tree
	settings := e.settings
	if table.query == nil {
		return auth.DenyAsNotFound()
	}
	component := tree.entries[index].key
	var arguments tableArguments
	if stored == nil {
		method := memoOf(ctx).method
		if method == nil || method.Table["component"] != component || settings.bulk != (method.Table["selection"] != nil) {
			return auth.DenyAsNotFound()
		}
		if _, row := method.Table["key"]; row {
			return auth.DenyAsNotFound()
		}
		raw, err := json.Marshal(method.Table)
		if err != nil {
			return err
		}
		if err := json.Unmarshal(raw, &arguments); err != nil {
			return wire.InvalidArguments("table", localization.Get(ctx, "filament-tables::validation.invalid_selection"))
		}
		arguments.Page, arguments.PerPage, arguments.Cursor = nil, nil, nil
	} else {
		if stored.Component != component || settings.bulk != (stored.Targets != nil) || settings.bulk && len(stored.Targets) == 0 {
			return auth.DenyAsNotFound()
		}
		arguments.Filters, arguments.Sort, arguments.Direction = stored.Filters, stored.Sort, stored.Direction
		if stored.Tab != "" {
			arguments.Tab, _ = json.Marshal(stored.Tab)
		}
	}
	here := tree.contextFor(ctx, index, ctx.State)
	if settings.bulk && stored == nil {
		clear, err := table.clearWhenFiltered.Resolve(here)
		if err != nil {
			return err
		}
		pageOnly, err := table.pageOnly.Resolve(here)
		if err != nil {
			return err
		}
		if !clear && !pageOnly {
			// Retained keys may span several searches and filters.
			arguments.Filters = map[string]any{}
			arguments.Search, arguments.ColumnSearches = nil, nil
		}
	}
	tab, err := table.activeTab(here, arguments.Tab)
	if err != nil {
		return err
	}
	options, err := arguments.options()
	if err != nil {
		return err
	}
	if stored != nil {
		options.Search, options.ColumnSearches = stored.Search, stored.ColumnSearches
	}
	_, list, err := table.load(here, options, listRead{table: table, tab: tab, controls: true, sortColumns: table.columns, unpaginated: true})
	if err != nil {
		return err
	}
	source, ok := list.tableRecords.(*tableSource[T])
	if !ok || !source.matches(records) {
		return auth.DenyAsNotFound()
	}
	e.source = source
	input := exportInput{
		Component: component, List: table.listName(tab), Filters: list.appliedFilters,
		Search: list.options.Search, ColumnSearches: list.options.ColumnSearches,
		Sort: arguments.Sort, Direction: arguments.Direction,
	}
	if tab != nil {
		input.Tab = tab.key
	}
	if stored != nil {
		if input.List != stored.List || input.Tab != stored.Tab || !list.matchesSearchTargets(stored.SearchTargets) {
			return auth.DenyAsNotFound()
		}
		e.input = *stored

		return nil
	}
	if !settings.bulk {
		input.SearchTargets = list.selectionSearchTargets()
	}
	e.input = input
	visibleOnly, err := settings.visibleOnly.Resolve(ctx)
	if err != nil {
		return err
	}
	if visibleOnly {
		manager, err := table.resolveColumns(here, list, &tableArguments{ColumnState: arguments.ColumnState}, false)
		if err != nil {
			return err
		}
		e.visible = map[string]bool{}
		for _, column := range manager.visible {
			e.visible[column.columnBase().name] = true
		}
	}

	return nil
}

func (e *resolvedExport[T]) resolveColumns(ctx *Context, table *Table, only []string) error {
	columns := e.settings.exporter.Columns()
	names := make([]string, 0, len(columns))
	for _, column := range columns {
		if column == nil || slices.Contains(names, column.name) {
			return errors.New("filament: export columns need unique names")
		}
		names = append(names, column.name)
	}
	declared := map[string]bool{}
	resource := e.source.host
	definitions, err := resource.attributeDefinitions(ctx, declared)
	if err != nil {
		return err
	}
	attributes, err := definitions.readable(ctx, names)
	if err != nil {
		return err
	}
	readable := map[string]*Attribute{}
	for _, attribute := range attributes {
		readable[attribute.name] = attribute
	}
	projection := relatedProjection{table: table, declared: declared, definitions: definitions}
	for _, column := range columns {
		name := column.name
		if only != nil && !slices.Contains(only, name) || e.input.Headers != nil && e.input.Headers[name] == "" {
			continue
		}
		if readable[name] == nil && (declared[name] || resource != nil && resource.attributes != nil && !column.hasState()) {
			continue
		}
		if column.aggregate == nil && !column.hasState() && resource.hasTableAggregate(name) {
			continue
		}
		resolved := resolvedExportColumn{ExportColumn: column}
		field, fieldErr := persistenceColumn[T](name)
		if fieldErr == nil && visibleColumnType(reflect.TypeFor[T](), field) == nil {
			continue
		}
		if allowed, err := column.allowed(ctx, nil); err != nil {
			return err
		} else if !allowed {
			continue
		}
		if visible, err := column.IsVisible(ctx); err != nil {
			return err
		} else if !visible {
			continue
		}
		if column.aggregate != nil || strings.Contains(name, ".") {
			if parent := readable[name]; parent.checksView() {
				allowed, err := resourceAllowed(parent.ViewAuthorization(ctx, nil))
				if err != nil {
					return err
				}
				if !allowed {
					continue
				}
				resolved.parent = parent
			}
			value, err := projection.target(ctx, resource, name, column.aggregate, nil)
			if err != nil {
				return err
			}
			if value == nil {
				continue
			}
			if value.operation != "" {
				resolved.summary = value
			} else {
				resolved.field = value.field
			}
		} else if !column.hasState() {
			if fieldErr != nil {
				return fieldErr
			}
			resolved.field = resourceField{Field: field}
		}
		e.columns = append(e.columns, resolved)
	}

	return nil
}

func (e *resolvedExport[T]) enabled(ctx *Context, column resolvedExportColumn) (bool, error) {
	if e.visible != nil && !e.visible[column.name] {
		return false, nil
	}

	return column.IsEnabledByDefault(ctx)
}

func (e *resolvedExport[T]) prepare(ctx *Context, data map[string]any) error {
	input := &e.input
	if e.settings.bulk {
		_, selection, err := resolveTableSelection[T](ctx)
		if err != nil {
			return err
		}
		if !e.source.matches(selection.records) {
			return auth.DenyAsNotFound()
		}
		input.Targets = selection.targets
		input.SearchTargets = selection.searchTargets
	}
	format, _ := data["format"].(string)
	input.Format = ExportFormat(format)
	if !slices.Contains(e.formats, input.Format) {
		return wire.InvalidArguments("format", localization.Get(ctx, "filament-actions::export.validation.format"))
	}
	input.Headers = map[string]string{}
	for _, column := range e.columns {
		if e.mapping {
			path := "columnMap." + column.name
			enabled, _ := getPath(data, path+".isEnabled")
			value, _ := getPath(data, path+".label")
			if label, ok := value.(string); ok && enabled == true && !blank(label) {
				input.Headers[column.name] = label
			}

			continue
		}
		if e.visible != nil {
			enabled, err := e.enabled(ctx, column)
			if err != nil {
				return err
			}
			if !enabled {
				continue
			}
		}
		label, err := column.GetLabel(ctx)
		if err != nil {
			return err
		}
		input.Headers[column.name] = label
	}
	if len(input.Headers) == 0 {
		path := "format"
		if e.mapping {
			path = "columnMap"
		}

		return wire.InvalidArguments(path, localization.Get(ctx, "filament-actions::export.validation.columns"))
	}
	options := maps.Clone(data)
	delete(options, "format")
	delete(options, "columnMap")
	overrides, err := e.settings.options.Resolve(ctx)
	if err != nil {
		return err
	}
	maps.Copy(options, overrides)
	input.Options, err = json.Marshal(options)
	if err != nil {
		return err
	}
	query, err := e.query(ctx)
	if err != nil {
		return err
	}
	input.Limits, err = e.settings.resolve(ctx)
	if err != nil || input.Limits.Maximum == 0 {
		return err
	}
	count, err := query.Reorder().Count(ctx)
	if err != nil {
		return err
	}

	return input.Limits.check(ctx, int(count), "format")
}

func (e *resolvedExport[T]) query(ctx *Context) (*model.Builder[T], error) {
	// Decode the same snapshot for the initial count and the worker, keeping large IDs exact.
	options, err := wire.Object(e.input.Options)
	if err != nil {
		return nil, err
	}
	ctx.Context = context.WithValue(ctx.Context, exportOptionsKey{}, options)
	query := e.source.filtered
	key := e.source.key.Column
	if e.settings.bulk {
		query = query.WhereIn(key, slices.Collect(maps.Keys(e.input.Targets)))
	}
	scope := new(*query)
	provider, ok := e.settings.exporter.(exporterQuery[T])
	if !ok && e.settings.modify == nil {
		return query, nil
	}
	if ok {
		scope = provider.ModifyQuery(ctx, scope)
	}
	if scope != nil && e.settings.modify != nil {
		modify, ok := e.settings.modify.(func(*Context, *model.Builder[T]) *model.Builder[T])
		if !ok {
			return nil, errors.New("filament: the export query must use the resource model")
		}
		scope = modify(ctx, scope)
	}
	if scope == nil {
		return nil, errors.New("filament: expected an export query")
	}
	// MySQL rejects LIMIT directly inside an IN subquery.
	// tenantquery:allow db.TableSub: Modified keys can only narrow the scoped table query.
	keys := db.TableSub(scope.Select(key), "filament_export").Select(key)

	return query.WhereIn(key, keys), nil
}

func (e *resolvedExport[T]) write(ctx *Context) (*fileResult, error) {
	query, err := e.query(ctx)
	if err != nil {
		return nil, err
	}
	filesystems := config.From(ctx).Filesystems
	disk, delimiter := filesystems.Default, ","
	if disk == "public" {
		disk = "local"
	}
	exporter := e.settings.exporter
	if setting := e.settings.disk; setting != nil {
		disk, err = setting.Resolve(ctx)
	} else if provider, ok := exporter.(exporterFileDisk); ok {
		disk = provider.FileDiskName()
	}
	if err != nil {
		return nil, err
	}

	var name string
	if setting := e.settings.fileName; setting != nil {
		name, err = setting.Resolve(ctx)
	} else if provider, ok := exporter.(exporterFileName); ok {
		name = provider.FileName()
	} else {
		table := modelTable[T]()
		name = strings.ReplaceAll(table[strings.LastIndex(table, ".")+1:], "_", "-")
	}
	if err != nil {
		return nil, err
	}
	name += "." + string(e.input.Format)
	if !privateFileDisk(filesystems, disk, 0) || !safeFileName(name) {
		return nil, errors.New("filament: exports require a private disk and a safe file name")
	}
	if setting := e.settings.delimiter; setting != nil {
		delimiter, err = setting.Resolve(ctx)
	} else if provider, ok := exporter.(exporterCSVDelimiter); ok {
		delimiter = provider.CSVDelimiter()
	}
	if err != nil {
		return nil, err
	}
	result := &fileResult{disk: disk, name: name}
	result.file, err = writeSpreadsheet(e.input.Format, delimiter, 0, func(write func([]spreadsheetCell) error) error {
		return e.rows(ctx, query, func(row []spreadsheetCell) error {
			if err := e.input.Limits.check(ctx, result.rows, "format"); err != nil {
				return err
			}
			result.rows++

			return write(row)
		})
	})
	if err != nil {
		return nil, err
	}
	result.rows-- // The header is not a record.
	if provider, ok := exporter.(exporterNotificationTitle); ok {
		result.title = provider.CompletedNotificationTitle()
	} else {
		result.title = localization.Get(ctx, "filament-actions::export.notifications.completed.title")
	}
	if provider, ok := exporter.(exporterNotificationBody); ok {
		result.body = provider.CompletedNotificationBody(result.rows)
	} else {
		result.body = localization.Get(ctx, "filament-actions::export.notifications.completed.body", "count", result.rows)
	}

	return result, nil
}

func (e *resolvedExport[T]) rows(ctx *Context, query *model.Builder[T], write func([]spreadsheetCell) error) error {
	var headers []spreadsheetCell
	var columns []string
	var summaries []*relatedValue
	related := map[string]resourceField{}
	for _, column := range e.columns {
		headers = append(headers, spreadsheetCell{value: e.input.Headers[column.name]})
		if column.summary != nil {
			summaries = append(summaries, column.summary)
		}
		if column.field.related != nil {
			related[column.name] = column.field
		}
	}
	if err := write(headers); err != nil {
		return err
	}
	// Record policies and calculated cells need the complete model.
	for _, field := range db.Fields(reflect.TypeFor[T]()) {
		columns = append(columns, field.Column)
	}
	var values []Record
	load := func(_ context.Context, bounded *db.Query) ([]T, error) {
		models, aggregates, err := tableModels[T](ctx, bounded, columns, summaries, nil)
		if err != nil {
			return nil, err
		}
		values = make([]Record, len(models))
		for index := range models {
			if aggregates != nil {
				values[index].Attributes = aggregates[index]
			} else {
				values[index].Attributes = map[string]any{}
			}
		}

		return models, loadRelated(ctx, models, values, related)
	}
	for models, err := range query.Select(columns...).ChunkFunc(ctx, e.input.Limits.ChunkSize, load) {
		if err != nil {
			return err
		}
		for index := range models {
			record := &models[index]
			allowed, err := e.canExport(ctx, record)
			if err != nil {
				return err
			}
			if !allowed {
				continue
			}
			here := recordContext(ctx, record)
			row := make([]spreadsheetCell, len(e.columns))
			for position, column := range e.columns {
				if column.parent != nil {
					allowed, err := resourceAllowed(column.parent.ViewAuthorization(here, record))
					if err != nil {
						return err
					}
					if !allowed {
						continue
					}
				}
				allowed, err := column.allowed(here, record)
				if err != nil {
					return err
				}
				if !allowed {
					continue
				}
				state := values[index].Attributes[column.name]
				if !column.hasState() && column.summary == nil && column.field.related == nil {
					state = displayValue(column.field.Value(reflect.ValueOf(record).Elem()))
				}
				value, err := column.formatted(here, state)
				if err != nil {
					return err
				}
				if value == nil {
					continue
				}
				row[position].value, err = exportText(value)
				if err != nil {
					return err
				}
				if e.input.Format == ExportFormatCSV {
					protect, err := column.ShouldPreventFormulaInjection(here)
					if err != nil {
						return err
					}
					row[position].unprotected = !protect
				}
			}
			if err := write(row); err != nil {
				return err
			}
		}
	}

	return nil
}

func (e *resolvedExport[T]) canExport(ctx *Context, record *T) (bool, error) {
	allowed, err := resourceAllowed(e.source.authorizeView(ctx, record))
	if err != nil || !allowed || !e.settings.bulk {
		return allowed, err
	}
	key, err := e.source.recordKey(record)
	if err != nil {
		return false, err
	}
	expected, selected := e.input.Targets[key]
	if !selected {
		return false, nil
	}
	identifier, err := e.source.host.readIdentifier(ctx, record)
	if err != nil || identifier != expected {
		return false, err
	}
	if e.source.selectable != nil {
		return e.source.selectable(ctx, *record)
	}

	return true, nil
}
