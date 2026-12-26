package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"go.laravel.com/pagination"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

// DataSource selects the records that views built in the browser may read
// with a POST request. A resource's source reads through the resource; a
// standalone source has a name and loads its own records.
type DataSource struct {
	readNarrowing
	name           string
	attributes     []ResourceAttribute
	titleAttribute string
	list           *RecordList
	records        func(*Context, DataSourceOptions) (rows []Record, total int, err error)
}

// DataSourceOptions requests records from a standalone data source. Filament
// validates the list options against the source's list first.
type DataSourceOptions struct {
	ListOptions
	// Search is the text an option search matches, or nil outside one.
	Search *string
	// Keys lists the records a lookup needs, or nil for every record.
	Keys []string
}

// NewDataSource enables lookup by key and the default list.
func NewDataSource() *DataSource {
	return &DataSource{readNarrowing: newReadNarrowing()}
}

// Name identifies a standalone source in its URL, POST /_data/{name}. A
// resource names its own source.
func (s *DataSource) Name(name string) *DataSource {
	s.name = name

	return s
}

// Attributes declares the cases a standalone source may return. Set them on
// the resource instead for a resource data source.
func (s *DataSource) Attributes(cases []HasAttribute) *DataSource {
	s.attributes = attributesFromCases(cases)

	return s
}

// RecordTitleAttribute labels options by this attribute, falling back to the key.
func (s *DataSource) RecordTitleAttribute(attribute string) *DataSource {
	s.titleAttribute = attribute

	return s
}

// List sets a standalone source's filters, sorts and page sizes.
func (s *DataSource) List(list *RecordList) *DataSource {
	if list == nil {
		panic("filament: a data source needs a record list, not nil")
	}
	s.list = list

	return s
}

// Records loads a standalone source's records. Return every match as a slice,
// or the requested page as a paginator, applying the filters, order, search
// and keys in options.
func (s *DataSource) Records[T []Record | *pagination.Paginator[Record]](load func(ctx *Context, options DataSourceOptions) (T, error)) *DataSource {
	if load == nil {
		panic("filament: Records takes a callback, not nil")
	}
	switch callback := any(load).(type) {
	case func(*Context, DataSourceOptions) (*pagination.Paginator[Record], error):
		s.records = func(ctx *Context, options DataSourceOptions) ([]Record, int, error) {
			page, err := callback(ctx, options)
			if err != nil || page == nil {
				return nil, 0, cmp.Or(err, errors.New("filament: expected a data source page, not nil"))
			}

			return page.Items(), page.Total(), nil
		}
	case func(*Context, DataSourceOptions) ([]Record, error):
		s.records = func(ctx *Context, options DataSourceOptions) ([]Record, int, error) {
			rows, err := callback(ctx, options)

			return rows, -1, err
		}
	}

	return s
}

// Enabled turns the source on or off without changing its other settings.
func (s *DataSource) Enabled(enabled bool) *DataSource {
	s.enabled = enabled

	return s
}

// Record controls lookup by key independently of the lists.
func (s *DataSource) Record(enabled bool) *DataSource {
	s.record = enabled

	return s
}

// RecordOnly narrows lookups by key without changing any list.
func (s *DataSource) RecordOnly(attributes ...string) *DataSource {
	s.recordOnly = append([]string{}, attributes...)

	return s
}

// WithoutRecordOnly removes the lookup restriction, retaining [DataSource.Only].
func (s *DataSource) WithoutRecordOnly() *DataSource {
	s.recordOnly = nil

	return s
}

// DefaultList enables the default list with source-specific settings, or
// resets its settings and turns it on or off with a boolean. A callback gets
// a fresh list for each read. Returning nil keeps that list.
func (s *DataSource) DefaultList[V bool | *RecordList | func(context.Context, *RecordList) (*RecordList, error)](list V) *DataSource {
	s.setDefaultList(list)

	return s
}

// Lists replaces the named resource lists the source publishes. None are published by default.
func (s *DataSource) Lists(names ...string) *DataSource {
	s.lists = slices.Clone(names)

	return s
}

// ModifyListUsing configures a fresh set of overrides for each read of a
// named list without publishing it. Returning nil keeps the supplied builder.
func (s *DataSource) ModifyListUsing[V func(*RecordList) *RecordList | func(*RecordList) | func(context.Context, *RecordList) (*RecordList, error)](name string, modify V) *DataSource {
	if modify == nil {
		panic("filament: use WithoutModifyListUsing to reset a named list")
	}
	s.setListModifier(name, modify)

	return s
}

// WithoutModifyListUsing restores the resource's settings for this named list.
func (s *DataSource) WithoutModifyListUsing(name string) *DataSource {
	s.removeListModifier(name)

	return s
}

// Only narrows every read to these attributes, or none for keys only. A
// related value such as "brief.summary" needs the relationship in
// [Resource.Relationships].
func (s *DataSource) Only(attributes ...string) *DataSource {
	s.only = append([]string{}, attributes...)

	return s
}

// WithoutOnly removes the restriction, retaining resource and list restrictions.
func (s *DataSource) WithoutOnly() *DataSource {
	s.only = nil

	return s
}

// Register serves a standalone source at POST /_data/{name} on the
// application's web routes. Pass a router with the middleware required to
// read it.
func (s *DataSource) Register(route *routing.Router) {
	if !apiSegment.MatchString(s.name) {
		panic("filament: standalone data sources need names containing only letters, numbers, underscores and hyphens")
	}
	if s.records == nil {
		panic(fmt.Sprintf("filament: data source %q needs Records", s.name))
	}
	if !s.enabled || len(s.lists) > 0 || len(s.listModifiers) > 0 {
		panic(fmt.Sprintf("filament: data source %q reads only its own List; leave it enabled and don't name other lists", s.name))
	}
	source := *s
	route.Post("/_data/"+s.name, func(r *web.Request) *web.Response {
		return serveData(r, func(request dataRequest) (any, error) {
			return source.read(withMemo(r), request)
		})
	}).Name("filament.data." + s.name).Limits(web.Limits{Body: maxDataBody})
}

func (s *DataSource) read(ctx context.Context, request dataRequest) (any, error) {
	if request.list != "" {
		return nil, errNotFound
	}
	attributes, err := readableDefinitions(ctx, s.attributes, nil)
	if err != nil {
		return nil, err
	}
	offered := make(map[string]resourceField, len(attributes))
	for order, attribute := range attributes {
		offered[attribute.name] = resourceField{attribute: attribute, order: order}
	}

	if request.lookup {
		if !s.record {
			return nil, errNotFound
		}
		names, err := request.selectAttributes(narrowFields(offered, intersectAllowed(s.only, s.recordOnly)))
		if err != nil {
			return nil, err
		}
		rows, _, err := s.fetch(ctx, offered, DataSourceOptions{ListOptions: ListOptions{Direction: "asc", Page: 1, PerPage: 1}, Keys: []string{request.key}})
		if err != nil {
			return nil, err
		}
		if len(rows) == 0 {
			return nil, errNotFound
		}

		return dataRecordResponse{dataRow(rows[0].Key, rows[0].Attributes, names)}, nil
	}

	if !s.defaultList {
		return nil, errNotFound
	}
	list := s.list
	if list == nil {
		list = NewRecordList()
	}
	read := s.listRead("")
	list, read, err = list.withOverride(ctx, read, list)
	if err != nil {
		return nil, err
	}
	// A list can't use an attribute the caller may not view without a record.
	if read.denied, err = deniedWithoutRecord(ctx, offered); err != nil {
		return nil, err
	}
	if s.list != nil && s.list.only != nil {
		maps.DeleteFunc(offered, func(name string, _ resourceField) bool { return !slices.Contains(s.list.only, name) })
	}
	options := ListOptions{Filters: request.filters, Sort: request.sort, Direction: request.direction, Page: request.page, PerPage: request.perPage}
	if request.options || request.optionLabels != nil {
		options = ListOptions{Page: request.page}
	}
	selection, err := list.resolve(ctx, options, offered, read)
	if err != nil {
		return nil, err
	}
	// Labels only show a title the list offers, including a default list override's selection.
	title := dataTitle(selection.fields, s.titleAttribute, read.only)

	if request.optionLabels != nil {
		perPage := slices.Max(selection.sizes)
		if len(request.optionLabels) > perPage {
			return nil, InvalidSelection("optionLabels")
		}
		rows, _, err := s.fetch(ctx, offered, DataSourceOptions{ListOptions: ListOptions{Direction: "asc", Page: 1, PerPage: perPage}, Keys: request.optionLabels})
		if err != nil {
			return nil, err
		}
		return dataLabels(rows, title), nil
	}

	if request.options && request.search != nil && title == "" {
		return dataOptionsResponse{Options: []dataOption{}}, nil
	}
	names, err := request.selectAttributes(orderedFields(selection.fields))
	if err != nil {
		return nil, err
	}
	rows, total, err := s.fetch(ctx, offered, DataSourceOptions{ListOptions: selection.options, Search: request.search})
	if err != nil {
		return nil, err
	}

	if request.options {
		return dataOptions(rows, title, selection.options, total), nil
	}

	return dataPageResponse(rows, names, selection.options, total), nil
}

// fetch returns the requested page of the callback's records and their total.
// Each row keeps only the offered values the caller may view for it.
func (s *DataSource) fetch(ctx context.Context, offered map[string]resourceField, options DataSourceOptions) ([]Record, int, error) {
	results, total, err := s.records(newContext(ctx, nil), options)
	if err != nil {
		return nil, 0, err
	}

	rows := make([]Record, 0, len(results))
	seen := map[string]bool{}
	for _, row := range results {
		key, ok := dataKey(row.Key)
		if !ok || seen[key] {
			return nil, 0, errors.New("filament: data source records need unique, non-empty string or integer keys")
		}
		seen[key] = true
		if options.Keys != nil && !slices.Contains(options.Keys, key) {
			continue
		}
		viewable := make(map[string]any, len(row.Attributes))
		for name, value := range row.Attributes {
			field, ok := offered[name]
			if !ok {
				continue
			}
			// The check gets the whole row as its record.
			allowed, err := resourceAllowed(field.attribute.ViewAuthorization(ctx, row.Attributes))
			if err != nil {
				return nil, 0, err
			}
			if allowed {
				viewable[name] = value
			}
		}
		rows = append(rows, Record{Key: row.Key, Attributes: viewable})
	}
	if total >= 0 {
		return rows, total, nil
	}

	// Without a paginator, the callback returned every matching record.
	start := min(len(rows), (options.Page-1)*options.PerPage)

	return rows[start:min(len(rows), start+options.PerPage)], len(rows), nil
}

func dataKey(key any) (string, bool) {
	value := reflect.ValueOf(key)
	if !value.IsValid() || !keys.IsScalar(value.Kind()) {
		return "", false
	}
	text := keys.String(value)

	return text, text != ""
}
