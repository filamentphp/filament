package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/db"
	"go.laravel.com/model"
)

// Relationship identifies a model relationship authorized for display.
type Relationship struct {
	name  string
	model reflect.Type
	key   db.Field
	query func(*Context, string, []string) (*db.Query, error)
}

// NewRelationship names a belongs_to, has_one or has_many field, or a
// belongs_to_many field for a view action's select. R is its related model.
func NewRelationship[R any](name string) Relationship {
	key, _ := modelKey[R]()

	return Relationship{name: name, model: reflect.TypeFor[R](), key: key, query: func(ctx *Context, scope string, columns []string) (*db.Query, error) {
		query, err := ctx.NewQuery[R]()
		if err != nil {
			return nil, err
		}
		if scope != "" {
			method := reflect.ValueOf(new(R)).MethodByName(scope)
			if !method.IsValid() || method.Type() != reflect.TypeFor[func(*model.Builder[R]) *model.Builder[R]]() {
				return nil, fmt.Errorf("filament: invalid relationship scope %q", scope)
			}
			modify := method.Interface().(func(*model.Builder[R]) *model.Builder[R])
			query = query.WhereIn(key.Column, modify(query).Reorder().Select(key.Column))
		}

		return query.Select(columns...), nil
	}}
}

// Relationships replaces the relationships that entries and table columns may read.
func (r *Resource[T]) Relationships[V Relationship | func(context.Context) ([]Relationship, error)](relationships ...V) *Resource[T] {
	if fixed, ok := any(relationships).([]Relationship); ok {
		r.relationships, r.relationshipsUsing = resourceSetting[[]Relationship](slices.Clone(fixed)), false
	} else if len(relationships) == 1 {
		r.relationships, r.relationshipsUsing = resourceSetting[[]Relationship](relationships[0]), true
	} else {
		panic("filament: Relationships takes relationships or one callback")
	}

	return r
}

// WithoutRelationships removes all relationships authorized for display.
func (r *Resource[T]) WithoutRelationships() *Resource[T] {
	r.relationships, r.relationshipsUsing = nil, false

	return r
}

type relatedRead struct {
	Relationship
	local, remote db.Field
	scope         string
	many          bool
	linked        bool
}

func (r *Resource[T]) relatedReads(ctx context.Context) (map[string]*relatedRead, error) {
	return r.relationshipReads(ctx, false)
}

func (r *Resource[T]) relationshipReads(ctx context.Context, includeLinked bool) (map[string]*relatedRead, error) {
	if r == nil || r.relationships == nil {
		return nil, nil
	}
	definitions, err := r.relationships(ctx)
	if err != nil {
		return nil, err
	}
	reads := map[string]*relatedRead{}
	for _, definition := range definitions {
		read, err := definition.resolve(reflect.TypeFor[T](), r.key)
		if err != nil {
			return nil, err
		}
		// Only an association's own loader can read through its pivot table.
		if read != nil && read.linked && !includeLinked {
			continue
		}
		reads[definition.name] = read
	}

	return reads, nil
}

func (r Relationship) resolve(parent reflect.Type, key db.Field) (*relatedRead, error) {
	for field := range parent.Fields() {
		if !field.IsExported() || db.ColumnName(field.Name) != r.name {
			continue
		}
		if field.Tag.Get("json") == "-" {
			return nil, nil
		}
		kind, tags, _ := strings.Cut(field.Tag.Get("model"), ",")
		options := map[string]string{}
		for tag := range strings.SplitSeq(tags, ",") {
			name, value, _ := strings.Cut(tag, "=")
			options[name] = value
		}
		if options["of_many"] != "" || field.Type.Kind() != reflect.Pointer && field.Type.Kind() != reflect.Slice || field.Type.Elem() != r.model {
			break
		}
		var local, remote string
		switch kind {
		case "belongs_to":
			local, remote = cmp.Or(options["foreign_key"], r.name+"_id"), cmp.Or(options["owner_key"], r.key.Column)
		case "belongs_to_many":
			if field.Type.Kind() != reflect.Slice {
				break
			}

			return &relatedRead{Relationship: r, many: true, linked: true, remote: db.Field{Column: cmp.Or(options["owner_key"], r.key.Column)}}, nil
		case "has_one", "has_many":
			local, remote = cmp.Or(options["local_key"], key.Column), cmp.Or(options["foreign_key"], db.ColumnName(parent.Name())+"_id")
		default:
			return nil, errors.New("filament: unsupported display relationship")
		}
		read := &relatedRead{Relationship: r, many: kind == "has_many", scope: options["scope"]}
		for _, column := range db.Fields(parent) {
			if column.Column == local {
				read.local = column
			}
		}
		for _, column := range db.Fields(r.model) {
			if column.Column == remote {
				read.remote = column
			}
		}
		if read.local.Column != "" && read.remote.Column != "" {
			return read, nil
		}
	}

	return nil, fmt.Errorf("filament: invalid display relationship %q on %s", r.name, parent)
}

func (r *relatedRead) visible(name string) (db.Field, bool) {
	for _, field := range db.Fields(r.model) {
		if field.Column == name && visibleColumnType(r.model, field) != nil {
			return field, true
		}
	}

	return db.Field{}, false
}

func loadRelated[T any](ctx context.Context, models []T, rows []Record, fields map[string]resourceField) error {
	loads := map[*relatedRead]map[string]db.Field{}
	for _, field := range fields {
		if read := field.related; read != nil {
			if loads[read] == nil {
				loads[read] = map[string]db.Field{}
			}
			loads[read][field.Column] = field.Field
		}
	}
	for read, columns := range loads {
		keys := map[string]any{}
		local := map[int]string{}
		for index := range models {
			if value := displayValue(read.local.Value(reflect.ValueOf(&models[index]).Elem())); value != nil {
				local[index] = selectorKey(value)
				keys[local[index]] = value
			}
		}
		records, err := read.load(newContext(ctx, nil), slices.Collect(maps.Values(keys)), columns)
		if err != nil {
			return err
		}
		for index, key := range local {
			if record := records[key]; record.IsValid() {
				for column, field := range columns {
					name := read.name + "." + column
					// The root record decides, as the related record is never loaded for checks.
					if attribute := fields[name].attribute; attribute.checksView() {
						allowed, err := resourceAllowed(attribute.ViewAuthorization(ctx, &models[index]))
						if err != nil {
							return err
						}
						if !allowed {
							continue
						}
					}
					rows[index].Attributes[name] = field.Value(record).Interface()
				}
			}
		}
	}

	return nil
}

func (r *relatedRead) load(ctx *Context, keys []any, fields map[string]db.Field) (map[string]reflect.Value, error) {
	rows := map[string]reflect.Value{}
	if len(keys) == 0 {
		return rows, nil
	}
	columns := append([]string{r.key.Column, r.remote.Column}, slices.Collect(maps.Keys(fields))...)
	slices.Sort(columns)
	query, err := r.query(ctx, r.scope, slices.Compact(columns))
	if err != nil {
		return nil, err
	}
	models := reflect.New(reflect.SliceOf(r.model))
	if err := query.WhereIn(r.remote.Column, keys).GetInto(ctx, models.Interface()); err != nil {
		return nil, err
	}
	for index := range models.Elem().Len() {
		record := models.Elem().Index(index)
		rows[selectorKey(displayValue(r.remote.Value(record)))] = record
	}

	return rows, nil
}

func displayValue(value reflect.Value) any {
	value = reflect.Indirect(value)
	if !value.IsValid() {
		return nil
	}

	return value.Interface()
}
