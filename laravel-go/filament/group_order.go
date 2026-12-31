package filament

import (
	"context"
	"errors"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/db"
	"go.laravel.com/model"
)

func (s *resolvedList) orderGroup[T any](ctx context.Context, query *model.Builder[T]) (*model.Builder[T], error) {
	// On can override the request connection. Laravel doesn't expose that
	// connection, so compare how both compile an identifier and a binding.
	if !reflect.DeepEqual(query, query.On(nil)) {
		key, _ := modelKey[T]()
		probe := query.WhereEq(key.Column, 1)
		actual, _, err := probe.ToSQL(ctx)
		if err != nil {
			return nil, err
		}
		expected, _, err := probe.On(nil).ToSQL(ctx)
		if err != nil {
			return nil, err
		}
		if actual != expected {
			return nil, errors.New("filament: grouping needs the query and request to use the same SQL dialect")
		}
	}
	direction := db.Asc
	if s.options.GroupingDirection == "desc" {
		direction = db.Desc
	}
	if s.grouping.order != nil {
		order, ok := s.grouping.order.(func(context.Context, *model.Builder[T], db.Direction) *model.Builder[T])
		if !ok {
			return nil, errors.New("filament: the group order must use the list model")
		}
		ordered := order(ctx, new(*query), direction)
		if ordered == nil || !reflect.DeepEqual(ordered.Reorder(), query) {
			return nil, errors.New("filament: a group query may only change the ordering")
		}

		return ordered, nil
	}
	field := s.groupField
	fieldType := field.columnType
	for fieldType != nil && fieldType.Kind() == reflect.Pointer {
		fieldType = fieldType.Elem()
	}
	text := fieldType != nil && fieldType.Kind() == reflect.String
	if field.related == nil && !s.grouping.date && !text {
		return query.OrderByDirection(field.Column, direction), nil
	}
	table := modelTable[T]()
	column := table + "." + field.Column
	var sub *db.Query
	if field.related != nil {
		var err error
		if sub, err = relatedGroupValue[T](ctx, field); err != nil {
			return nil, err
		}
		column = "filament_related." + field.Column
	}
	orders, args := s.grouping.orderExpressions(db.From(ctx).Dialect(), column, text)
	for _, order := range orders {
		if sub == nil {
			query = query.OrderByRaw(order+" "+direction.String(), args...)
		} else if direction == db.Desc {
			query = query.OrderBySubDesc(sub.SelectRaw(order, args...))
		} else {
			query = query.OrderBySub(sub.SelectRaw(order, args...))
		}
	}

	return query, nil
}

// groupWhitespace is the whitespace a blank group key may consist of.
const groupWhitespace = " \t\n\r\v\f\u0085\u00a0\u1680\u2000\u2001\u2002\u2003\u2004\u2005\u2006\u2007\u2008\u2009\u200a\u2028\u2029\u202f\u205f\u3000"

func (g *Group) orderExpressions(dialect db.Dialect, column string, text bool) ([]string, []any) {
	quoted := dialect.Quote(column)
	if g.date {
		if dialect == db.SQLite {
			return []string{"date(" + quoted + ")"}, nil
		}

		return []string{"cast(" + quoted + " as date)"}, nil
	}
	if !text {
		return []string{quoted}, nil
	}

	// Blanks share the null key. Break collation ties by stored value before
	// the list sort can separate rows with the same exact key.
	switch dialect {
	case db.SQLite:
		return []string{"case when trim(" + quoted + ", ?) = '' then null else " + quoted + " end collate binary"}, []any{groupWhitespace}
	case db.Postgres:
		value := "case when btrim(" + quoted + "::text, ?) = '' then null else " + quoted + " end"

		return []string{value, "cast(" + value + " as text) collate \"C\""}, []any{groupWhitespace}
	default:
		value := "case when " + quoted + " not regexp ? then null else " + quoted + " end"

		return []string{value, "cast(" + value + " as binary)"}, []any{"[^" + groupWhitespace + "]"}
	}
}

// Laravel's builder doesn't expose its orders. Check the compiled prefix and
// bindings without replaying the callback or reconstructing its SQL.
func checkGroupOrder[T any](ctx context.Context, grouped, sorted *model.Builder[T]) error {
	compile := func(query *model.Builder[T]) (string, []any, error) {
		// tenantquery:allow model.WithoutLimit: Compare scoped SQL without trailing pagination. Neither copy runs.
		return query.WithoutLimit().Offset(0).ToSQL(ctx)
	}
	prefix, groupArgs, err := compile(grouped)
	if err != nil {
		return err
	}
	statement, args, err := compile(sorted)
	if err != nil {
		return err
	}
	removed := errors.New("filament: append the sort without removing the grouping order")
	if len(args) < len(groupArgs) || (statement != prefix && !strings.HasPrefix(statement, prefix+", ")) {
		return removed
	}
	if slices.EqualFunc(groupArgs, args[:len(groupArgs)], reflect.DeepEqual) {
		return nil
	}

	// WherePast and similar conditions resolve the clock on each compilation,
	// even in order subqueries. Both queries must still use the clock.
	_, nextGroupArgs, err := compile(grouped)
	if err != nil {
		return err
	}
	_, nextArgs, err := compile(sorted)
	if err != nil {
		return err
	}
	for index, value := range groupArgs {
		if reflect.DeepEqual(value, args[index]) {
			continue
		}
		if reflect.DeepEqual(value, nextGroupArgs[index]) || reflect.DeepEqual(args[index], nextArgs[index]) {
			return removed
		}
	}

	return nil
}

// relatedGroupValue reads a related group field of each record of T through
// its scoped to-one relationship, as filament_related.
func relatedGroupValue[T any](ctx context.Context, field resourceField) (*db.Query, error) {
	read := field.related
	source, err := read.query(newContext(ctx, nil), read, slices.Compact([]string{read.remote.Column, field.Column}), nil)
	if err != nil {
		return nil, err
	}

	// tenantquery:allow db.TableSub: Alias the scoped to-one read so a self-relation cannot shadow the parent.
	return db.TableSub(source, "filament_related").WhereColumn("filament_related."+read.remote.Column, "=", modelTable[T]()+"."+read.local.Column).Limit(1), nil
}
