package filament

import (
	"cmp"
	"errors"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/db"
	"go.laravel.com/model"
)

type importAssociation struct {
	state      any
	foreignKey string
	key        any
	append     func(*Context) error
}

// Relationship accepts a belongs_to or belongs_to_many relationship. An empty name uses the column name.
func (c *ImportColumn) Relationship[Parent, Related any, V aggregateName](name V) *ImportColumn {
	setting := NewProp[string](name)
	c.relationship = func(ctx *Context, value, lookup any) (*importAssociation, error) {
		name, err := setting.Resolve(ctx)
		if err != nil {
			return nil, err
		}

		return resolveImportRelationship[Parent, Related](ctx, c, db.ColumnName(cmp.Or(name, c.name)), value, lookup)
	}

	return c
}

// WithoutRelationship removes both the relationship mapping and its custom lookup.
func (c *ImportColumn) WithoutRelationship() *ImportColumn {
	c.relationship, c.resolveUsing = nil, nil
	return c
}

// RelationshipResolveUsing matches any listed column or rechecks the records returned by the callback.
func (c *ImportColumn) RelationshipResolveUsing[V string | []string | func(*Context, any) (any, error)](resolve V) *ImportColumn {
	switch setting := any(resolve).(type) {
	case string:
		return c.RelationshipResolveUsing([]string{setting})
	case []string:
		columns := slices.Clone(setting)
		c.resolveUsing = func(*Context, any) (any, error) { return columns, nil }
	case func(*Context, any) (any, error):
		c.resolveUsing = setting
	}

	return c
}

// WithoutRelationshipResolveUsing restores lookup by the relationship's owner key.
func (c *ImportColumn) WithoutRelationshipResolveUsing() *ImportColumn {
	c.resolveUsing = nil
	return c
}

func (c *ImportColumn) resolveAssociation(ctx *Context, value any, cached *importAssociation) (*importAssociation, error) {
	if cached != nil && reflect.DeepEqual(cached.state, value) {
		return cached, nil
	}
	var lookup any
	if c.resolveUsing != nil {
		var err error
		lookup, err = c.resolveUsing(ctx, value)
		if err != nil {
			return nil, err
		}
	}
	association, err := c.relationship(ctx, value, lookup)
	if err != nil {
		return nil, err
	}
	// A later hook can modify a list in place.
	association.state = cloneValue(value)

	return association, nil
}

func importValues(value any) []any {
	if value == nil {
		return nil
	}
	if items, ok := value.([]any); ok {
		return items
	}

	return []any{value}
}

func resolveImportRelationship[Parent, Related any](ctx *Context, column *ImportColumn, name string, value, lookup any) (*importAssociation, error) {
	parent, err := ctx.Subject[Parent]()
	if err != nil {
		return nil, err
	}
	field, ok := reflect.TypeFor[Parent]().FieldByNameFunc(func(field string) bool { return db.ColumnName(field) == name })
	if !ok || parent == nil {
		return nil, errors.New("filament: missing import relationship")
	}
	kind, raw, _ := strings.Cut(field.Tag.Get("model"), ",")
	options := map[string]string{}
	for option := range strings.SplitSeq(raw, ",") {
		key, value, _ := strings.Cut(option, "=")
		options[key] = value
	}
	association := &importAssociation{}
	related := reflect.TypeFor[Related]()
	switch {
	case kind == "belongs_to" && field.Type == reflect.PointerTo(related):
		association.foreignKey = cmp.Or(options["foreign_key"], name+"_id")
	case kind == "belongs_to_many" && field.Type.Kind() == reflect.Slice:
		element := field.Type.Elem()
		if element != related {
			if element.Kind() != reflect.Struct || element.NumField() != 2 {
				return nil, errors.New("filament: invalid import relationship type")
			}
			embedded, ok := element.FieldByName(related.Name())
			if !ok || !embedded.Anonymous || embedded.Type != related || element.Field(1-embedded.Index[0]).Tag.Get("model") != "join" {
				return nil, errors.New("filament: invalid import join model")
			}
		}
	default:
		return nil, errors.New("filament: imports require a belongs_to or belongs_to_many relationship")
	}
	primary, err := model.KeyField(related)
	if err != nil {
		return nil, err
	}
	key := keyColumn[Related](primary)
	owner, err := persistenceColumn[Related](cmp.Or(options["owner_key"], key))
	if err != nil {
		return nil, err
	}
	base, err := ctx.NewQuery[Related]()
	if err != nil {
		return nil, err
	}
	if name := options["scope"]; name != "" {
		method := reflect.ValueOf(new(Related)).MethodByName(name)
		if !method.IsValid() {
			return nil, errors.New("filament: missing import relationship scope")
		}
		scope, ok := method.Interface().(func(*model.Builder[Related]) *model.Builder[Related])
		if !ok {
			return nil, errors.New("filament: invalid import relationship scope")
		}
		base = base.WhereIn(key, base.Scope(scope).Select(key))
	}
	columns := []string{owner.Column}
	var items []any
	seen := map[any]bool{}
	for _, item := range importValues(value) {
		if blank(item) {
			continue
		}
		kind := reflect.TypeOf(item).Kind()
		if kind != reflect.String && (kind < reflect.Bool || kind > reflect.Float64) {
			return nil, column.failure(ctx, "relationship")
		}
		if !seen[item] {
			seen[item] = true
			items = append(items, item)
		}
	}
	var records []Related
	switch result := lookup.(type) {
	case nil:
		if column.resolveUsing != nil && len(items) > 0 {
			return nil, column.failure(ctx, "relationship")
		}
	case string:
		columns = []string{result}
	case []string:
		columns = result
	case Related:
		records = []Related{result}
	case *Related:
		if result == nil {
			return nil, column.failure(ctx, "relationship")
		}
		records = []Related{*result}
	case []Related:
		if result == nil {
			return nil, column.failure(ctx, "relationship")
		}
		records = result
	case []*Related:
		records = make([]Related, len(result))
		for index, record := range result {
			if record == nil {
				return nil, column.failure(ctx, "relationship")
			}
			records[index] = *record
		}
	default:
		return nil, column.failure(ctx, "relationship")
	}
	requested := len(items)
	if records != nil {
		if len(records) < requested {
			return nil, column.failure(ctx, "relationship")
		}
		columns = []string{key}
		items = model.Keys(records)
	}
	if len(columns) == 0 || len(items) == 0 && !blank(value) {
		return nil, column.failure(ctx, "relationship")
	}
	for _, name := range columns {
		if _, err := persistenceColumn[Related](name); err != nil {
			return nil, err
		}
	}
	var keys []any
	for _, item := range items {
		query := base.WhereGroup(func(group *model.Builder[Related]) *model.Builder[Related] {
			for _, name := range columns {
				group = group.OrWhere(name, "=", item)
			}

			return group
		})
		if association.foreignKey != "" {
			query = query.Limit(1)
		}
		matches, err := query.LockForUpdate().Get(ctx)
		if err != nil {
			return nil, err
		}
		if len(matches) == 0 {
			return nil, column.failure(ctx, "relationship")
		}
		for _, record := range matches {
			id := owner.Value(reflect.ValueOf(record)).Interface()
			if !slices.Contains(keys, id) {
				keys = append(keys, id)
			}
		}
	}
	if records != nil && len(keys) < requested {
		return nil, column.failure(ctx, "relationship")
	}
	if association.foreignKey != "" {
		if len(keys) > 1 {
			return nil, column.failure(ctx, "relationship")
		}
		if len(keys) == 1 {
			association.key = keys[0]
		}

		return association, nil
	}
	association.append = func(ctx *Context) error {
		links, _, err := scopedRelated[Related](ctx, parent, name)
		if err != nil {
			return err
		}
		for _, id := range keys {
			linked, err := links.WhereEq(key, id).Exists(ctx)
			if err != nil {
				return err
			}
			if linked {
				continue
			}
			// tenantquery:allow model.AttachTo: Both the saved parent and the locked related record passed their scopes.
			if err := model.AttachTo(ctx, parent, name, id); err != nil {
				return err
			}
		}

		return nil
	}

	return association, nil
}
