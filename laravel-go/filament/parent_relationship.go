package filament

import (
	"context"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

type parentRelationship struct {
	name            string
	model           reflect.Type
	resource, child ResourceReader
	owner           func(*Context) (any, error)
	key             db.Field
	find            func(*Context, any, bool) (any, error)
	attach          func(context.Context, any, any) error
	read            *relatedRead
	member          func(context.Context, any, any, bool) error
	reauthorize     func(context.Context, any) error
	// pivot is set for a many-to-many relationship.
	pivot         *pivotLinks
	attachWith    func(context.Context, any, any, db.Values) error
	updateJoinRow func(context.Context, any, any, db.Values) error
	invalid       error
}

type pivotLinks struct {
	// join is the relationship's join model, or nil without one.
	join                        reflect.Type
	table                       string
	parentColumn, relatedColumn string
	// id is whether the join model has a key that identifies each link.
	id bool
	// find returns, by column, the links between the parent's local value and
	// a child key that the relationship holds, or only link, and with id, each
	// link's key as filament_link_key. Without link it returns at most two.
	find func(ctx context.Context, local, key any, link string, columns []string, lock bool) ([]map[string]any, error)
	// first returns, by the ID of each record in recordKeys, the columns of its
	// first link to the parent's local value that the relationship holds, by
	// link key when the join model has one.
	first func(ctx context.Context, local any, recordKeys []any, columns []string) (map[string]map[string]any, error)
}

type parentRun struct {
	source *Action
	key    any
}

// Relationship restricts an independent action to a native has_many or
// belongs_to_many field on a saved owner, resolved afresh for each request.
func (a *Action) Relationship[Parent any, V *Parent | func(*Context) (*Parent, error)](name string, owner V) *Action {
	if owner == nil || name == "" {
		panic("filament: Relationship requires a field and a saved owner or resolver")
	}
	a.WithoutRelationship()
	records := actionRecords[Parent]()
	parent := records.actionRelationship(name)
	setting := NewProp[*Parent](owner)
	parent.owner = func(ctx *Context) (any, error) {
		record, err := setting.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if record == nil {
			return nil, auth.DenyAsNotFound()
		}
		key, err := records.actionSubjectKey(recordContext(ctx, record))
		if err != nil {
			return nil, auth.DenyAsNotFound()
		}

		return key, nil
	}
	a.resourceAction.parent = parent

	return a
}

func (r *Resource[T]) actionRelationship(name string) *parentRelationship {
	return r.recordsForActions().actionRelationship(name)
}

func (r *modelRecords[T]) actionRelationship(name string) *parentRelationship {
	name = db.ColumnName(name)

	return &parentRelationship{
		name: name, model: r.resourceModel(), resource: r.host, key: r.key,
		find: func(ctx *Context, key any, lock bool) (any, error) {
			if err := r.authorizeViewAny(ctx); err != nil {
				return nil, err
			}
			if key == nil {
				if r.host == nil || r.host.pageRecordKey(ctx) == "" {
					return nil, auth.DenyAsNotFound()
				}
				query, err := r.query(ctx, nil)
				if err != nil {
					return nil, err
				}
				record, err := query.FromRoute(ctx.Request().WithContext(ctx), "record")
				if err != nil {
					return nil, err
				}
				if !lock {
					return &record, r.authorizeView(ctx, &record)
				}
				key = r.key.Value(reflect.ValueOf(record)).Interface()
			}
			record, err := r.findModel(ctx, key, lock)
			if err != nil {
				return nil, err
			}

			return &record, r.authorizeView(ctx, &record)
		},
		attach: func(ctx context.Context, parent, key any) error {
			// tenantquery:allow model.AttachMissingTo: The scoped parent is locked and the newly created child and link are checked before commit.
			_, err := model.AttachMissingTo(ctx, parent.(*T), name, key)

			return err
		},
		attachWith: func(ctx context.Context, parent, key any, values db.Values) error {
			// tenantquery:allow model.AttachWith: The scoped parent is locked and the newly created child and link are checked before commit.
			return model.AttachWith(ctx, parent.(*T), map[any]db.Values{key: values}, name)
		},
		updateJoinRow: func(ctx context.Context, parent, key any, values db.Values) error {
			// tenantquery:allow model.UpdateJoinRow: The scoped parent is locked and holds just this one link to the checked child.
			return model.UpdateJoinRow(ctx, parent.(*T), key, values, name)
		},
	}
}

// WithoutRelationship removes the parent restriction from an action definition.
func (a *Action) WithoutRelationship() *Action {
	if a.resourceAction == nil || a.isRegistered != nil || a.parentRun != nil || !a.resourceAction.usesParent() {
		panic("filament: configure Relationship on a create, edit or delete action definition")
	}
	a.resourceAction.parent = nil

	return a
}

// ForParent returns a copy for one direct run without changing the registered action or its placements.
func (a *Action) ForParent(key any) *Action {
	if a.resourceAction == nil || key == nil {
		panic("filament: ForParent requires a relationship and a parent key")
	}
	copy := a.snapshot()
	copy.resourceAction = new(*a.resourceAction)
	copy.parentRun = &parentRun{source: a.runSource(), key: key}

	return copy
}

func (a *Action) runSource() *Action {
	if a.parentRun != nil {
		return a.parentRun.source
	}

	return a
}

func (a *Action) runContext(ctx context.Context, template *Action) context.Context {
	if a.parentRun == nil {
		return ctx
	}

	return context.WithValue(ctx, template.resourceAction.parent, a.parentRun.key)
}

func (a *Action) parentRelationship() *parentRelationship {
	if a.resourceAction == nil {
		return nil
	}

	return a.resourceAction.parent
}

func (r *modelRecords[T]) bindParent(parent *parentRelationship) *parentRelationship {
	parent = new(*parent)
	parent.child = r.host
	read, err := NewRelationship[T](parent.name).resolve(parent.model, parent.key, false)
	if err != nil {
		if parent.owner != nil {
			panic(err)
		}
		// A resource's parent registration reports this when its panel starts.
		parent.invalid, parent.read = err, &relatedRead{}
		parent.member = func(context.Context, any, any, bool) error { return err }

		return parent
	}
	parent.read = read
	var scope func(*model.Builder[T]) *model.Builder[T]
	if read.scope != "" {
		method := reflect.ValueOf(new(T)).MethodByName(read.scope)
		if !method.IsValid() || method.Type() != reflect.TypeOf(scope) {
			panic(fmt.Sprintf("filament: invalid relationship scope %q", read.scope))
		}
		scope = method.Interface().(func(*model.Builder[T]) *model.Builder[T])
	}
	// Membership checks only the relationship and tenant ownership, so a resource's
	// query modifiers can't refuse a record the parent still holds.
	parent.member = func(ctx context.Context, local, key any, lock bool) error {
		ownership, err := scopedOwnership[T](ctx)
		if err != nil {
			return err
		}
		query := ownership.newQuery()
		column := read.remote.Column
		if read.linked {
			query = query.Join(read.pivot, read.pivotRelated, "=", r.key.Column)
			column = read.pivotParent
		}
		if scope != nil {
			query = query.Scope(scope)
		}
		// Keep both keys outside grouped alternatives. The join locks the matching pivot too.
		if lock {
			query = query.LockForUpdate()
		}
		_, err = query.WhereEq(column, local).Find(ctx, key)

		return err
	}
	if read.linked {
		parent.pivot = r.pivotLinks(read, scope)
	}

	return parent
}

func (r *modelRecords[T]) pivotLinks(read *relatedRead, scope func(*model.Builder[T]) *model.Builder[T]) *pivotLinks {
	parentColumn, relatedColumn := strings.TrimPrefix(read.pivotParent, read.pivot+"."), strings.TrimPrefix(read.pivotRelated, read.pivot+".")
	links := &pivotLinks{join: read.join, table: read.pivot, parentColumn: parentColumn, relatedColumn: relatedColumn}
	if read.join != nil {
		links.id = slices.ContainsFunc(db.Fields(read.join), func(field db.Field) bool { return field.Column == "id" })
	}
	links.find = func(ctx context.Context, local, key any, link string, columns []string, lock bool) ([]map[string]any, error) {
		query, err := r.query(ctx, key)
		if err != nil {
			return nil, err
		}
		ownership, err := scopedOwnership[T](ctx)
		if err != nil {
			return nil, err
		}
		related := modelTable[T]() + "." + r.key.Column
		query = ownership.scope(query).Join(read.pivot, read.pivotRelated, "=", related).WhereEq(read.pivotParent, local).WhereEq(related, key)
		if scope != nil {
			query = query.Scope(scope)
		}
		if link != "" {
			query = query.WhereEq(read.pivot+".id", link)
		}
		if lock {
			query = query.LockForUpdate()
		}
		// Scan only the requested links' columns, typed by the join model.
		var selected []string
		var scan []reflect.StructField
		if links.id {
			field, _ := read.join.FieldByName("ID")
			for _, candidate := range db.Fields(read.join) {
				if candidate.Column == "id" {
					field = read.join.FieldByIndex(candidate.Index)
				}
			}
			selected = append(selected, read.pivot+".id as filament_link_key")
			scan = append(scan, reflect.StructField{Name: "Link", Type: field.Type, Tag: `db:"filament_link_key"`})
		} else {
			selected = append(selected, read.pivotRelated+" as filament_related_key")
			scan = append(scan, reflect.StructField{Name: "Related", Type: reflect.TypeFor[any](), Tag: `db:"filament_related_key"`})
		}
		selected, scan = pivotColumnFields(read, columns, selected, scan)
		rows := reflect.New(reflect.SliceOf(reflect.StructOf(scan)))
		limited := query.Select(selected...)
		if link == "" {
			limited = limited.Limit(2)
		}
		if err := limited.GetInto(ctx, rows.Interface()); err != nil {
			return nil, err
		}
		found := make([]map[string]any, rows.Elem().Len())
		for index := range found {
			row := rows.Elem().Index(index)
			found[index] = map[string]any{}
			if links.id {
				found[index]["filament_link_key"] = row.Field(0).Interface()
			}
			for position, column := range columns {
				found[index][column] = displayValue(row.Field(position + 1))
			}
		}

		return found, nil
	}
	links.first = func(ctx context.Context, local any, recordKeys []any, columns []string) (map[string]map[string]any, error) {
		ownership, err := scopedOwnership[T](ctx)
		if err != nil {
			return nil, err
		}
		// The records are already scoped. This only reads their links to the parent, through the relationship.
		related := modelTable[T]() + "." + r.key.Column
		query := ownership.newQuery().Join(read.pivot, read.pivotRelated, "=", related).WhereEq(read.pivotParent, local).WhereIn(related, recordKeys)
		if scope != nil {
			query = query.Scope(scope)
		}
		if links.id {
			query = query.OrderBy(read.pivot + ".id")
		}
		key := reflect.TypeFor[T]().FieldByIndex(r.key.Index).Type
		selected, scan := pivotColumnFields(read, columns, []string{read.pivotRelated + " as filament_record_key"}, []reflect.StructField{{Name: "Record", Type: key, Tag: `db:"filament_record_key"`}})
		rows := reflect.New(reflect.SliceOf(reflect.StructOf(scan)))
		if err := query.Select(selected...).GetInto(ctx, rows.Interface()); err != nil {
			return nil, err
		}
		values := map[string]map[string]any{}
		for index := range rows.Elem().Len() {
			row := rows.Elem().Index(index)
			id, err := keys.Model(row.Field(0).Interface())
			if err != nil {
				return nil, err
			}
			if _, seen := values[id]; seen {
				continue
			}
			values[id] = map[string]any{}
			for position, column := range columns {
				values[id][column] = displayValue(row.Field(position + 1))
			}
		}

		return values, nil
	}

	return links
}

// pivotColumnFields adds each link column to a selection, typed by the join model.
func pivotColumnFields(read *relatedRead, columns, selected []string, scan []reflect.StructField) ([]string, []reflect.StructField) {
	for index, column := range columns {
		field := NewAttribute(column).fieldType(reflect.New(read.join).Interface())
		if field.Kind() != reflect.Pointer {
			field = reflect.PointerTo(field)
		}
		alias := fmt.Sprintf("filament_pivot_%d", index)
		selected = append(selected, read.pivot+"."+column+" as "+alias)
		scan = append(scan, reflect.StructField{Name: fmt.Sprintf("Column%d", index), Type: field, Tag: reflect.StructTag(fmt.Sprintf("db:%q", alias))})
	}

	return selected, scan
}

// pivotLink returns, by column, the one link to the parent that a related
// record action changes, or nil when the record has several and the row
// didn't identify one.
func (p *parentRelationship) pivotLink(ctx context.Context, owner, record any, columns []string, lock bool) (map[string]any, error) {
	key := p.childKey(record)
	rows, err := p.pivot.find(ctx, p.local(owner), key, rowLinkOf(ctx, key), columns, lock)
	if err != nil {
		return nil, err
	}
	switch len(rows) {
	case 0:
		return nil, auth.DenyAsNotFound()
	case 1:
		return rows[0], nil
	}

	return nil, nil
}

// savePivot writes values on the link between owner and record. A create
// attaches the record, unless a custom write already did.
func (p *parentRelationship) savePivot(ctx *Context, owner, record any, values db.Values, create bool) error {
	key := p.childKey(record)
	if create {
		rows, err := p.pivot.find(ctx, p.local(owner), key, "", nil, true)
		if err != nil {
			return err
		}
		if len(rows) == 0 {
			return p.attachWith(ctx, owner, key, values)
		}
	}
	if len(values) == 0 {
		return nil
	}
	link, err := p.pivotLink(ctx, owner, record, nil, true)
	if err != nil {
		return err
	}
	// Never update every link between the same records.
	if link == nil {
		return ErrActionFailed
	}
	if !p.pivot.id {
		return p.updateJoinRow(ctx, owner, key, values)
	}
	if slices.ContainsFunc(db.Fields(p.pivot.join), func(field db.Field) bool { return field.Column == "updated_at" }) && values["updated_at"] == nil {
		values = maps.Clone(values)
		values["updated_at"] = time.Now()
	}
	// tenantquery:allow db.Table: The link's key comes from the scoped, locked relationship query.
	_, err = db.Table(p.pivot.table).WhereEq("id", link["filament_link_key"]).Update(ctx, values)

	return err
}

type rowLink struct{ model, link string }

// rowLinkOf returns the key of the link that a table row listing each link
// separately identified for the related record key, or "".
func rowLinkOf(ctx context.Context, key any) string {
	identity, err := keys.Model(key)
	if err != nil {
		return ""
	}
	for memo := memoOf(ctx); memo != nil; memo = memoOf(memo.owner) {
		if memo.rowLink != nil {
			if memo.rowLink.model == identity {
				return memo.rowLink.link
			}

			return ""
		}
		if memo.owner == nil {
			break
		}
	}

	return ""
}

func (p *parentRelationship) resolve(ctx context.Context, lock bool) (any, error) {
	if p.invalid != nil {
		return nil, p.invalid
	}
	here := newContext(ctx, nil)
	key := ctx.Value(p)
	if p.owner != nil {
		var err error
		// Keep authorization and writes on the same owner, but re-query it for each check.
		key, err = fields.Remember(here, p, func() (any, error) { return p.owner(here) })
		if err != nil {
			return nil, err
		}
	} else if panel := approvalPanel(ctx); panel != nil && (panel.resources[p.resource.resourceSlug()] != p.resource || panel.resources[p.child.resourceSlug()] != p.child) {
		return nil, auth.DenyAsNotFound()
	} else if key == nil && p.child.parentRegistration() != nil && hasCurrentParent(ctx, p.child) {
		// A nested page or API route names the parent, which the child resource verifies through every ancestor.
		record, err := p.child.verifiedParent(ctx)
		if err != nil {
			return nil, err
		}
		key = p.key.Value(reflect.ValueOf(record).Elem()).Interface()
	}
	parent, err := p.find(here, key, lock)
	if err != nil {
		return nil, err
	}
	if p.local(parent) == nil {
		return nil, auth.DenyAsNotFound()
	}

	return parent, nil
}

func (p *parentRelationship) local(parent any) any {
	return displayValue(p.read.local.Value(reflect.ValueOf(parent).Elem()))
}

func (p *parentRelationship) childKey(record any) any {
	return p.read.key.Value(reflect.ValueOf(record).Elem()).Interface()
}

func (p *parentRelationship) bindScope(ctx *Context, parent any) {
	ctx.subject.parent = &subjectScope{subjectType: p.model, instance: parent}
}

// assign sets a new has_many child's foreign key to the parent's, whatever
// the submitted data named, and returns the parent to link a belongs_to_many
// child to after insertion.
func (p *parentRelationship) assign(ctx context.Context, record any) (any, error) {
	parent, err := p.resolve(ctx, true)
	if err != nil || p.read.linked {
		return parent, err
	}
	target := p.read.remote.Value(reflect.ValueOf(record).Elem())
	value := p.read.local.Value(reflect.ValueOf(parent).Elem())
	if target.Kind() == reflect.Pointer && value.Type().ConvertibleTo(target.Type().Elem()) {
		target.Set(reflect.New(target.Type().Elem()))
		target = target.Elem()
	}
	if !value.Type().ConvertibleTo(target.Type()) {
		return nil, fmt.Errorf("filament: cannot assign the %s key to %s.%s", p.model, p.read.model, p.read.remote.Column)
	}
	target.Set(value.Convert(target.Type()))

	return parent, nil
}

func (p *parentRelationship) check(ctx context.Context, record any, lock bool) error {
	_, err := p.checkedOwner(ctx, record, lock)

	return err
}

func (p *parentRelationship) checkedOwner(ctx context.Context, record any, lock bool) (any, error) {
	parent, err := p.resolve(ctx, lock)
	if err != nil || record == nil {
		return parent, err
	}

	return parent, p.member(ctx, p.local(parent), p.childKey(record), lock)
}

func (p *parentRelationship) identity(ctx context.Context) (string, error) {
	parent, err := p.resolve(ctx, false)
	if err != nil {
		return "", err
	}
	key, err := keys.Identity(p.key.Value(reflect.ValueOf(parent).Elem()).Interface())
	if err != nil {
		return "", err
	}
	var slug string
	if p.owner == nil {
		slug = p.resource.resourceSlug()
	}

	return subjects.Digest(ctx, "parent", slug, p.model.PkgPath(), p.model.Name(), key, p.name)
}
