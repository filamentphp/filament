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

// A morph_to interface has no columns of its own. Keep each model's native
// query, policy and persistence together when dispatching by stored type.
type relationshipPolicy interface {
	createsUsing() bool
	modifiesRecords() bool
	linkedModel() (*linkedModel, error)
}

type linkedModel struct {
	typeOf      reflect.Type
	name        string
	mutatesFill bool
	key         func(any) string
	find        func(*Context, any, any, bool) (any, error)
	read        func(*Context, any) error
	capture     func(*Context, *editSnapshot, string, any) error
	load        func(*Context, *Context, []Component, any) (any, error)
	write       func(*Context, *Context, []Component, any, map[string]any) (any, error)
}

func (p *ModelPersistence[T]) linkedModel() (*linkedModel, error) {
	if p.modifiesRecords() {
		return nil, errors.New("a singular relationship doesn't support ModifyQueryUsing() or ModifyRecordsUsing()")
	}
	if err := p.checkChild(); err != nil {
		return nil, err
	}
	policy := *p

	return &linkedModel{
		typeOf: reflect.TypeFor[T](), name: model.MorphName[T](), mutatesFill: policy.mutateFill != nil,
		key: func(record any) string { return persistenceKey(record.(*T)) },
		find: func(ctx *Context, _, key any, lock bool) (any, error) {
			// model.Related doesn't support morph_to and FindMorph can't apply a tenant scope.
			query, err := ctx.NewQuery[T]()
			if err != nil {
				return nil, err
			}
			if lock {
				query = query.LockForUpdate()
			}
			record, err := query.Find(ctx, key)

			return &record, err
		},
		read: func(ctx *Context, record any) error {
			return policy.authorizeRecord(recordContext(ctx, record.(*T)), PersistenceOperationRead)
		},
		capture: func(ctx *Context, snapshot *editSnapshot, path string, record any) error {
			return policy.captureRelated(ctx, snapshot, path, []T{*record.(*T)}, false)
		},
		load: func(ctx, source *Context, schema []Component, record any) (any, error) {
			local := policy
			local.schema, local.source = schema, source

			return local.load(local.scoped(ctx, record.(*T), 0), record.(*T))
		},
		write: func(ctx, source *Context, schema []Component, record any, values map[string]any) (any, error) {
			local := policy
			local.schema, local.source = schema, source
			existing, _ := record.(*T)

			return local.write(local.scoped(ctx, existing, 0), existing, NewFormState(values), createRecord[T])
		},
	}, nil
}

type linkedLayout struct {
	field   reflect.StructField
	columns []db.Field
	models  map[string]*linkedModel
	choice  *Prop[string]
}

func (l *linkedLayout) checkRead(ctx *Context, canRead func(*Context, string) (bool, error)) error {
	for _, field := range l.columns {
		allowed, err := canRead(ctx, field.Column)
		if err != nil {
			return err
		}
		if !allowed {
			return &db.NotFoundError{}
		}
	}

	return nil
}

func (l *linkedLayout) values(parent any) db.Values {
	values := db.Values{}
	record := reflect.Indirect(reflect.ValueOf(parent))
	if record.IsValid() {
		for _, field := range l.columns {
			if value := reflect.Indirect(field.Value(record)); value.IsValid() {
				values[field.Column] = value.Interface()
			}
		}
	}

	return values
}

func (l *linkedLayout) target(ctx *Context, name string) (*linkedModel, error) {
	target := l.models[name]
	if target == nil || len(l.columns) == 2 && !slices.ContainsFunc(db.From(ctx).Morphs(), func(registered any) bool {
		return reflect.TypeOf(registered) == target.typeOf || reflect.TypeOf(registered) == reflect.PointerTo(target.typeOf)
	}) {
		return nil, &db.NotFoundError{}
	}

	return target, nil
}

type linkedRow struct {
	model  *linkedModel
	record any
}

type linkedFill struct {
	index  int
	model  *linkedModel
	record any
}

func (l *linkedLayout) find[Parent any](ctx *Context, parent *Parent, lock bool, loaded map[relatedKey]any) (linkedRow, error) {
	values := l.values(parent)
	if len(values) != len(l.columns) {
		return linkedRow{}, nil
	}
	var name string
	if len(l.columns) == 2 {
		name = fmt.Sprint(values[l.columns[1].Column])
	}
	target, err := l.target(ctx, name)
	if err != nil {
		return linkedRow{}, err
	}
	// Layouts can share a query but not an authorization policy.
	key := relationshipKey(parent, db.ColumnName(l.field.Name), name)
	if record, ok := loaded[key]; ok {
		return linkedRow{target, record}, nil
	}
	record, err := target.find(ctx, parent, values[l.columns[0].Column], lock)
	if _, missing := errors.AsType[*db.NotFoundError](err); missing {
		record, err = nil, nil
	}
	if err == nil && loaded != nil {
		loaded[key] = record
	}

	return linkedRow{target, record}, err
}

func newLinkedRelationship[Parent, Related any](field reflect.StructField, options string, binding *relationshipBinding) *relationshipSetting {
	name := db.ColumnName(field.Name)
	link := &linkedLayout{field: field, models: map[string]*linkedModel{}, choice: binding.relatedModel}
	setting := &relationshipSetting{parent: reflect.TypeFor[Parent](), name: name, subject: NewSubject[Related](), link: link}
	setting.err = link.configure[Parent, Related](name, options, binding)
	if setting.err != nil {
		return setting
	}
	setting.subject.resolverType = reflect.TypeFor[Related]()
	setting.subject.resolve = func(ctx *Context) (any, error) {
		parent, err := ctx.Subject[Parent]()
		if err != nil || parent == nil {
			return nil, err
		}
		loaded, _ := ctx.Value(editFillKey{}).(map[relatedKey]any)
		row, err := link.find(ctx, parent, editing(ctx) != nil, loaded)
		if err != nil || row.record == nil {
			return nil, err
		}

		return row.record, row.model.read(ctx, row.record)
	}
	setting.capture = func(ctx *Context, snapshot *editSnapshot, path, relative string) error {
		parent, _ := ctx.subjectInstance().(*Parent)
		if parent == nil {
			return nil
		}
		row, err := link.find(ctx, parent, editing(ctx) != nil, snapshot.state.loaded)
		if err != nil {
			return err
		}
		if edit := editing(ctx); edit != nil {
			edit.related[relationshipKey(parent, name, relative)] = row
		}
		if row.record == nil {
			snapshot.Relationships[path] = []string{}

			return nil
		}

		return row.model.capture(ctx, snapshot, path, row.record)
	}
	setting.build = func(path string, schema []Component, _ [][]Component, _ []any, source *Context, _, condition bool, _ collectionGuards) any {
		return persistedRelation[Parent]{
			path:  path,
			check: func() error { return setting.err },
			load: func(ctx *Context, parent *Parent) (any, error) {
				loaded, _ := ctx.Value(editFillKey{}).(map[relatedKey]any)
				row, err := link.find(ctx, parent, editing(ctx) != nil, loaded)
				if err != nil || row.record == nil {
					return nil, err
				}

				return row.model.load(ctx, source, schema, row.record)
			},
			prepare: func(ctx *Context, parent *Parent, value any) (func() error, error) {
				if !condition {
					value = nil
				}

				return func() error { return link.save(ctx, parent, name, path, source, schema, value) }, nil
			},
		}
	}

	return setting
}

func (l *linkedLayout) configure[Parent, Related any](name, options string, binding *relationshipBinding) error {
	if err := binding.validate(); err != nil {
		return err
	}
	if !binding.hasPersistence {
		return errors.New("filament: a linked relationship requires explicit authorization with RelationshipPersistence and AuthorizeUsing")
	}
	columns := []string{name + "_id"}
	if binding.morph {
		if l.field.Type.Kind() != reflect.Interface || l.field.Type != reflect.TypeFor[Related]() {
			return errors.New("filament: a morph_to relationship requires its declared interface as Related")
		}
		columns = append(columns, name+"_type")
	} else {
		if l.field.Type != reflect.TypeFor[*Related]() {
			return errors.New("filament: a belongs_to relationship requires its declared model as Related")
		}
		for option := range strings.SplitSeq(options, ",") {
			if column, ok := strings.CutPrefix(option, "foreign_key="); ok {
				columns[0] = column
			}
		}
	}
	key, err := model.KeyField(reflect.TypeFor[Parent]())
	if err != nil {
		return err
	}
	for _, column := range columns {
		field, err := persistenceColumn[Parent](column)
		if err != nil {
			return err
		}
		if slices.Equal(field.Index, key.Index) || reflect.TypeFor[Parent]().FieldByIndex(field.Index).Type.Kind() != reflect.Pointer {
			return fmt.Errorf("filament: a linked layout needs a nullable %s column", column)
		}
		l.columns = append(l.columns, field)
	}
	for _, policy := range append([]relationshipPolicy{binding.persistence}, binding.others...) {
		if policy == nil || reflect.ValueOf(policy).IsNil() {
			return errors.New("its RelationshipPersistence is nil")
		}
		target, err := policy.linkedModel()
		if err != nil {
			return err
		}
		if !binding.morph {
			target.find = func(ctx *Context, parent, _ any, lock bool) (any, error) {
				query, _, err := scopedRelated[Related](ctx, parent.(*Parent), name)
				if err != nil {
					return nil, err
				}
				if lock {
					query = query.LockForUpdate()
				}
				record, err := query.First(ctx)

				return &record, err
			}
			l.models[""] = target
		} else {
			if !reflect.PointerTo(target.typeOf).Implements(l.field.Type) || target.name == "" || l.models[target.name] != nil {
				return fmt.Errorf("filament: invalid or duplicate persistence model %s for %s", target.typeOf, name)
			}
			l.models[target.name] = target
		}
	}
	if l.choice != nil {
		if choice, fixed := l.choice.Value(); fixed && l.models[choice] == nil {
			return errors.New("filament: RelationshipRelatedModel requires a configured persistence model")
		}
	}

	return nil
}

func (l *linkedLayout) save[Parent any](ctx *Context, parent *Parent, name, path string, source *Context, schema []Component, value any) error {
	// A custom writer can return stale attributes. Lock and compare the stored
	// link before deciding whether this is a create, update or unlink.
	query, err := ctx.NewQuery[Parent]()
	if err != nil {
		return err
	}
	key := model.Keys([]Parent{*parent})[0]
	stored, err := query.LockForUpdate().Find(ctx, key)
	if err != nil {
		return err
	}
	before := l.values(parent)
	if !reflect.DeepEqual(l.values(&stored), before) {
		return errEditStructure
	}
	row, err := l.find(ctx, parent, true, nil)
	if err != nil {
		return err
	}
	if edit := editing(ctx); edit != nil {
		checked, _ := edit.related[relationshipKey(parent, name, path)].(linkedRow)
		if !reflect.DeepEqual(checked.record, row.record) {
			return errEditStructure
		}
	}
	if row.record == nil && (value == nil || len(before) > 0) {
		// A scoped-out or dangling link is not an empty slot.
		return nil
	}
	if row.record != nil {
		if err := row.model.read(ctx, row.record); err != nil {
			return err
		}
	}
	updates := db.Values{}
	if value == nil {
		for _, field := range l.columns {
			updates[field.Column] = nil
		}
	} else {
		if row.record == nil {
			var choice string
			if len(l.columns) == 2 {
				if l.choice == nil {
					return nil
				}
				here := *source
				here.Context = ctx.Context
				choice, err = l.choice.Resolve(&here)
				if err != nil || choice == "" {
					return err
				}
			}
			row.model, err = l.target(ctx, choice)
			if err != nil {
				return err
			}
		}
		values, ok := value.(map[string]any)
		if !ok {
			return errors.New("filament: a singular relationship requires an object or nil")
		}
		saved, err := row.model.write(ctx, source, schema, row.record, values)
		if err != nil {
			return err
		}
		// A belongs_to owner key may itself be an editable attribute.
		if row.record == nil || len(l.columns) == 1 {
			model.Associate(&stored, saved, name)
			if linked := l.values(&stored); !reflect.DeepEqual(linked, before) {
				updates = linked
			}
		}
		row.record = saved
	}
	if len(updates) > 0 {
		// tenantquery:allow model.Update: Only the locked parent's link columns change; recheck both owners after hooks.
		if err := model.Update(ctx, parent, updates); err != nil {
			return err
		}
	}
	// Verify the persisted columns, not just what the model or its hooks returned.
	fresh, err := query.LockForUpdate().Find(ctx, key)
	if err != nil {
		return err
	}
	if value == nil {
		if len(l.values(&fresh)) != 0 {
			return errEditStructure
		}
		reflect.ValueOf(parent).Elem().FieldByIndex(l.field.Index).SetZero()

		return nil
	}
	linked, err := l.find(ctx, &fresh, true, nil)
	if err != nil {
		return err
	}
	if linked.record == nil || linked.model != row.model || linked.model.key(linked.record) != row.model.key(row.record) || !reflect.DeepEqual(l.values(&fresh), l.values(&stored)) {
		return persistenceNotFound[Parent]()
	}
	reflect.ValueOf(parent).Elem().FieldByIndex(l.field.Index).Set(reflect.ValueOf(linked.record))

	return nil
}
