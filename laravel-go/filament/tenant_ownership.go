package filament

import (
	"cmp"
	"context"
	"fmt"
	"net/http"
	"reflect"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

type tenantOwnership[T any] struct {
	tenant     *identifiedTenant
	name, kind string
	options    map[string]string
}

// NewQuery starts a model query, filtering by the verified tenant when the
// panel scopes T. Group alternatives with WhereGroup so they retain the filter.
func (c *Context) NewQuery[T any]() (*model.Builder[T], error) {
	ownership, err := scopedOwnership[T](c.Context)
	if err != nil {
		return nil, err
	}

	return ownership.newQuery(), nil
}

// TenantScope restricts a relationship query to the verified tenant when the panel scopes T.
func (c *Context) TenantScope[T any]() (func(*model.Builder[T]) *model.Builder[T], error) {
	ownership, err := scopedOwnership[T](c.Context)
	if err != nil {
		return nil, err
	}

	return ownership.scope, nil
}

// AssociateWithTenant sets a scoped model's belongs_to or morph_to relationship
// in its Creating hook. Without a verified tenant or model scope it does nothing.
func AssociateWithTenant[T any](ctx context.Context, record *T) error {
	ownership, err := scopedOwnership[T](ctx)
	if err != nil || ownership == nil {
		return err
	}
	if ownership.kind != "belongs_to" && ownership.kind != "morph_to" {
		return fmt.Errorf("filament: AssociateWithTenant requires a belongs_to or morph_to relationship on %s, got %q", reflect.TypeFor[T](), ownership.name)
	}

	return ownership.associate(ctx, record)
}

func scopedRelated[T, Parent any](ctx context.Context, parent *Parent, relationship string) (*model.Builder[T], bool, error) {
	ownership, err := scopedOwnership[T](ctx)
	if err != nil {
		return nil, false, err
	}

	// tenantquery:allow model.Related: Apply tenant ownership to the native parent constraint before any relationship filters.
	return ownership.scope(model.Related[T](parent, relationship)), ownership != nil, nil
}

func scopedOwnership[T any](ctx context.Context) (*tenantOwnership[T], error) {
	if ctx == nil {
		return nil, nil
	}
	tenant, _ := ctx.Value(tenantKey{}).(*identifiedTenant)
	if tenant == nil {
		return nil, nil
	}
	if _, scoped := tenant.panel.tenancy.scopedModels[reflect.TypeFor[T]()]; !scoped {
		return nil, nil
	}

	return ownershipFor[T](tenant, "")
}

func ownershipFor[T any](tenant *identifiedTenant, override string) (*tenantOwnership[T], error) {
	record := reflect.TypeFor[T]()
	settings := &tenant.panel.tenancy
	target := settings.model
	name := cmp.Or(override, settings.scopedModels[record], settings.relationship, db.ColumnName(target.Name()))
	ownership := &tenantOwnership[T]{tenant: tenant, name: name}
	if record == target {
		return ownership, nil
	}
	for field := range record.Fields() {
		if db.ColumnName(field.Name) != name {
			continue
		}
		kind, options, _ := strings.Cut(field.Tag.Get("model"), ",")
		related := field.Type
		if related.Kind() == reflect.Pointer || related.Kind() == reflect.Slice {
			related = related.Elem()
		}
		// A many-to-many element can embed the tenant alongside its join row.
		if field.Type.Kind() == reflect.Slice && related.Kind() == reflect.Struct && related.NumField() == 2 {
			for index := range 2 {
				embedded, join := related.Field(index), related.Field(1-index)
				if embedded.Anonymous && embedded.IsExported() && join.Type.Kind() == reflect.Struct && join.Tag.Get("model") == "join" {
					related = embedded.Type

					break
				}
			}
		}
		if kind == "morph_to" {
			if !reflect.PointerTo(target).Implements(related) {
				break
			}
		} else if kind == "" || related != target {
			break
		}
		ownership.kind = kind
		ownership.options = map[string]string{}
		for option := range strings.SplitSeq(options, ",") {
			key, value, _ := strings.Cut(option, "=")
			ownership.options[key] = value
		}

		return ownership, nil
	}

	return nil, fmt.Errorf("filament: the %s relationship on %s must refer to %s", name, record, target)
}

func (o *tenantOwnership[T]) newQuery() *model.Builder[T] {
	// tenantquery:allow model.Query: Apply the resolved ownership here, leaving shared models unfiltered.
	return o.scope(model.Query[T]())
}

func (o *tenantOwnership[T]) scope(query *model.Builder[T]) *model.Builder[T] {
	if o == nil {
		return query
	}
	switch o.kind {
	case "":
		return query.WhereEq(o.tenant.column, o.tenant.key)
	case "belongs_to", "morph_to":
		return query.WhereBelongsTo(o.tenant.record, o.name)
	default:
		// tenantquery:allow model.WhereRelationEq: Match the verified tenant's key in the ownership relationship.
		return query.WhereRelationEq(o.name, o.tenant.column, o.tenant.key)
	}
}

func (o *tenantOwnership[T]) check(ctx context.Context, record *T, lock bool) error {
	if o == nil || record == nil {
		return nil
	}
	query := o.newQuery()
	if lock {
		query = query.LockForUpdate()
	}
	_, err := query.Find(ctx, model.Keys([]T{*record})[0])

	return err
}

func (o *tenantOwnership[T]) ownsColumn(column string) bool {
	if o == nil {
		return false
	}
	switch o.kind {
	case "belongs_to":
		return column == cmp.Or(o.options["foreign_key"], o.name+"_id")
	case "morph_to":
		return column == o.name+"_id" || column == o.name+"_type"
	}

	return false
}

func (o *tenantOwnership[T]) associate(ctx context.Context, record *T) error {
	switch o.kind {
	case "":
		return web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.http.404"))
	case "belongs_to", "morph_to":
		model.Associate(record, o.tenant.record, o.name)
	}

	return nil
}

// linksAfterInsert reports whether attach links a new record to the tenant.
func (o *tenantOwnership[T]) linksAfterInsert() bool {
	switch o.kind {
	case "belongs_to_many", "morph_to_many", "morphed_by_many", "has_one", "has_many", "morph_one", "morph_many":
		return true
	}

	return false
}

// ownedValues returns the columns of record that associate set.
func (o *tenantOwnership[T]) ownedValues(record *T) db.Values {
	values := db.Values{}
	for _, field := range db.Fields(reflect.TypeFor[T]()) {
		if o.ownsColumn(field.Column) {
			values[field.Column] = field.Value(reflect.ValueOf(record).Elem()).Interface()
		}
	}

	return values
}

func (o *tenantOwnership[T]) attach(ctx context.Context, record *T) error {
	switch o.kind {
	case "belongs_to_many", "morph_to_many", "morphed_by_many":
		// tenantquery:allow model.AttachTo: The new record needs this link to the verified tenant before ownership can be checked.
		return model.AttachTo(ctx, record, o.name, o.tenant.key)
	case "has_one", "has_many", "morph_one", "morph_many":
		key := model.Keys([]T{*record})[0]
		if local := o.options["local_key"]; local != "" {
			field, err := persistenceColumn[T](local)
			if err != nil {
				return err
			}
			key = field.Value(reflect.ValueOf(record).Elem()).Interface()
		}
		if name := o.options["name"]; name != "" {
			return o.tenant.update(ctx, db.Values{name + "_id": key, name + "_type": model.MorphName[T]()})
		}
		foreign := cmp.Or(o.options["foreign_key"], db.ColumnName(reflect.TypeFor[T]().Name())+"_id")

		return o.tenant.update(ctx, db.Values{foreign: key})
	}

	return nil
}
