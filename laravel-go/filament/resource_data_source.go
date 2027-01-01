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
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/pagination"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

type resourceDataSource struct {
	resource ResourceReader
	DataSource
}

// RecordTitleAttribute labels data source options by this attribute, falling
// back to the key. Option searches match it.
func (r *Resource[T]) RecordTitleAttribute(attribute string) *Resource[T] {
	r.titleAttribute = attribute

	return r
}

// DataSource enables or disables reads by views built in the browser,
// replaces their settings, or enables and customizes a copy of the current
// settings. Returning nil keeps that copy.
func (r *Resource[T]) DataSource[V bool | *DataSource | func(*DataSource) *DataSource | func(*DataSource)](source V) *Resource[T] {
	current := new(r.dataSource).Enabled(true)
	switch configure := any(source).(type) {
	case bool:
		current.enabled = configure
	case *DataSource:
		if configure == nil {
			panic("filament: use DataSource(false) to disable the data source")
		}
		current = configure
	case func(*DataSource) *DataSource:
		current = cmp.Or(configure(current), current)
	case func(*DataSource):
		configure(current)
	}
	if current.name != "" || current.attributes != nil || current.titleAttribute != "" || current.list != nil || current.records != nil || current.create != nil || current.update != nil || current.delete != nil {
		panic("filament: set the attributes and record title on the resource; a resource names its own data source and reads its own records")
	}
	r.dataSource = *current

	return r
}

func (r *Resource[T]) recordTitleAttribute() string { return r.titleAttribute }

func (r *Resource[T]) resourceDataSource() DataSource {
	source := r.dataSource
	source.defaultList = source.defaultList && r.list != nil
	if r.source != nil {
		r.source.restrictReads(&source.readNarrowing)
	}

	return source
}

func (r *Resource[T]) readData(ctx context.Context, source DataSource, request dataRequest) (any, error) {
	only := source.only
	if request.lookup {
		only = intersectAllowed(source.only, source.recordOnly)
	}
	declared := map[string]bool{}
	offered, err := r.dataSourceFields(ctx, only, declared)
	if err != nil {
		return nil, err
	}
	title := dataTitle(offered, r.titleAttribute, only)

	if request.lookup {
		if !source.record {
			return nil, errNotFound
		}
		names, err := request.selectAttributes(narrowFields(offered, only))
		if err != nil {
			return nil, err
		}
		if r.source != nil {
			row, err := r.Find(ctx, request.key, names...)
			if err != nil || row == nil {
				return nil, cmp.Or(err, errNotFound)
			}

			return dataRecordResponse{dataRow(row.Key, row.Attributes, names)}, nil
		}
		// Only the key a record reports finds it, so a response never names a different key.
		if _, canonical := parseKey(r.keyType, request.key); !canonical {
			return nil, errNotFound
		}
		record, err := r.findViewableRecord(ctx, request.key)
		if err != nil || record == nil {
			return nil, cmp.Or(err, errNotFound)
		}
		rows, err := r.dataRecords(ctx, []T{*record}, pickFields(offered, names))
		if err != nil {
			return nil, err
		}

		return dataRecordResponse{dataRow(rows[0].Key, rows[0].Attributes, names)}, nil
	}

	if request.list == "" && !source.defaultList || request.list != "" && !slices.Contains(source.lists, request.list) {
		return nil, errNotFound
	}
	if err := r.AuthorizeViewAny(ctx); err != nil {
		return nil, err
	}
	read := source.listRead(request.list)
	read.offered = offered
	read.declared = declared
	read.optionRead = request.options || request.optionLabels != nil
	selection, err := r.resolveList(ctx, read, request.listOptions())
	if err != nil {
		return nil, err
	}
	if r.source != nil {
		return r.source.readList(ctx, request, selection, dataTitle(selection.fields, r.titleAttribute, only), r.sourceResource())
	}
	query, err := r.query(ctx, nil, selection.definition.modifiers, selection.mode)
	if err != nil {
		return nil, err
	}
	// A list that leaves out the title labels its options by key.
	if field, selected := selection.fields[title]; !selected || field.related != nil {
		title = ""
	}
	var titleFields []string
	if title != "" {
		titleFields = []string{title}
	}

	if request.optionLabels != nil {
		perPage := slices.Max(selection.sizes)
		if len(request.optionLabels) > perPage {
			return nil, InvalidSelection("optionLabels")
		}
		var lookup []any
		for _, label := range request.optionLabels {
			if key, ok := parseKey(r.keyType, label); ok {
				lookup = append(lookup, key)
			}
		}
		if len(lookup) == 0 {
			return dataLabels(nil, title), nil
		}
		selection.options.PerPage = perPage
		selection.fields = pickFields(offered, titleFields)
		rows, _, err := r.dataPage(ctx, query.WhereIn(r.key.Column, lookup), selection)
		if err != nil {
			return nil, err
		}

		return dataLabels(rows, title), nil
	}

	if request.options {
		if request.optionSearch != nil {
			if title == "" {
				return dataOptionsResponse{Options: []dataOption{}}, nil
			}
			query = query.WhereContains(offered[title].Column, *request.optionSearch)
		}
		if title != "" {
			query = query.OrderBy(offered[title].Column)
		}
		selection.fields = pickFields(offered, titleFields)
		rows, _, err := r.dataPage(ctx, query, selection)
		if err != nil {
			return nil, err
		}

		return dataOptions(rows, title, selection.hasMore), nil
	}

	names, err := request.selectAttributes(orderedFields(selection.fields))
	if err != nil {
		return nil, err
	}
	output := pickFields(selection.fields, names)
	selection.fields = selection.groupInputs(output)
	rows, total, err := r.dataPage(ctx, query, selection)
	if err != nil {
		return nil, err
	}
	if err := selection.describeGroups(ctx, rows, output); err != nil {
		return nil, err
	}

	return dataPageResponse(rows, names, selection, total), nil
}

// dataSourceFields offers the attribute cases, plus any related values the source names.
func (r *Resource[T]) dataSourceFields(ctx context.Context, only []string, declared map[string]bool) (map[string]resourceField, error) {
	var attributes []*Attribute
	relatedAttributes := map[string]*Attribute{}
	if r.attributes != nil {
		readable, err := r.selectAttributes(ctx, nil, declared)
		if err != nil {
			return nil, err
		}
		for _, attribute := range readable {
			if strings.Contains(attribute.name, ".") {
				relatedAttributes[attribute.name] = attribute
			} else if r.source != nil || attribute.attributeCase != nil {
				attributes = append(attributes, attribute)
			}
		}
	}
	var reads map[string]*relatedRead
	for index, path := range only {
		relation, leaf, related := strings.Cut(path, ".")
		if !related || slices.Contains(only[:index], path) {
			continue
		}
		if reads == nil {
			var err error
			if reads, err = r.relatedReads(ctx); err != nil {
				return nil, err
			}
		}
		if reads[relation] == nil || strings.Contains(leaf, ".") {
			return nil, fmt.Errorf("filament: data source value %q needs a relationship listed in Relationships", path)
		}
		// Only a manual list also restricts which related values are readable.
		if attribute := relatedAttributes[path]; attribute != nil {
			attributes = append(attributes, attribute)
		} else if r.attributes == nil || r.attributesAreCases {
			attributes = append(attributes, NewAttribute(path))
		}
	}

	return r.modelFields(ctx, attributes)
}

func (r *Resource[T]) dataPage(ctx context.Context, query *model.Builder[T], selection *resolvedList) ([]Record, int, error) {
	query, err := selection.pageQuery(ctx, query, r.key.Column)
	if err != nil {
		return nil, 0, err
	}
	page := pagination.Page{Number: selection.options.Page, Size: selection.options.PerPage}
	columns := readColumns(r.key.Column, selection.fields)
	if checksRecords(selection.fields) {
		// An attribute's view decision gets the whole record.
		for _, field := range db.Fields(reflect.TypeFor[T]()) {
			if !slices.Contains(columns, field.Column) {
				columns = append(columns, field.Column)
			}
		}
	}
	if selection.mode != PaginationModeDefault {
		if sort := selection.cursorColumn; sort != "" && !slices.Contains(columns, sort) {
			columns = append(columns, sort)
		}
		models, err := selection.loadUncounted(ctx, query, r.key.Column, func(bounded *model.Builder[T]) ([]T, error) {
			return bounded.Select(columns...).Get[T](ctx)
		})
		if err != nil {
			return nil, 0, err
		}
		positions, err := selection.positions(models, r.key)
		if err != nil {
			return nil, 0, err
		}
		rows, err := r.dataRecords(ctx, models, selection.fields)
		if err != nil {
			return nil, 0, err
		}
		result, err := selection.finishPage(ctx, rows, positions)
		if err != nil {
			return nil, 0, err
		}

		return result.Items(), 0, nil
	}
	results, err := query.Select(columns...).PaginateFunc(ctx, page, func(_ context.Context, bounded *db.Query) ([]Record, error) {
		models, err := bounded.Get[T](ctx)
		if err != nil {
			return nil, err
		}

		return r.dataRecords(ctx, models, selection.fields)
	})
	if err != nil {
		return nil, 0, err
	}

	return results.Items(), results.Total(), nil
}

// dataRecords projects models, reading a missing related record's values as
// null and leaving out values the caller may not view for that record.
func (r *Resource[T]) dataRecords(ctx context.Context, models []T, fields map[string]resourceField) ([]Record, error) {
	rows := make([]Record, len(models))
	for index, record := range models {
		var err error
		if rows[index], err = projectModel(ctx, record, r.key, fields); err != nil {
			return nil, err
		}
	}
	if err := loadRelated(ctx, models, rows, fields); err != nil {
		return nil, err
	}
	for _, row := range rows {
		for name, field := range fields {
			// A value the caller may not view for this record stays out.
			if _, ok := row.Attributes[name]; !ok && field.related != nil {
				row.Attributes[name] = nil
			}
		}
	}

	return rows, nil
}

// parseKey converts a requested key to the model's key type, rejecting text
// that wouldn't format back to the same key.
func parseKey(keyType reflect.Type, text string) (any, bool) {
	key := reflect.New(keyType)
	if unmarshaler, ok := key.Interface().(interface{ UnmarshalText([]byte) error }); ok {
		if unmarshaler.UnmarshalText([]byte(text)) != nil {
			return nil, false
		}
	} else {
		switch keyType.Kind() {
		case reflect.String:
			key.Elem().SetString(text)
		case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
			number, err := strconv.ParseInt(text, 10, keyType.Bits())
			if err != nil {
				return nil, false
			}
			key.Elem().SetInt(number)
		case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64:
			number, err := strconv.ParseUint(text, 10, keyType.Bits())
			if err != nil {
				return nil, false
			}
			key.Elem().SetUint(number)
		default:
			return nil, false
		}
	}
	formatted, err := keys.Model(key.Elem().Interface())

	return key.Elem().Interface(), err == nil && formatted == text
}

// dataRoutes registers each resource data source, recording its route as
// `data.{slug}` for inspection when routes isn't nil.
func (p *Panel) dataRoutes(route *routing.Router, path string, routes *inspectedRoutes) {
	for _, registered := range p.dataSources {
		slug := registered.resource.resourceSlug()
		data := route.Post(strings.TrimSuffix(path, "/")+"/_data/"+routePath(registered.resource), withCurrentResource(registered.resource, func(r *web.Request) *web.Response {
			// A public panel may have no authentication guard at all.
			if auth.ID(r) == "" {
				return web.Fail(&web.Error{Status: http.StatusUnauthorized})
			}

			return serveData(r, func(request dataRequest) (any, error) {
				return registered.resource.readData(p.withMemo(r, nil), registered.DataSource, request)
			})
		})).Name("filament." + p.id + ".data." + strings.ReplaceAll(slug, "/", ".")).Limits(web.Limits{Body: maxDataBody})
		if routes != nil {
			routes.byName["data."+slug] = data
		}
	}
}

// withData adds a read's data source facts, when the source publishes it.
func withData(facts, data map[string]any) map[string]any {
	if data != nil {
		facts["data"] = data
	}

	return facts
}

// inspectData describes the data route that publishes a read, the record
// read with record or else the list named name, or returns nil when the
// resource's data source doesn't publish it.
func (r *Resource[T]) inspectData(run *inspectionRun, record bool, name string) map[string]any {
	route := run.routes.route("data." + r.resourceSlug())
	if route == "" {
		return nil
	}
	// The panel keeps the settings it received at registration.
	var source *DataSource
	for index, registered := range run.panel.dataSources {
		if registered.resource == ResourceReader(r) {
			source = &run.panel.dataSources[index].DataSource
		}
	}
	switch {
	case source == nil,
		record && !source.record,
		!record && name == "" && !source.defaultList,
		!record && name != "" && !slices.Contains(source.lists, name):
		return nil
	}

	facts := map[string]any{"route": route, "attributes": r.inspectDataAttributes(run, source, record, name)}
	if !record && (r.source.dynamicDefaultList() || name == "" && source.dynamicDefaultList() || name != "" && source.listModifiers[name] != nil) {
		facts["modifyList"] = run.dynamic("data source list callback", nil)
	}

	return facts
}

// inspectDataAttributes describes the readable restriction of each value a
// data source read may return, without running list or attribute callbacks.
func (r *Resource[T]) inspectDataAttributes(run *inspectionRun, source *DataSource, record bool, name string) any {
	if r.attributesUsing {
		return unknownFact("Attributes() builds the attributes in a callback.")
	}
	only := source.only
	if record {
		only = intersectAllowed(source.only, source.recordOnly)
	}
	if r.relationshipsUsing && slices.ContainsFunc(only, func(path string) bool { return strings.Contains(path, ".") }) {
		return unknownFact("Relationships() lists the relationships in a callback.")
	}

	fields, err := recovered(func() (map[string]resourceField, error) {
		ctx := context.WithValue(run.ctx, inspectingReadability{}, true)
		fields, err := r.dataSourceFields(ctx, only, nil)
		if err != nil || record {
			return fields, err
		}
		only, err = r.source.inspectedListOnly(ctx, only)
		if err != nil {
			return nil, err
		}
		// Only a fixed DefaultList list applies, since it runs no application
		// code. Its Only() narrows the offered values but can't add any.
		if name == "" && source.defaultFixed {
			override, err := source.defaultOverride(ctx, NewRecordList())
			if err != nil {
				return nil, err
			}
			if override.only != nil {
				maps.DeleteFunc(fields, func(field string, _ resourceField) bool { return !slices.Contains(override.only, field) })
			}
		}
		// A data source ignores the selection a list infers from the table.
		if r.list != nil && r.list.only != nil || r.lists[name] != nil && r.lists[name].only != nil {
			definition := r.listDefinition(name)
			if definition == nil {
				return nil, errors.New("filament: unknown resource list")
			}
			maps.DeleteFunc(fields, func(field string, _ resourceField) bool { return !slices.Contains(definition.only, field) })
		}

		return fields, nil
	})
	if err != nil {
		return unknownFact("Filament can't list the attributes: " + err.Error())
	}
	if only != nil {
		maps.DeleteFunc(fields, func(field string, _ resourceField) bool { return !slices.Contains(only, field) })
	}

	declared := r.declaredReadableFacts(run, func(name string) bool {
		_, offered := fields[name]

		return offered
	})
	facts := map[string]any{}
	for field := range fields {
		facts[field] = declared[field]
		if facts[field] == nil {
			// A related value added by Only has no Readable setting of its own.
			facts[field] = map[string]any{"readable": noneFact()}
		}
	}

	return facts
}
