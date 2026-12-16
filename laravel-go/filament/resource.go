package filament

import (
	"context"
	"errors"
	"fmt"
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
	Find(ctx context.Context, key any, read ...string) (*Record, error)
	Paginate(ctx context.Context, options ...ListOptions) (*pagination.Paginator[Record], error)
	resourceSlug() string
}

// Resource scopes reads of a Laravel Go model to the current caller.
type Resource[T any] struct {
	slug       string
	key        db.Field
	modify     func(context.Context, *model.Builder[T]) *model.Builder[T]
	authorize  func(context.Context, *T) (bool, error)
	attributes func(context.Context) ([]string, error)
	records    map[string]*RecordRead
	lists      map[string]*ListRead
}

// NewResource starts with an unscoped record and list read, both returning keys only.
func NewResource[T any]() *Resource[T] {
	typeOf := reflect.TypeFor[T]()
	key, err := model.KeyField(typeOf)
	if err != nil {
		panic(err)
	}
	resource := &Resource[T]{
		slug: str.Plural(str.Kebab(typeOf.Name())),
		key:  db.Field{Column: keyColumn[T](key), Index: key.Index},
	}

	return resource.Reads(NewRecordRead(), NewListRead())
}

// Slug replaces the plural, kebab-case model name used by [Panel.Resource].
func (r *Resource[T]) Slug(slug string) *Resource[T] {
	r.slug = slug

	return r
}

// ModifyQueryUsing restricts the records available to every read. Use the
// verified caller in ctx, not filter values, to determine access.
func (r *Resource[T]) ModifyQueryUsing(modify func(ctx context.Context, query *model.Builder[T]) *model.Builder[T]) *Resource[T] {
	if modify == nil {
		panic("filament: ModifyQueryUsing takes a callback, not nil")
	}
	r.modify = modify

	return r
}

// AuthorizeRecordUsing checks a record found by key. It doesn't filter lists.
func (r *Resource[T]) AuthorizeRecordUsing(authorize func(ctx context.Context, record *T) (bool, error)) *Resource[T] {
	if authorize == nil {
		panic("filament: AuthorizeRecordUsing takes a callback, not nil")
	}
	r.authorize = authorize

	return r
}

// Attributes sets the readable model columns, fixed or resolved once per read.
func (r *Resource[T]) Attributes[V []string | func(context.Context) ([]string, error)](attributes V) *Resource[T] {
	switch value := any(attributes).(type) {
	case []string:
		fixed := slices.Clone(value)
		r.attributes = func(context.Context) ([]string, error) { return fixed, nil }
	case func(context.Context) ([]string, error):
		if value == nil {
			panic("filament: Attributes takes a callback, not nil")
		}
		r.attributes = value
	}

	return r
}

// Reads replaces all reads, including the unnamed defaults. Each name may
// identify one record read and one list read.
func (r *Resource[T]) Reads(reads ...Read) *Resource[T] {
	r.records = map[string]*RecordRead{}
	r.lists = map[string]*ListRead{}
	for _, read := range reads {
		switch read := read.(type) {
		case *RecordRead:
			if r.records[read.name] != nil {
				panic(fmt.Sprintf("filament: duplicate record read %q", read.name))
			}
			r.records[read.name] = read
		case *ListRead:
			if r.lists[read.name] != nil {
				panic(fmt.Sprintf("filament: duplicate list read %q", read.name))
			}
			r.lists[read.name] = read
		}
	}

	return r
}

// Find looks up a model by primary key, independently of any list. An absent,
// out-of-scope or denied record returns nil without an error.
func (r *Resource[T]) Find(ctx context.Context, key any, read ...string) (*Record, error) {
	var name string
	if len(read) == 1 {
		name = read[0]
	}
	definition := r.records[name]
	if len(read) > 1 || definition == nil {
		return nil, errors.New("filament: unknown record read")
	}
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

	fields, err := r.fields(ctx, definition.only)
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
	definition := r.lists[request.Read]
	if len(options) > 1 || definition == nil {
		return nil, errors.New("filament: unknown list read")
	}
	page, err := definition.page(request)
	if err != nil {
		return nil, err
	}

	query := r.query(ctx)
	fields, err := r.fields(ctx, definition.only)
	if err != nil {
		return nil, err
	}
	query, err = definition.apply(query, request, fields, r.key.Column)
	if err != nil {
		return nil, err
	}
	results, err := query.Paginate(ctx, page)
	if err != nil {
		return nil, err
	}
	if len(results.Items()) > page.Size {
		return nil, errors.New("filament: the resource query must not apply per-group limits")
	}

	return results.Map(func(record T) Record { return r.project(record, fields) }), nil
}

func (r *Resource[T]) resourceSlug() string { return r.slug }

func (r *Resource[T]) query(ctx context.Context) *model.Builder[T] {
	query := model.Query[T]()
	if r.modify == nil {
		return query
	}

	// Scope groups OrWhere branches before Find or the list adds constraints.
	return query.Scope(func(query *model.Builder[T]) *model.Builder[T] { return r.modify(ctx, query) })
}

func (r *Resource[T]) fields(ctx context.Context, only []string) (map[string]db.Field, error) {
	if r.attributes == nil {
		return nil, nil
	}
	attributes, err := r.attributes(ctx)
	if err != nil {
		return nil, err
	}

	fields := map[string]db.Field{}
	for _, column := range attributes {
		if only != nil && !slices.Contains(only, column) {
			continue
		}
		field, err := persistenceColumn[T](column)
		if err != nil {
			return nil, err
		}
		if !hiddenColumn(reflect.TypeFor[T](), field) {
			fields[column] = field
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

func (r *Resource[T]) project(record T, fields map[string]db.Field) Record {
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
