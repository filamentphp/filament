package filament

import (
	"errors"
	"fmt"
	"reflect"
	"slices"
	"strings"
	"sync"

	"go.laravel.com/db"
	"go.laravel.com/model"
)

type tableRelationship struct {
	owner, name string
	parent      *parentRelationship
	linkColumn  string
	query       func() (*db.Query, *db.Query)
	// pivot is set for a many-to-many relationship.
	pivot *tablePivot
}

type tablePivot struct {
	relationshipTable
	// owner is the verified owner record.
	owner any
	// rows selects a pivot column of the owner's links beside each related key
	// and, with an id, each link's key.
	rows func(column string) *db.Query
	id   bool
}

type relationshipTable struct {
	table, parentColumn, relatedColumn string
	// join is the relationship's join model, or nil without one.
	join reflect.Type
}

// AllowDuplicates displays each many-to-many link, keyed by the join table's id.
func (t *Table) AllowDuplicates[V bool | func(*Context) (bool, error)](condition V) *Table {
	t.allowDuplicates = NewProp[bool](condition)

	return t
}

// ModifyQueryUsing narrows the model query without replacing earlier restrictions.
func (t *Table) ModifyQueryUsing[T any](modify func(*Context, *model.Builder[T]) *model.Builder[T]) *Table {
	if modify == nil {
		panic("filament: a query modifier cannot be nil")
	}
	t.modifiers = append(t.modifiers, modify)

	return t
}

func (t *Table) usesLinkKeys() bool {
	return t.relationship != nil && t.relationship.linkColumn != ""
}

func bindRelationshipTable[T, Owner any](ctx *Context, table *Table, owner *Owner, name string, related ResourceReader) error {
	link, kind, err := relationshipDetails[Owner, T](name)
	if err != nil {
		return err
	}
	pivot := link.table
	// Resolve once for this owner so the query, controls and available methods agree.
	var linkColumn string
	if pivot != "" {
		duplicates, err := table.allowDuplicates.Resolve(ctx)
		if err != nil {
			return err
		}
		if duplicates {
			linkColumn = pivot + ".id"
		}
	}
	table.WithoutRecords()
	if related == nil {
		table.list, table.resource, table.reorderPolicy = nil, nil, nil
		table.Query[T](func(ctx *Context) (*model.Builder[T], error) { return ctx.NewQuery[T]() })
	}
	key, _ := modelKey[T]()
	table.relationship = &tableRelationship{
		owner: persistenceKey(owner), name: name, linkColumn: linkColumn,
		query: func() (*db.Query, *db.Query) {
			// tenantquery:allow model.Related: Native links only narrow the outer query, which applies resource or standalone model ownership.
			keys := model.Related[T](owner, name).Reorder().Select(key.Column)
			var links *db.Query
			if linkColumn != "" {
				// Project the link from the native relationship itself so pivot scopes still apply.
				links = keys.Reselect(modelTable[T]()+"."+key.Column+" as related_key", linkColumn+" as filament_link_key").Distinct()
			}

			return keys, links
		},
	}
	if pivot != "" {
		if err := table.bindPivot(link); err != nil {
			return err
		}
		relation := table.relationship
		relation.pivot = &tablePivot{relationshipTable: link, owner: owner}
		relation.pivot.id = link.join != nil && slices.ContainsFunc(db.Fields(link.join), func(field db.Field) bool { return field.Column == "id" })
		relation.pivot.rows = func(column string) *db.Query {
			selected := []string{link.table + "." + link.relatedColumn + " as filament_related_key", link.table + "." + column + " as " + column}
			if relation.pivot.id {
				selected = append(selected, link.table+".id as filament_link_key")
			}
			// tenantquery:allow model.Related: The pivot values only correlate with the outer query, which applies resource or standalone model ownership.
			return model.Related[T](owner, name).Reorder().Select(key.Column).Reselect(selected...)
		}
	}
	if kind == "has_many" || kind == "belongs_to_many" {
		resource, _ := ctx.ResourcePage()
		parent := resource.actionRelationship(name)
		// Keep the verified owner's primary key, not the route parameter or the selected row.
		ownerKey := parent.key.Value(reflect.ValueOf(owner).Elem()).Interface()
		parent.owner = func(*Context) (any, error) { return ownerKey, nil }
		table.relationship.parent = parent
	}

	return nil
}

func relationshipDetails[Owner, T any](name string) (relationshipTable, string, error) {
	parent := reflect.TypeFor[Owner]()
	for field := range parent.Fields() {
		if !field.IsExported() || db.ColumnName(field.Name) != name || field.Type.Kind() != reflect.Slice {
			continue
		}
		kind, tags, _ := strings.Cut(field.Tag.Get("model"), ",")
		switch kind {
		case "has_many", "has_many_through", "morph_many":
			return relationshipTable{}, kind, nil
		case "belongs_to_many", "morph_to_many", "morphed_by_many":
			parentName, relatedName := db.ColumnName(parent.Name()), db.ColumnName(reflect.TypeFor[T]().Name())
			link := relationshipTable{parentColumn: parentName + "_id", relatedColumn: relatedName + "_id", join: joinModel(field.Type.Elem(), reflect.TypeFor[T]())}
			var morph string
			for tag := range strings.SplitSeq(tags, ",") {
				option, value, _ := strings.Cut(tag, "=")
				switch option {
				case "table":
					link.table = value
				case "name":
					morph = value
				case "parent_column":
					link.parentColumn = value
				case "related_column":
					link.relatedColumn = value
				}
			}
			if link.table == "" && morph != "" {
				link.table = db.TableName(morph)
			}
			if link.table == "" {
				names := []string{parentName, relatedName}
				slices.Sort(names)
				link.table = strings.Join(names, "_")
			}

			return link, kind, nil
		}
	}

	return relationshipTable{}, "", fmt.Errorf("filament: expected a collection relationship %q on %s", name, parent)
}

// bindPivot checks that the join model declares each pivot column.
func (t *Table) bindPivot(link relationshipTable) error {
	for _, column := range t.columns {
		settings := column.columnBase()
		if !isPivotAttribute(settings.attributeCase) {
			continue
		}
		name := strings.TrimPrefix(settings.name, pivotState+".")
		if err := checkPivotColumns(link.join, link.parentColumn, link.relatedColumn, []*Attribute{NewAttribute(name)}); err != nil {
			return err
		}
	}

	return nil
}

// canViewPivotColumn reports whether the caller may view a pivot column,
// which depends only on the owner.
func (t *Table) canViewPivotColumn(ctx *Context, settings *columnSettings) (bool, error) {
	if t.relationship == nil || t.relationship.pivot == nil {
		return false, nil
	}

	return resourceAllowed(NewAttributeFromAttribute(publicAttributeCase(settings.attributeCase)).ViewAuthorization(ctx, t.relationship.pivot.owner))
}

// pivotValue reads a pivot column from each row's link. A row that stands
// for several links shows the first by its key.
func (t *Table) pivotValue(ctx *Context, settings *columnSettings, outer, key string) (*relatedValue, error) {
	allowed, err := t.canViewPivotColumn(ctx, settings)
	if err != nil || !allowed {
		return nil, err
	}
	relation := t.relationship
	column := strings.TrimPrefix(settings.name, pivotState+".")
	value := &relatedValue{name: settings.name, operation: "pivot", field: resourceField{
		Field: db.Field{Column: "filament_pivot." + column}, attribute: NewAttribute(settings.name),
		columnType: NewAttribute(column).Type(reflect.New(relation.pivot.join).Interface()),
	}}
	duplicates := relation.linkColumn != ""
	if relation.pivot.id && !duplicates {
		value.order = "filament_pivot.filament_link_key"
	}
	value.query = sync.OnceValues(func() (*db.Query, error) {
		// tenantquery:allow db.TableSub: Alias the owner's links before correlating, including for self-relations.
		query := db.TableSub(relation.pivot.rows(column), "filament_pivot").WhereColumn("filament_pivot.filament_related_key", "=", outer+"."+key)
		if duplicates {
			query = query.WhereColumn("filament_pivot.filament_link_key", "=", "filament_links.filament_link_key")
		}

		return query, nil
	})

	return value, nil
}

func (t *Table) restrictQuery[T any](ctx *Context, query *model.Builder[T], selection *resolvedList, key string) (*model.Builder[T], error) {
	if relation := t.relationship; relation != nil {
		keys, links := relation.query()
		selection.links = links
		query = restrictQuery(query, keys, key, selection.mode)
	}
	for _, modifier := range t.modifiers {
		modify, ok := modifier.(func(*Context, *model.Builder[T]) *model.Builder[T])
		if !ok {
			return nil, errors.New("filament: table query modifier must use the table model")
		}
		scope := modify(ctx.Clone(), query)
		if scope == nil {
			return nil, errors.New("filament: expected a modified table query")
		}
		query = restrictQuery(query, scope.Reorder().Select(key), key, selection.mode)
	}

	return query, nil
}

func (s *resolvedList) selectRows[T any](query *model.Builder[T], columns []string, key string) *db.Query {
	selected := query.Select(columns...)
	if s.links == nil {
		return selected
	}
	direction := db.Asc
	if (s.options.Direction == "desc") != s.position.Before {
		direction = db.Desc
	}

	return selected.JoinSub(s.links, "filament_links", "filament_links.related_key", "=", modelTable[T]()+"."+key).
		Select("filament_links.filament_link_key").OrderByDirection("filament_links.filament_link_key", direction)
}
