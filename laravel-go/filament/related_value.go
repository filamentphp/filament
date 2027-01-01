package filament

import (
	"reflect"
	"strings"
	"sync"

	"go.laravel.com/db"
)

// A target belongs to one request. Its SQL is shared by search, sort and
// projection, but a display-only list needs only the batched loader.
type relatedValue struct {
	name, operation string
	field           resourceField
	query           func() (*db.Query, error)
	// order picks the first of several pivot values.
	order string
}

type relatedReads map[string]*relatedRead

type relatedProjection struct {
	table       *Table
	reads       relatedReads
	declared    map[string]bool
	definitions attributeDefinitions
}

func (r relatedReads) field(name string, attribute *Attribute) resourceField {
	relation, column, _ := strings.Cut(name, ".")
	if read := r[relation]; read != nil {
		if field, visible := read.visible(column); visible {
			return resourceField{Field: field, related: read, attribute: attribute, columnType: visibleColumnType(read.model, field)}
		}
	}

	return resourceField{}
}

func (p *relatedProjection) target[T any](ctx *Context, resource *Resource[T], name string, aggregate *columnAggregate, attribute *Attribute) (*relatedValue, error) {
	if p.reads == nil {
		reads, err := resource.tableRelatedReads(ctx, p.table)
		if err != nil {
			return nil, err
		}
		p.reads = reads
	}
	if table := p.table; table != nil {
		for _, column := range table.columns {
			if settings := column.columnBase(); settings.name == name && isPivotAttribute(settings.attributeCase) {
				key, _ := modelKey[T]()

				return table.pivotValue(ctx, settings, modelTable[T](), key.Column)
			}
		}
	}
	value := &relatedValue{name: name}
	var condition any
	if aggregate == nil {
		value.field = p.reads.field(name, attribute)
	} else {
		if field, err := persistenceColumn[T](name); err == nil && visibleColumnType(reflect.TypeFor[T](), field) == nil {
			return nil, nil
		}
		relation, err := aggregate.relationship.Resolve(ctx)
		if err != nil || p.reads[relation] == nil {
			return nil, err
		}
		value.operation, condition = aggregate.operation, aggregate.condition
		if aggregate.operation == "count" || aggregate.operation == "exists" {
			value.field = resourceField{related: p.reads[relation], attribute: attribute}
		} else {
			column, err := aggregate.column.Resolve(ctx)
			if err != nil {
				return nil, err
			}
			// An alias grants its input unless the resource also restricts that path.
			path := relation + "." + column
			if p.declared[path] {
				allowed, err := p.definitions.readable(ctx, []string{path})
				if err != nil || len(allowed) == 0 || allowed[0].checksView() {
					return nil, err
				}
			}
			value.field = p.reads.field(path, attribute)
		}
	}
	if value.field.related == nil {
		return nil, nil
	}
	value.correlate[T](ctx, condition)

	return value, nil
}

func (v *relatedValue) correlate[T any](ctx *Context, condition any) {
	read := v.field.related
	v.query = sync.OnceValues(func() (*db.Query, error) {
		columns := []string{read.remote.Column}
		if column := v.field.Column; column != "" && column != read.remote.Column {
			columns = append(columns, column)
		}
		rows, err := read.query(ctx, read, columns, condition)
		if err != nil {
			return nil, err
		}
		remote := read.remote.Column
		if read.linked {
			remote = "filament_parent_key"
		}
		// tenantquery:allow db.TableSub: Alias the tenant-scoped rows before correlating, including for self-relations.
		return db.TableSub(rows, "filament_related").WhereColumn("filament_related."+remote, "=", modelTable[T]()+"."+read.local.Column), nil
	})
}

func (v *relatedValue) scalar() (*db.Query, error) {
	query, err := v.query()
	if err != nil {
		return nil, err
	}
	switch v.operation {
	case "count":
		return query.SelectRaw("count(*)"), nil
	case "exists":
		return query.SelectRaw("case when count(*) > 0 then 1 else 0 end"), nil
	case "pivot":
		if v.order != "" {
			query = query.OrderBy(v.order)
		}

		return query.Select(v.field.Column).Limit(1), nil
	case "":
		// Both directions order by the same representative of a list.
		if v.field.related.many {
			query = query.WhereNotNull(v.field.Column).OrderBy(v.field.Column)
		}

		return query.Select(v.field.Column).Limit(1), nil
	default:
		return query.Select(v.operation + "(" + v.field.Column + ")"), nil
	}
}
