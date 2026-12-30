package filament

import (
	"context"
	"fmt"
	"reflect"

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
		panic(err)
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
	parent.member = func(ctx context.Context, local, key any, lock bool) error {
		query, err := r.query(ctx, key)
		if err != nil {
			return err
		}
		ownership, err := scopedOwnership[T](ctx)
		if err != nil {
			return err
		}
		query = ownership.scope(query)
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

	return parent
}

func (p *parentRelationship) resolve(ctx context.Context, lock bool) (any, error) {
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
