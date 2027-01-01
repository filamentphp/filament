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
	query func(*Context, *relatedRead, []string, any) (*db.Query, error)
}

// NewRelationship names a belongs_to, has_one, has_many or belongs_to_many field. R is its related model.
func NewRelationship[R any](name string) Relationship {
	key, _ := modelKey[R]()

	return Relationship{name: name, model: reflect.TypeFor[R](), key: key, query: func(ctx *Context, read *relatedRead, columns []string, condition any) (*db.Query, error) {
		query, err := ctx.NewQuery[R]()
		if err != nil {
			return nil, err
		}
		remote := read.remote.Column
		if read.linked {
			query = query.Join(read.pivot, read.pivotRelated, "=", key.Column)
			remote = read.pivotParent
		}
		if scope := read.scope; scope != "" {
			method := reflect.ValueOf(new(R)).MethodByName(scope)
			if !method.IsValid() || method.Type() != reflect.TypeFor[func(*model.Builder[R]) *model.Builder[R]]() {
				return nil, fmt.Errorf("filament: invalid relationship scope %q", scope)
			}
			// Keep the scope on each link. A related key alone cannot distinguish a permitted link from another parent's link.
			query = query.Scope(method.Interface().(func(*model.Builder[R]) *model.Builder[R]))
		}
		if condition != nil {
			modify, ok := condition.(aggregateCondition[R])
			if !ok {
				return nil, errors.New("filament: an aggregate condition must use the related model")
			}
			var missing bool
			query = query.Scope(func(scoped *model.Builder[R]) *model.Builder[R] {
				filtered := modify(ctx.Clone(), scoped)
				if filtered == nil {
					missing = true
					return scoped
				}

				return filtered
			})
			if missing {
				return nil, errors.New("filament: expected a related query")
			}
		}
		if read.hasOne {
			query = query.OrderBy(key.Column).Limit(1)
		}
		selected := query.LimitPer(remote).Select(columns...)
		if read.linked {
			selected = selected.Select(read.pivotParent + " as filament_parent_key")
		}

		return selected, nil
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
	local, remote                    db.Field
	scope                            string
	hasOne                           bool
	many                             bool
	linked                           bool
	pivot, pivotParent, pivotRelated string
	parentKeyType                    reflect.Type
	// join is the join model of a relationship that holds one beside each record.
	join reflect.Type
}

func (r *Resource[T]) relatedReads(ctx context.Context) (map[string]*relatedRead, error) {
	return r.tableRelatedReads(ctx, nil)
}

func (r *Resource[T]) tableRelatedReads(ctx context.Context, table *Table) (relatedReads, error) {
	var definitions []Relationship
	switch {
	case r != nil && r.relationships != nil:
		var err error
		definitions, err = r.relationships(ctx)
		if err != nil {
			return nil, err
		}
	case r == nil && table != nil:
		// A query table may supply related types, never extend a resource's allowlist.
		definitions = table.relationships
	default:
		return nil, nil
	}
	key, _ := modelKey[T]()
	reads := map[string]*relatedRead{}
	for _, definition := range definitions {
		read, err := definition.resolve(reflect.TypeFor[T](), key, true)
		if err != nil {
			return nil, err
		}
		reads[definition.name] = read
	}

	return reads, nil
}

// modelTag returns the kind of a field's model tag, such as has_many, and its options, such as foreign_key.
func modelTag(field reflect.StructField) (string, map[string]string) {
	kind, tags, _ := strings.Cut(field.Tag.Get("model"), ",")
	options := map[string]string{}
	for tag := range strings.SplitSeq(tags, ",") {
		name, value, _ := strings.Cut(tag, "=")
		options[name] = value
	}

	return kind, options
}

// pivotColumns returns the pivot table of a belongs_to_many relationship and
// its qualified parent and related columns.
func pivotColumns(parent, related reflect.Type, options map[string]string) (string, string, string) {
	parentName, relatedName := db.ColumnName(parent.Name()), db.ColumnName(related.Name())
	names := []string{parentName, relatedName}
	slices.Sort(names)
	pivot := cmp.Or(options["table"], strings.Join(names, "_"))

	return pivot, pivot + "." + cmp.Or(options["parent_column"], parentName+"_id"), pivot + "." + cmp.Or(options["related_column"], relatedName+"_id")
}

func (r Relationship) resolve(parent reflect.Type, key db.Field, display bool) (*relatedRead, error) {
	for field := range parent.Fields() {
		if !field.IsExported() || db.ColumnName(field.Name) != r.name {
			continue
		}
		if display && field.Tag.Get("json") == "-" {
			return nil, nil
		}
		kind, options := modelTag(field)
		if !display && (field.Type.Kind() != reflect.Slice || kind != "has_many" && kind != "belongs_to_many") {
			break
		}
		if !display && r.model == parent && field.Type.Elem() != parent {
			child := field.Type.Elem()

			return nil, fmt.Errorf("filament: %s.%s relates to %s, not %s; on the parent's page, set the child model with Model[%s]()", parent, field.Name, child, parent, child.Name())
		}
		var join reflect.Type
		if !display && kind == "belongs_to_many" && field.Type.Kind() == reflect.Slice {
			// A join model declares the columns on each link, such as a member's role.
			join = joinModel(field.Type.Elem(), r.model)
		}
		if options["of_many"] != "" || field.Type.Kind() != reflect.Pointer && field.Type.Kind() != reflect.Slice || field.Type.Elem() != r.model && join == nil {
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
			pivot, pivotParent, pivotRelated := pivotColumns(parent, r.model, options)

			return &relatedRead{
				Relationship: r, many: true, linked: true, local: key, remote: r.key, scope: options["scope"], join: join,
				pivot: pivot, pivotParent: pivotParent, pivotRelated: pivotRelated,
				parentKeyType: parent.FieldByIndex(key.Index).Type,
			}, nil
		case "has_one", "has_many":
			local, remote = cmp.Or(options["local_key"], key.Column), cmp.Or(options["foreign_key"], db.ColumnName(parent.Name())+"_id")
		default:
			return nil, errors.New("filament: unsupported display relationship")
		}
		read := &relatedRead{Relationship: r, hasOne: kind == "has_one", many: kind == "has_many", scope: options["scope"]}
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

	if !display {
		return nil, fmt.Errorf("filament: expected a has_many or belongs_to_many relationship %q to %s", r.name, r.model)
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
	reads := relatedReads{}
	loads := map[string]map[string]db.Field{}
	for _, field := range fields {
		if read := field.related; read != nil {
			if loads[read.name] == nil {
				reads[read.name] = read
				loads[read.name] = map[string]db.Field{}
			}
			loads[read.name][field.Column] = field.Field
		}
	}
	for name, columns := range loads {
		read := reads[name]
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
			for column, value := range records[key] {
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
				rows[index].Attributes[name] = value
			}
		}
	}

	return nil
}

func (r *relatedRead) load(ctx *Context, keys []any, fields map[string]db.Field) (map[string]map[string]any, error) {
	rows := map[string]map[string]any{}
	if len(keys) == 0 {
		return rows, nil
	}
	columns := append([]string{r.key.Column, r.remote.Column}, slices.Collect(maps.Keys(fields))...)
	slices.Sort(columns)
	columns = slices.Compact(columns)
	query, err := r.query(ctx, r, columns, nil)
	if err != nil {
		return nil, err
	}
	recordType, remote, match := r.model, r.remote, r.remote.Column
	if r.linked {
		// Scan the parent alongside each link without requiring a pivot field on the model.
		match = r.pivotParent
		remote = db.Field{Index: []int{0}}
		scan := []reflect.StructField{{Name: "Parent", Type: r.parentKeyType, Tag: `db:"filament_parent_key"`}}
		for _, column := range columns {
			field := r.key
			if requested, ok := fields[column]; ok {
				field = requested
				fields[column] = db.Field{Index: []int{len(scan)}}
			}
			scan = append(scan, reflect.StructField{Name: fmt.Sprintf("Column%d", len(scan)), Type: r.model.FieldByIndex(field.Index).Type, Tag: reflect.StructTag(fmt.Sprintf("db:%q", column))})
		}
		recordType = reflect.StructOf(scan)
	}
	models := reflect.New(reflect.SliceOf(recordType))
	if err := query.WhereIn(match, keys).GetInto(ctx, models.Interface()); err != nil {
		return nil, err
	}
	for index := range models.Elem().Len() {
		record := models.Elem().Index(index)
		key := selectorKey(displayValue(remote.Value(record)))
		if rows[key] == nil {
			rows[key] = map[string]any{}
		}
		for column, field := range fields {
			value := field.Value(record)
			if !r.many {
				rows[key][column] = value.Interface()
			} else {
				// One value per related row, even a blank one, so a calculation can pair fields of the same row.
				items, _ := rows[key][column].([]any)
				rows[key][column] = append(items, displayValue(value))
			}
		}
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
