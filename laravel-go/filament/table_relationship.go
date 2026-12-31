package filament

import (
	"errors"
	"fmt"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/db"
	"go.laravel.com/model"
)

type tableRelationship struct {
	owner, name string
	parent      *parentRelationship
	linkColumn  string
	query       func() (*db.Query, *db.Query)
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
	pivot, kind, err := relationshipDetails[Owner, T](name)
	if err != nil {
		return err
	}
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

func relationshipDetails[Owner, T any](name string) (string, string, error) {
	parent := reflect.TypeFor[Owner]()
	for field := range parent.Fields() {
		if !field.IsExported() || db.ColumnName(field.Name) != name || field.Type.Kind() != reflect.Slice {
			continue
		}
		kind, tags, _ := strings.Cut(field.Tag.Get("model"), ",")
		switch kind {
		case "has_many", "has_many_through", "morph_many":
			return "", kind, nil
		case "belongs_to_many", "morph_to_many", "morphed_by_many":
			var morph string
			for tag := range strings.SplitSeq(tags, ",") {
				option, value, _ := strings.Cut(tag, "=")
				switch option {
				case "table":
					return value, kind, nil
				case "name":
					morph = value
				}
			}
			if morph != "" {
				return db.TableName(morph), kind, nil
			}
			names := []string{db.ColumnName(parent.Name()), db.ColumnName(reflect.TypeFor[T]().Name())}
			slices.Sort(names)

			return strings.Join(names, "_"), kind, nil
		}
	}

	return "", "", fmt.Errorf("filament: expected a collection relationship %q on %s", name, parent)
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
