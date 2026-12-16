package filament

import (
	"context"
	"errors"
	"maps"
	"reflect"
	"slices"

	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/pagination"
	"go.laravel.com/str"
)

// Record contains the model key and only the attributes allowed for this read.
type Record struct {
	Key        any            `json:"key"`
	Attributes map[string]any `json:"attributes"`
}

// ResourceReader lets a panel look up resources for different model types by slug.
type ResourceReader interface {
	Find(ctx context.Context, key any, only ...string) (*Record, error)
	Paginate(ctx context.Context, options ...ListOptions) (*pagination.Paginator[Record], error)
	resourceSlug() string
}

// Resource scopes reads of a Laravel Go model to the current caller.
type Resource[T any] struct {
	slug       string
	key        db.Field
	modifiers  []func(context.Context, *model.Builder[T]) *model.Builder[T]
	authorize  func(context.Context, *T) (bool, error)
	attributes func(context.Context) ([]ResourceAttribute, error)
	list       *RecordList
	lists      map[string]*RecordList
}

// NewResource starts with an unscoped query and a default list, returning keys only.
func NewResource[T any]() *Resource[T] {
	typeOf := reflect.TypeFor[T]()
	key, err := model.KeyField(typeOf)
	if err != nil {
		panic(err)
	}

	return &Resource[T]{
		slug: str.Plural(str.Kebab(typeOf.Name())),
		key:  db.Field{Column: keyColumn[T](key), Index: key.Index},
		list: NewRecordList(),
	}
}

// Slug replaces the plural, kebab-case model name used by [Panel.Resource].
func (r *Resource[T]) Slug(slug string) *Resource[T] {
	r.slug = slug

	return r
}

// ModifyQueryUsing adds a restriction to every lookup and list. Use the
// verified caller in ctx, not filter values, to determine access.
func (r *Resource[T]) ModifyQueryUsing(modify func(ctx context.Context, query *model.Builder[T]) *model.Builder[T]) *Resource[T] {
	if modify == nil {
		panic("filament: ModifyQueryUsing takes a callback, not nil")
	}
	r.modifiers = append(r.modifiers, modify)

	return r
}

// AuthorizeRecordUsing replaces the check on a record found by key. It doesn't filter lists.
func (r *Resource[T]) AuthorizeRecordUsing(authorize func(ctx context.Context, record *T) (bool, error)) *Resource[T] {
	if authorize == nil {
		panic("filament: AuthorizeRecordUsing takes a callback, not nil")
	}
	r.authorize = authorize

	return r
}

// Attributes sets the resource's attributes and groups, fixed or resolved once per read.
func (r *Resource[T]) Attributes[V []ResourceAttribute | func(context.Context) ([]ResourceAttribute, error)](attributes V) *Resource[T] {
	switch value := any(attributes).(type) {
	case []ResourceAttribute:
		fixed := slices.Clone(value)
		r.attributes = func(context.Context) ([]ResourceAttribute, error) { return fixed, nil }
	case func(context.Context) ([]ResourceAttribute, error):
		if value == nil {
			panic("filament: Attributes takes a callback, not nil")
		}
		r.attributes = value
	}

	return r
}

// List replaces the default list that named lists inherit from.
func (r *Resource[T]) List(list *RecordList) *Resource[T] {
	if list == nil {
		panic("filament: use WithoutList to remove the default list")
	}
	r.list = list

	return r
}

// WithoutList removes the default list and its settings, keeping named lists.
func (r *Resource[T]) WithoutList() *Resource[T] {
	r.list = nil

	return r
}

// Lists replaces all named lists, leaving the default list unchanged.
func (r *Resource[T]) Lists(lists map[string]*RecordList) *Resource[T] {
	for name, list := range lists {
		if name == "" || list == nil {
			panic("filament: each named list needs a non-empty name and a record list")
		}
	}
	r.lists = maps.Clone(lists)

	return r
}

// Find looks up a model by primary key, independently of any list. Pass column
// names to narrow the readable attributes. An absent, out-of-scope or denied
// record returns nil without an error.
func (r *Resource[T]) Find(ctx context.Context, key any, only ...string) (*Record, error) {
	if !integerOrString(reflect.ValueOf(key).Kind()) && reflect.TypeOf(key) != reflect.TypeFor[T]().FieldByIndex(r.key.Index).Type {
		return nil, errors.New("filament: expected a model key, integer or string")
	}

	record, err := r.query(ctx).Find(ctx, key)
	if _, missing := errors.AsType[*db.NotFoundError](err); missing {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	if r.authorize != nil {
		allowed, err := r.authorize(ctx, &record)
		if err != nil || !allowed {
			return nil, err
		}
	}

	fields, err := r.fields(ctx, only)
	if err != nil {
		return nil, err
	}
	result := r.project(record, fields)

	return &result, nil
}

// Paginate counts the scoped list and loads only the requested page.
func (r *Resource[T]) Paginate(ctx context.Context, options ...ListOptions) (*pagination.Paginator[Record], error) {
	var request ListOptions
	if len(options) == 1 {
		request = options[0]
	}
	definition := r.list
	if request.List != "" {
		definition = r.lists[request.List]
		if definition != nil && r.list != nil {
			definition = definition.withDefaults(r.list)
		}
	}
	if len(options) > 1 || definition == nil {
		return nil, errors.New("filament: unknown resource list")
	}
	page, err := definition.page(request)
	if err != nil {
		return nil, err
	}

	fields, err := r.fields(ctx, definition.only)
	if err != nil {
		return nil, err
	}
	query, err := definition.apply(ctx, r.query(ctx), request, fields, r.key.Column)
	if err != nil {
		return nil, err
	}
	results, err := query.Paginate(ctx, page)
	if err != nil {
		return nil, err
	}

	return results.Map(func(record T) Record { return r.project(record, fields) }), nil
}

func (r *Resource[T]) resourceSlug() string { return r.slug }

func (r *Resource[T]) query(ctx context.Context) *model.Builder[T] {
	query := model.Query[T]()
	for _, modify := range r.modifiers {
		query = restrictQuery(ctx, query, r.key.Column, modify)
	}

	return query
}

// Intersect keys so a replacement builder, a raw OR or a join cannot
// discard earlier restrictions or repeat a record in the result.
func restrictQuery[T any](ctx context.Context, query *model.Builder[T], key string, modify func(context.Context, *model.Builder[T]) *model.Builder[T]) *model.Builder[T] {
	scope := modify(ctx, model.Query[T]())

	return query.WhereIn(key, scope.Reorder().Select(key))
}

type resourceField struct {
	db.Field
	sortable func(context.Context) (bool, error)
}

func (r *Resource[T]) fields(ctx context.Context, only []string) (map[string]resourceField, error) {
	if r.attributes == nil {
		return nil, nil
	}
	attributes, err := r.attributes(ctx)
	if err != nil {
		return nil, err
	}

	fields := map[string]resourceField{}
	seen := map[string]bool{}
	for _, definition := range attributes {
		if definition == nil {
			return nil, errors.New("filament: expected a resource attribute or group")
		}
		members, allowed, err := definition.members(ctx)
		if err != nil {
			return nil, err
		}
		for _, attribute := range members {
			if attribute == nil || attribute.name == "" || seen[attribute.name] {
				return nil, errors.New("filament: resource attributes need unique, non-empty names")
			}
			column := attribute.name
			seen[column] = true
			if !allowed || only != nil && !slices.Contains(only, column) {
				continue
			}
			if attribute.readable != nil {
				readable, err := attribute.readable(ctx)
				if err != nil {
					return nil, err
				}
				if !readable {
					continue
				}
			}
			field, err := persistenceColumn[T](column)
			if err != nil {
				return nil, err
			}
			if !hiddenColumn(reflect.TypeFor[T](), field) {
				fields[column] = resourceField{field, attribute.sortable}
			}
		}
	}

	return fields, nil
}

func hiddenColumn(modelType reflect.Type, field db.Field) bool {
	for _, index := range field.Index {
		if modelType.Kind() == reflect.Pointer {
			modelType = modelType.Elem()
		}
		part := modelType.Field(index)
		if part.Tag.Get("json") == "-" {
			return true
		}
		modelType = part.Type
	}

	return false
}

func (r *Resource[T]) project(record T, fields map[string]resourceField) Record {
	value := reflect.ValueOf(&record).Elem()
	attributes := make(map[string]any, len(fields))
	for column, field := range fields {
		attributes[column] = field.Value(value).Interface()
	}

	return Record{Key: r.key.Value(value).Interface(), Attributes: attributes}
}

func integerOrString(kind reflect.Kind) bool {
	return kind == reflect.String || kind >= reflect.Int && kind <= reflect.Uint64
}
