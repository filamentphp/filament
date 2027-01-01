package filament

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/history"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

// PersistenceOperation identifies record access checked by a persistence authorizer.
// Filament emits only the four operations below, not application-defined abilities.
type PersistenceOperation string

const (
	// PersistenceOperationRead loads a record into state or callback context.
	PersistenceOperationRead PersistenceOperation = "read"
	// PersistenceOperationCreate creates a new record.
	PersistenceOperationCreate PersistenceOperation = "create"
	// PersistenceOperationUpdate updates an existing record.
	PersistenceOperationUpdate PersistenceOperation = "update"
	// PersistenceOperationDelete removes an owned related record.
	PersistenceOperationDelete PersistenceOperation = "delete"
)

// ModelPersistence supplies an opt-in model policy. The schema declares the fields
// and relationships to load and write. Each Form owns its own root.
type ModelPersistence[T any] struct {
	authorize     func(*Context, PersistenceOperation) error
	generation    func(*Context, *T) (any, error)
	attributes    []persistenceAttribute
	associations  []persistedAssociation
	related       []persistedRelation[T]
	create        func(*Context, *T, db.Values) error
	update        func(*Context, *T) error
	editResource  *modelRecords[T]
	save          func(*Context) (*T, error)
	beforeCommit  func(*Context, *T) error
	afterSave     func(*Context) error
	afterCreate   func(*Context, map[string]any, *T) error
	afterUpdate   func(*Context, map[string]any, *T) error
	afterDelete   func(*Context, *T) error
	mutateFill    func(*Context, map[string]any) (map[string]any, error)
	mutateCreate  func(*Context, map[string]any) (map[string]any, error)
	mutateSave    func(*Context, map[string]any) (map[string]any, error)
	modifyQuery   func(*Context, *model.Builder[T]) *model.Builder[T]
	modifyRecords func(*Context, []T) ([]T, error)
	// replicate saves a prepared copy of the subject instead of updating it.
	replicate     func(ctx *Context, source, record *T, attributes db.Values) error
	prepareCreate func(*Context, *T, db.Values) error
	schema        []Component
	loaded        *FormState
	itemSchemas   [][]Component
	itemSelectors []any
	deleting      bool
	deletedState  *FormState
	source        *Context
	collection    bool
	reconstruct   bool
	root          bool
	orderColumn   string
	position      int
}

// NewModelPersistence configures persistence for a root or related model.
// Roots and linked records require explicit AuthorizeUsing rules. Owned relationships inherit
// the form's authorization and may add their own checks.
func NewModelPersistence[T any]() *ModelPersistence[T] {
	return &ModelPersistence[T]{}
}

// AuthorizeUsing authorizes each operation with its existing Record, if any.
// For related models, ParentSubject supplies the immediate owner. The callback
// may run more than once and must not write data.
func (p *ModelPersistence[T]) AuthorizeUsing(authorize func(ctx *Context, operation PersistenceOperation) error) *ModelPersistence[T] {
	p.authorize = authorize

	return p
}

// GenerationUsing identifies a record's lifetime when a primary key can be
// reused. Return a different value on replacement or restoration, not on edits.
func (p *ModelPersistence[T]) GenerationUsing[V ~string | ~int | ~int8 | ~int16 | ~int32 | ~int64 | ~uint | ~uint8 | ~uint16 | ~uint32 | ~uint64](generation func(ctx *Context, record *T) (V, error)) *ModelPersistence[T] {
	p.generation = func(ctx *Context, record *T) (any, error) { return generation(ctx, record) }

	return p
}

// Value supplies a server-controlled column value without exposing it in
// state. It takes a fixed value, a func(*Context) (V, error) for any V or an
// [Expression], which the server evaluates against the submitted state when
// saving, and replaces a mapped value of the same column, if any.
// Repeated calls for the same column replace the previous value or callback.
func (p *ModelPersistence[T]) Value(column string, value any) *ModelPersistence[T] {
	// Unlike a field setting, the column's type isn't known at compile time.
	if callback := reflect.ValueOf(value); callback.Kind() == reflect.Func {
		signature := callback.Type()
		if callback.IsNil() || signature.NumIn() != 1 || signature.In(0) != reflect.TypeFor[*Context]() ||
			signature.NumOut() != 2 || signature.Out(1) != reflect.TypeFor[error]() {
			panic(fmt.Sprintf("filament: Value for %q requires a non-nil func(*filament.Context) (V, error)", column))
		}

		value = func(ctx *Context) (any, error) {
			results := callback.Call([]reflect.Value{reflect.ValueOf(ctx)})
			err, _ := results[1].Interface().(error)

			return results[0].Interface(), err
		}
	}

	for index, attribute := range p.attributes {
		if attribute.path == "" && attribute.column == column {
			p.attributes = slices.Clone(p.attributes)
			p.attributes[index].value = value

			return p
		}
	}
	p.attributes = append(p.attributes, persistenceAttribute{column: column, value: value})

	return p
}

func prepareRelatedSave[T, R any](path, relationship string, mapping *ModelPersistence[R], many bool, save func(*Context, *T, any, []R) error) func(*Context, *T, any) (func() error, error) {
	return func(ctx *Context, parent *T, value any) (func() error, error) {
		// A custom writer or sibling may have changed membership since the
		// comparison. Never delete a row that wasn't in the checked set.
		var rows editRows[R]
		var checked bool
		if edit := editing(ctx); edit != nil {
			rows, checked = edit.related[relationshipKey(parent, relationship, path)].(editRows[R])
		}
		if !checked {
			var err error
			rows.members, err = mapping.loadedRecords(ctx, parent, relationship, many)
			if err != nil {
				return nil, err
			}
			if editing(ctx) != nil && len(rows.members) > 0 {
				// A dynamic schema or transform introduced a mapping that was
				// missing from the checked shape. Never replace unseen rows.
				return nil, errEditStructure
			}
		}

		return func() error { return save(ctx, parent, value, rows.members) }, nil
	}
}

func removeChildren[T, R any](path, relationship string, mapping *ModelPersistence[R]) func(*Context, *T) error {
	return func(ctx *Context, parent *T) error {
		var rows editRows[R]
		var checked bool
		if edit := editing(ctx); edit != nil {
			rows, checked = edit.related[relationshipKey(parent, relationship, path)].(editRows[R])
		}
		if !checked {
			// Deleting the parent ignores ordinary relationship filters but not tenant ownership.
			query, _, err := scopedRelated[R](ctx, parent, relationship)
			if err != nil {
				return err
			}
			rows.children, err = query.LockForUpdate().Get(ctx)
			if err != nil {
				return err
			}
		}
		for index := range rows.children {
			record := &rows.children[index]
			if err := mapping.delete(mapping.scoped(ctx, record, index), record, nil); err != nil {
				return err
			}
		}

		return nil
	}
}

func checkRelated[T, R any](ctx *Context, parent *T, relationship string, saved *R) error {
	// A save can move the record out of a repeater's filter, but not out of its parent or tenant.
	query, _, err := scopedRelated[R](ctx, parent, relationship)
	if err != nil {
		return err
	}
	_, err = query.Find(ctx, model.Keys([]R{*saved})[0])

	return err
}

func hasOne[T, R any](path, relationship string, mapping *ModelPersistence[R], condition bool) persistedRelation[T] {
	return persistedRelation[T]{
		path:    path,
		capture: captureDeletion[T](path, relationship, mapping),
		check: func() error {
			if err := ownedRelationship[T, R](relationship, false); err != nil {
				return err
			}

			return mapping.checkChild()
		},
		load: func(ctx *Context, parent *T) (any, error) {
			records, err := mapping.fillRelated(ctx, parent, relationship, "")
			if err != nil || len(records) == 0 {
				return nil, err
			}

			return mapping.load(mapping.scoped(ctx, &records[0], 0), &records[0])
		},
		prepare: prepareRelatedSave(path, relationship, mapping, false, func(ctx *Context, parent *T, value any, records []R) error {
			var record *R
			if len(records) > 0 {
				record = &records[0]
			}
			if value == nil || !condition {
				if record != nil {
					return mapping.delete(mapping.scoped(ctx, record, 0), record, nil)
				}

				return nil
			}
			values, ok := value.(map[string]any)
			if !ok {
				return errors.New("filament: a singular relationship requires an object or nil")
			}
			saved, err := mapping.write(mapping.scoped(ctx, record, 0), record, NewFormState(values), func(ctx *Context, record *R, _ db.Values) error {
				// tenantquery:allow model.CreateRelated: Bind the new child to the authorized parent, then verify both owners.
				return model.CreateRelated(ctx, parent, record, relationship)
			})
			if err != nil {
				return err
			}

			return checkRelated(ctx, parent, relationship, saved)
		}),
		remove: removeChildren[T](path, relationship, mapping),
	}
}

func hasMany[T, R any](path, relationship string, mapping *ModelPersistence[R], guards collectionGuards) persistedRelation[T] {
	return persistedRelation[T]{
		path:    path,
		capture: captureDeletion[T](path, relationship, mapping),
		check: func() error {
			if err := ownedRelationship[T, R](relationship, true); err != nil {
				return err
			}

			return mapping.checkChild()
		},
		load: func(ctx *Context, parent *T) (any, error) {
			records, err := mapping.fillRelated(ctx, parent, relationship, mapping.source.where.path)
			if err != nil {
				return nil, err
			}
			values := make([]any, 0, len(records))
			for index := range records {
				attributes, err := mapping.load(mapping.scoped(ctx, &records[index], index), &records[index])
				if err != nil {
					return nil, err
				}
				attributes["_record"] = model.Keys(records[index : index+1])[0]
				values = append(values, attributes)
			}

			return values, nil
		},
		prepare: prepareRelatedSave(path, relationship, mapping, true, func(ctx *Context, parent *T, value any, records []R) error {
			items, ok := value.([]any)
			if !ok {
				return errors.New("filament: a collection relationship requires a list")
			}
			// Only the records this mapping loads can be updated or deleted, so a forged `_record` can't reach one that
			// ModifyRecordsUsing hides, and two components can split a relationship.
			loaded := make(map[string]*R, len(records))
			for index := range records {
				loaded[persistenceKey(&records[index])] = &records[index]
			}
			// A submission can't drop or reorder saved items past the collection's settings, as its own methods can't.
			var canDelete func(*Context) error
			if guards.canDeleteItem != nil {
				canDelete = func(itemContext *Context) error {
					if allowed, err := guards.canDeleteItem(itemContext); !allowed || err != nil {
						return cmp.Or(err, wire.InvalidArguments(mapping.source.where.path, localization.Get(itemContext, "filament-forms::validation.cannot_delete")))
					}

					return nil
				}
			}
			if guards.canReorderItems != nil && mapping.orderColumn != "" {
				allowed, err := guards.canReorderItems(mapping.source)
				if err != nil {
					return err
				}
				if !allowed {
					var submitted []string
					for _, item := range items {
						values, _ := item.(map[string]any)
						if selector, err := persistenceSelector[R](ctx, values["_record"]); values["_record"] != nil && err == nil && loaded[selectorKey(selector)] != nil {
							submitted = append(submitted, selectorKey(selector))
						}
					}
					var saved []string
					for index := range records {
						if key := persistenceKey(&records[index]); slices.Contains(submitted, key) {
							saved = append(saved, key)
						}
					}
					if !slices.Equal(submitted, saved) {
						return wire.InvalidArguments(mapping.source.where.path, localization.Get(ctx, "filament-forms::validation.cannot_reorder"))
					}
				}
			}
			retained := map[string]bool{}
			consumed := map[int]bool{}
			for index, item := range items {
				values, ok := item.(map[string]any)
				if !ok {
					return errors.New("filament: a related item requires an object")
				}
				values = maps.Clone(values)
				selected := values["_record"]
				delete(values, "_record")
				var record *R
				if selected != nil {
					selector, err := persistenceSelector[R](ctx, selected)
					if err != nil {
						return err
					}
					key := selectorKey(selector)
					record = loaded[key]
					if record == nil {
						return persistenceNotFound[R]()
					}
					if retained[key] {
						return wire.InvalidArguments("_record", localization.Get(ctx, "filament-forms::validation.duplicate_record"))
					}
					retained[key] = true
					// Adopted additions participate in validation and ordering,
					// but this editor never requested an update to those rows.
					if edit := editing(ctx); edit != nil && edit.adopted[editItem(mapping.source.where.path, key)] {
						continue
					}
				}
				local := *mapping
				local.position = index + 1
				if local.itemSchemas != nil {
					matched := -1
					for sourceIndex, selector := range local.itemSelectors {
						if !consumed[sourceIndex] && sameSelector(selected, selector) {
							matched = sourceIndex
							break
						}
					}
					if matched >= 0 {
						consumed[matched] = true
						local.schema = local.itemSchemas[matched]
					} else {
						local.reconstruct = true
					}
				}
				saved, err := local.write(local.scoped(ctx, record, index), record, NewFormState(values), func(ctx *Context, record *R, _ db.Values) error {
					// tenantquery:allow model.CreateRelated: The authorized parent supplies the foreign key; checkRelated verifies tenant and parent.
					return model.CreateRelated(ctx, parent, record, relationship)
				})
				if err != nil {
					return err
				}
				if err := checkRelated(ctx, parent, relationship, saved); err != nil {
					return err
				}
				retained[persistenceKey(saved)] = true
			}
			for index := range records {
				if !retained[persistenceKey(&records[index])] {
					if err := mapping.delete(mapping.scoped(ctx, &records[index], index), &records[index], canDelete); err != nil {
						return err
					}
				}
			}

			return nil
		}),
		remove: removeChildren[T](path, relationship, mapping),
	}
}

// SaveUsing replaces this model's native write while retaining authorization,
// the transaction and related writes. The callback must return the saved
// model and maintain its owning relationship when creating it.
func (p *ModelPersistence[T]) SaveUsing[V any](save func(ctx *Context, input V) (*T, error)) *ModelPersistence[T] {
	p.save = func(ctx *Context) (*T, error) {
		var input V
		if err := ctx.State.decode(&input); err != nil {
			return nil, fmt.Errorf("filament: the persistence input doesn't fit its handler: %w", err)
		}

		return save(ctx, input)
	}

	return p
}

// CreateUsing replaces the insert of a new root record, retaining
// authorization, the transaction, the tenant ownership check, AfterCreate and
// related writes. record and attributes both hold the mapped attributes, Value
// assignments and owning belongs_to or morph_to tenant columns, so an insert
// can leave the other columns to their database defaults. The callback fills
// record with the created row. A record of another tenant fails the save.
// SaveUsing takes precedence. Related mappings, and panels that link records
// to their tenant after insertion, such as through belongs_to_many, cannot use
// this hook.
func (p *ModelPersistence[T]) CreateUsing(create func(ctx *Context, record *T, attributes db.Values) error) *ModelPersistence[T] {
	p.create = create

	return p
}

// AfterSave runs after a root transaction commits with its saved Record
// available. Use it for a server-session or edit-route continuation. An error
// here cannot roll back committed data. Related mappings cannot use this hook.
func (p *ModelPersistence[T]) AfterSave(callback func(ctx *Context) error) *ModelPersistence[T] {
	p.afterSave = callback

	return p
}

// AfterCreate runs inside the save transaction with the data written and the
// created record. Returning an error rolls back the whole save.
func (p *ModelPersistence[T]) AfterCreate(callback func(ctx *Context, data map[string]any, record *T) error) *ModelPersistence[T] {
	p.afterCreate = callback

	return p
}

// AfterUpdate runs inside the save transaction after an update, as
// [ModelPersistence.AfterCreate] does.
func (p *ModelPersistence[T]) AfterUpdate(callback func(ctx *Context, data map[string]any, record *T) error) *ModelPersistence[T] {
	p.afterUpdate = callback

	return p
}

// AfterDelete runs inside the save transaction with the deleted record.
func (p *ModelPersistence[T]) AfterDelete(callback func(ctx *Context, record *T) error) *ModelPersistence[T] {
	p.afterDelete = callback

	return p
}

// MutateDataBeforeFillUsing receives a loaded record's data and returns what
// fills the form.
func (p *ModelPersistence[T]) MutateDataBeforeFillUsing(mutate func(ctx *Context, data map[string]any) (map[string]any, error)) *ModelPersistence[T] {
	p.mutateFill = mutate

	return p
}

// MutateDataBeforeCreateUsing receives a new record's submitted data, after
// authorization, and returns what to write or pass to SaveUsing.
func (p *ModelPersistence[T]) MutateDataBeforeCreateUsing(mutate func(ctx *Context, data map[string]any) (map[string]any, error)) *ModelPersistence[T] {
	p.mutateCreate = mutate

	return p
}

// MutateDataBeforeSaveUsing receives an existing record's submitted data, as
// [ModelPersistence.MutateDataBeforeCreateUsing] does.
func (p *ModelPersistence[T]) MutateDataBeforeSaveUsing(mutate func(ctx *Context, data map[string]any) (map[string]any, error)) *ModelPersistence[T] {
	p.mutateSave = mutate

	return p
}

// ModifyQueryUsing edits the relationship query that loads, selects and
// removes this model's records, such as to scope it. A record written through
// the relationship is still checked against the unmodified relationship.
func (p *ModelPersistence[T]) ModifyQueryUsing(modify func(ctx *Context, query *model.Builder[T]) *model.Builder[T]) *ModelPersistence[T] {
	p.modifyQuery = modify

	return p
}

// ModifyRecordsUsing receives the loaded records and returns the ones to fill
// the form with, such as filtered or reordered. Saving only deletes the
// records it returns, so two components can split one relationship.
func (p *ModelPersistence[T]) ModifyRecordsUsing(modify func(ctx *Context, records []T) ([]T, error)) *ModelPersistence[T] {
	p.modifyRecords = modify

	return p
}

func (p *ModelPersistence[T]) createsUsing() bool {
	return p.create != nil
}

func (p *ModelPersistence[T]) modifiesRecords() bool {
	return p.modifyQuery != nil || p.modifyRecords != nil
}

func createRecord[T any](ctx *Context, record *T, _ db.Values) error {
	// tenantquery:allow model.Create: write associates the new root with its tenant and verifies ownership after insertion.
	return model.Create(ctx, record)
}

func (p *ModelPersistence[T]) form() *persistentForm {
	configuration := *p
	p = &configuration
	p.root = true
	create := p.create
	if create == nil {
		create = createRecord[T]
	}
	authorizeRead := func(ctx *Context, record any) error {
		saved := record.(*T)
		// A saved record has a primary key, as model.Save requires. Records don't
		// carry a connection: every query runs on the request's.
		key, err := model.KeyField(reflect.TypeFor[T]())
		if err != nil {
			return err
		}
		if reflect.ValueOf(saved).Elem().FieldByIndex(key.Index).IsZero() {
			return errors.New("filament: persistence requires a saved record of the mapped model")
		}

		return p.authorizeRecord(recordContext(rootPersistenceContext(ctx), saved), PersistenceOperationRead)
	}

	form := &persistentForm{
		subject:       NewSubject[T](),
		check:         p.check,
		authorizeRead: authorizeRead,
		identity: func(ctx *Context) (string, error) {
			return p.editIdentity(ctx, ctx.subjectInstance().(*T))
		},
		lock: func(ctx *Context) error {
			record := ctx.subjectInstance().(*T)
			key := model.Keys([]T{*record})[0]
			var fresh T
			var err error
			if p.editResource != nil {
				fresh, err = p.editResource.findModel(ctx, key, true)
			} else {
				query, queryError := ctx.NewQuery[T]()
				if queryError != nil {
					return queryError
				}
				fresh, err = query.LockForUpdate().Find(ctx, key)
			}
			if err != nil {
				return err
			}
			if err := authorizeRead(ctx, &fresh); err != nil {
				return err
			}
			ctx.subject.instance = &fresh
			ctx.subject.revision++
			memoOf(ctx).forget()

			return p.authorizeRecord(recordContext(rootPersistenceContext(ctx), &fresh), PersistenceOperationUpdate)
		},
		read: func(ctx *Context) error {
			record, err := ctx.Subject[T]()
			if err != nil || record == nil {
				return err
			}

			return authorizeRead(ctx, record)
		},
		save: func(ctx *Context, declared []Component, direct bool) error {
			if err := p.check(); err != nil {
				return err
			}
			record, err := ctx.Subject[T]()
			if err != nil {
				return err
			}
			var started, completed bool
			saved, err := db.TransactionValue(ctx, func(transaction context.Context) (*T, error) {
				// Work after the commit, such as AfterSave, isn't part of the panel save.
				transaction, end := panelSave(transaction, ctx)
				defer end()
				here := *rootPersistenceContext(ctx)
				here.Context = transaction

				local := *p
				local.schema = declared
				if source := record; p.replicate != nil {
					here.replicaSource = ctx.replicaSource
					here.subject = ctx.subject.parent
					local.prepareCreate = func(ctx *Context, record *T, attributes db.Values) error {
						return p.replicate(ctx, source, record, attributes)
					}
					record = nil
				}
				saved, err := local.write(&here, record, ctx.State, create)
				if err != nil {
					return nil, err
				}
				if p.beforeCommit != nil {
					if err := p.beforeCommit(&here, saved); err != nil {
						return nil, err
					}
				}
				if p.afterSave != nil {
					after := recordContext(rootPersistenceContext(ctx), saved)
					after.Context = transaction
					if err := afterCommit(after, func(ctx *Context) error {
						started = true
						err := p.afterSave(ctx)
						completed = err == nil

						return err
					}); err != nil {
						return nil, err
					}
				}

				return saved, nil
			})
			if err != nil {
				return err
			}
			// Laravel reports post-commit failures without returning them. Don't
			// redirect on failure, but an outer transaction can still defer the hook.
			if direct && p.afterSave != nil && !completed && (started || !db.From(ctx).InTransaction()) {
				return errors.New("filament: the record was saved but the post-commit operation did not complete")
			}
			if err := ctx.ReplaceSubject(saved); err != nil {
				return err
			}

			return nil
		},
	}
	if p.editResource != nil {
		form.canRead = p.editResource.canReadFormAttribute
		form.load = func(ctx *Context) (map[string]any, error) {
			return p.load(rootPersistenceContext(ctx), ctx.subjectInstance().(*T))
		}
	}

	return form
}

// panelSave attributes the writes of a form save to the panel's signed-in user. An application's change takes precedence.
func panelSave(transaction context.Context, ctx *Context) (context.Context, func()) {
	memo := memoOf(ctx)
	for memo != nil && memo.owner != nil {
		memo = memoOf(memo.owner)
	}
	var user any
	if memo != nil && memo.panel != nil && memo.panel.auth != nil && auth.ID(ctx) != "" {
		user, _ = receiptRequester(ctx, memo.panel.auth)
	}

	return history.WithPanelUser(transaction, user)
}

func (p *ModelPersistence[T]) check() error {
	if p.authorize == nil {
		return errors.New("filament: persistence requires explicit authorization")
	}
	key, err := model.KeyField(reflect.TypeFor[T]())
	if err != nil {
		return err
	}
	if p.orderColumn != "" {
		field, err := persistenceColumn[T](p.orderColumn)
		if err != nil {
			return err
		}
		kind := reflect.TypeFor[T]().FieldByIndex(field.Index).Type.Kind()
		if slices.Equal(field.Index, key.Index) || (kind < reflect.Int || kind > reflect.Uint64) {
			return errors.New("filament: an order column must be a non-key integer attribute")
		}
	}
	for _, attribute := range p.attributes {
		field, err := persistenceColumn[T](attribute.column)
		if err != nil {
			return err
		}
		if slices.Equal(field.Index, key.Index) {
			return errors.New("filament: a primary key cannot be a writable persistence attribute")
		}
	}
	paths := map[string]bool{}
	for _, relation := range p.related {
		if paths[relation.path] {
			return errDuplicateRelationshipPath
		}
		paths[relation.path] = true
		if err := relation.check(); err != nil {
			return err
		}
	}

	return nil
}

var errDuplicateRelationshipPath = errors.New("filament: relationship components must have distinct state paths within their persistence scope")

// Check the complete resolved schema before projection can discard one of
// two relationships. Each relationship starts a new scope for its children.
func (t *tree) checkRelationshipPaths(start int) error {
	paths := map[int]map[string]bool{-1: {}}
	for index := start; index < len(t.entries); index++ {
		entry := &t.entries[index]
		if entry.field != nil {
			if entry.field.relationship == nil && associationOf(entry.field.Field) == nil {
				continue
			}
		} else if settings := settingsOf(entry.component); settings == nil || settings.relationship == nil {
			continue
		}

		owner := entry.parent
		for paths[owner] == nil {
			owner = t.stateParent(owner)
		}
		path := cmp.Or(entry.path, strings.Join(entry.container, "."))
		if paths[owner][path] {
			return errDuplicateRelationshipPath
		}
		paths[owner][path] = true
		paths[index] = map[string]bool{}
	}

	return nil
}

func (p *ModelPersistence[T]) checkChild() error {
	if p.afterSave != nil {
		return errors.New("filament: related persistence cannot configure an AfterSave hook")
	}
	if p.create != nil {
		return errors.New("filament: related persistence cannot configure a CreateUsing hook")
	}

	return p.check()
}

func (p *ModelPersistence[T]) load(parent *Context, record *T) (map[string]any, error) {
	ctx := recordContext(parent, record)
	if err := p.authorizeRecord(ctx, PersistenceOperationRead); err != nil {
		return nil, err
	}
	configured, err := p.configured(ctx, record, nil)
	if err != nil {
		return nil, err
	}
	if p.mutateFill != nil {
		return p.mutateFill(ctx, configured.loaded.All())
	}

	return configured.loaded.All(), nil
}

func (p *ModelPersistence[T]) write(parent *Context, record *T, values *FormState, create func(*Context, *T, db.Values) error) (*T, error) {
	ctx := recordContext(newContext(parent, values), record)
	if p.replicate != nil || p.prepareCreate != nil {
		ctx.Context = context.WithValue(ctx.Context, replicaFormKey{}, true)
	}
	operation := PersistenceOperationCreate
	if record != nil {
		operation = PersistenceOperationUpdate
	}
	if err := p.authorizeRecord(ctx, operation); err != nil {
		return nil, err
	}
	mutate := p.mutateCreate
	if record != nil {
		mutate = p.mutateSave
	}
	if mutate != nil {
		data, err := mutate(ctx, values.All())
		if err != nil {
			return nil, err
		}
		if edit := editing(ctx); edit != nil && record != nil {
			if err := edit.checkMutation(strings.Join(ctx.where.container, "."), values, data); err != nil {
				return nil, err
			}
		}
		values = NewFormState(data)
		ctx.State = values
	}
	if p.root {
		// The database driver may still be watching the authorization context for cancellation.
		authorized := *ctx
		authorized.Context = context.WithValue(ctx.Context, persistenceBoundaryKey{}, operation)
		authorized.actionFeedback = parent.actionFeedback
		ctx = &authorized
	}
	schemaContext := ctx
	if p.reconstruct {
		here := *ctx
		here.State = copyState(parent.State)
		for path, value := range values.All() {
			here.State.Set(join(strings.Join(here.where.container, "."), path), value)
		}
		schemaContext = &here
	}
	configured, err := p.configured(schemaContext, record, values)
	if err != nil {
		return nil, err
	}
	p = configured
	ownership, err := scopedOwnership[T](ctx)
	if err != nil {
		return nil, err
	}
	for _, relation := range p.related {
		if relation.link == nil {
			continue
		}
		for _, field := range relation.link.columns {
			if ownership.ownsColumn(field.Column) || slices.ContainsFunc(p.attributes, func(attribute persistenceAttribute) bool { return attribute.column == field.Column }) || slices.ContainsFunc(p.associations, func(association persistedAssociation) bool { return association.ForeignKey == field.Column }) {
				return nil, errors.New("filament: a linked layout requires its own foreign key columns")
			}
		}
	}
	foreignKeys, err := p.associationValues(ctx, record, values, ownership)
	if err != nil {
		return nil, err
	}
	var saved *T
	var original T
	if p.save != nil {
		var editing string
		if record != nil {
			original = *record
			editing = persistenceKey(record)
		}
		var err error
		saved, err = p.save(ctx)
		if err != nil {
			return nil, err
		}
		if saved == nil {
			return nil, errors.New("filament: a persistence handler returned nil")
		}
		if record != nil && persistenceKey(saved) != editing {
			return nil, errors.New("filament: SaveUsing must return the record being edited")
		}
	} else {
		var target T
		if record != nil {
			target = *record
		}
		updates := db.Values{}
		for column, value := range foreignKeys {
			p.attributes = slices.Insert(p.attributes, 0, persistenceAttribute{column: column, value: value})
		}
		// Trusted values run last, so browser input cannot replace them.
		for _, serverOnly := range []bool{false, true} {
			for _, attribute := range p.attributes {
				if (attribute.path == "") != serverOnly || ownership.ownsColumn(attribute.column) {
					continue
				}
				value, present := getPath(values, attribute.path)
				if serverOnly {
					value, present = attribute.value, true
					switch setting := value.(type) {
					case func(*Context) (any, error):
						var err error
						value, err = setting(ctx)
						if err != nil {
							return nil, err
						}
					case anyExpression:
						// The submitted values were already filtered, so read
						// them as a callback would, without browser masking.
						here := *ctx
						here.where.tree = nil
						value = setting.binding().evaluate(&here)
					}
				}
				if !present {
					continue
				}
				field, err := persistenceColumn[T](attribute.column)
				if err != nil {
					return nil, err
				}
				destination := reflect.New(field.Value(reflect.ValueOf(&target).Elem()).Type())
				if value == nil && destination.Elem().Kind() != reflect.Pointer {
					return nil, wire.InvalidArguments(attribute.path, localization.Get(ctx, "filament-forms::validation.invalid_type"))
				}
				if serverOnly && value != nil && reflect.TypeOf(value).AssignableTo(destination.Elem().Type()) {
					destination.Elem().Set(reflect.ValueOf(value))
				} else {
					raw, err := json.Marshal(value)
					if err != nil {
						return nil, err
					}
					if err := json.Unmarshal(raw, destination.Interface()); err != nil {
						return nil, wire.InvalidArguments(attribute.path, localization.Get(ctx, "filament-forms::validation.invalid_type"))
					}
				}
				updates[attribute.column] = destination.Elem().Interface()
				if record == nil || p.update != nil {
					field.Value(reflect.ValueOf(&target).Elem()).Set(destination.Elem())
				}
			}
		}
		if p.orderColumn != "" && p.position > 0 {
			field, err := persistenceColumn[T](p.orderColumn)
			if err != nil {
				return nil, err
			}
			destination := reflect.New(field.Value(reflect.ValueOf(&target).Elem()).Type())
			if err := json.Unmarshal(fmt.Appendf(nil, "%d", p.position), destination.Interface()); err != nil {
				return nil, err
			}
			updates[p.orderColumn] = destination.Elem().Interface()
			if record == nil {
				field.Value(reflect.ValueOf(&target).Elem()).Set(destination.Elem())
			}
		}
		var err error
		if record == nil {
			if ownership != nil {
				// A custom insert may return an existing row, and linking it would claim it for this tenant.
				if p.create != nil && ownership.linksAfterInsert() {
					return nil, fmt.Errorf("filament: CreateUsing doesn't support the %s tenant ownership relationship on %s, which links records after insertion", ownership.name, reflect.TypeFor[T]())
				}
				if err := ownership.associate(ctx, &target); err != nil {
					return nil, err
				}
				maps.Copy(updates, ownership.ownedValues(&target))
			}
			if p.prepareCreate != nil {
				if err := p.prepareCreate(ctx, &target, updates); err != nil {
					return nil, err
				}
			}
			err = create(ctx, &target, updates)
		} else if p.update != nil {
			err = p.update(ctx, &target)
			if err == nil && persistenceKey(&target) != persistenceKey(record) {
				return nil, ErrActionFailed
			}
		} else {
			// tenantquery:allow model.Update: authorizeRecord locks the scoped row and ownership is checked again after model hooks.
			err = model.Update(ctx, &target, updates)
		}
		if err != nil {
			return nil, err
		}
		saved = &target
	}
	if ownership != nil && record == nil && p.save == nil {
		if err := ownership.attach(ctx, saved); err != nil {
			return nil, err
		}
	}
	if err := ownership.check(ctx, saved, true); err != nil {
		return nil, err
	}
	if p.save != nil {
		// A custom saver can assign its own foreign key, even on create.
		for column := range foreignKeys {
			field, err := persistenceColumn[T](column)
			if err != nil {
				return nil, err
			}
			if !reflect.DeepEqual(field.Value(reflect.ValueOf(original)).Interface(), field.Value(reflect.ValueOf(saved).Elem()).Interface()) {
				delete(foreignKeys, column)
			}
		}
		if p.orderColumn != "" && p.position > 0 {
			foreignKeys[p.orderColumn] = p.position
		}
	}
	if p.save != nil && len(foreignKeys) > 0 {
		// tenantquery:allow model.Update: Only update the custom save's result after checking and locking it above.
		if err := model.Update(ctx, saved, foreignKeys); err != nil {
			return nil, err
		}
		if err := ownership.check(ctx, saved, true); err != nil {
			return nil, err
		}
	}
	authorized := ctx.Context
	ctx = recordContext(newContext(parent, values), saved)
	ctx.Context = authorized
	synced := false
	for _, association := range p.associations {
		if value, present := getPath(values, association.path); present && association.ForeignKey == "" {
			if err := association.sync(ctx, saved, value); err != nil {
				return nil, err
			}
			synced = true
		}
	}
	if synced {
		// A pivot row may itself be the link to the current tenant.
		if err := ownership.check(ctx, saved, true); err != nil {
			return nil, err
		}
	}
	after := p.afterCreate
	if record != nil {
		after = p.afterUpdate
	}
	if after != nil {
		if err := after(ctx, values.All(), saved); err != nil {
			return nil, err
		}
	}
	// A sibling may create or move a record into another repeater's filter during this save.
	var pending []func() error
	for _, relation := range p.related {
		if value, present := getPath(values, relation.path); present && relation.prepare != nil {
			if relation.link != nil && !reflect.DeepEqual(relation.original, relation.link.values(saved)) {
				return nil, errEditStructure
			}
			save, err := relation.prepare(ctx, saved, value)
			if err != nil {
				return nil, err
			}
			pending = append(pending, save)
		}
	}
	for _, save := range pending {
		if err := save(); err != nil {
			return nil, err
		}
	}

	return saved, nil
}

// delete removes record and its children. canDelete, if set, checks the
// record's item once its state is reconstructed from the record.
func (p *ModelPersistence[T]) delete(parent *Context, record *T, canDelete func(itemContext *Context) error) error {
	ctx := recordContext(parent, record)
	if err := p.authorizeRecord(ctx, PersistenceOperationDelete); err != nil {
		return err
	}
	local := *p
	local.deleting = true
	configured, err := local.configured(ctx, record, NewFormState(nil))
	if err != nil {
		return err
	}
	p = configured
	if canDelete != nil {
		here := *ctx
		here.State = p.deletedState
		if err := canDelete(&here); err != nil {
			return err
		}
	}
	for _, relation := range p.related {
		if err := relation.remove(ctx, record); err != nil {
			return err
		}
	}

	// tenantquery:allow model.Delete: authorizeRecord checked and locked this child before the recursive delete.
	if err := model.Delete(ctx, record); err != nil {
		return err
	}
	if p.afterDelete != nil {
		return p.afterDelete(ctx, record)
	}

	return nil
}

func (p *ModelPersistence[T]) query[Parent any](ctx *Context, parent *Parent, relationship string) (*model.Builder[T], bool, error) {
	query, scoped, err := scopedRelated[T](ctx, parent, relationship)
	if err != nil {
		return nil, false, err
	}
	if p.modifyQuery != nil {
		// Keep the parent and tenant constraints even with a replacement builder or OrWhere.
		query = query.Scope(func(query *model.Builder[T]) *model.Builder[T] {
			return p.modifyQuery(ctx, query)
		})
	}
	if editing(ctx) != nil {
		query = query.LockForUpdate()
	}

	return query, scoped, nil
}

type editFillKey struct{}

// Keep the same membership for the proof as for the fill, including when
// rendering the schema runs callbacks between the two.
func (p *ModelPersistence[T]) fillRelated[Parent any](ctx *Context, parent *Parent, relationship, collectionPath string) ([]T, error) {
	loaded, _ := ctx.Value(editFillKey{}).(map[relatedKey]any)
	key := relationshipKey(parent, relationship, collectionPath)
	if records, ok := loaded[key].([]T); ok {
		return records, nil
	}
	records, err := p.loadedRecords(ctx, parent, relationship, collectionPath != "")
	if err == nil && loaded != nil {
		loaded[key] = records
	}

	return records, err
}

// loadedRecords returns the relationship's records, the first one or in
// order, after ModifyQueryUsing and ModifyRecordsUsing.
func (p *ModelPersistence[T]) loadedRecords[Parent any](ctx *Context, parent *Parent, relationship string, many bool) ([]T, error) {
	query, scoped, err := p.query(ctx, parent, relationship)
	if err != nil {
		return nil, err
	}
	if many {
		key, err := model.KeyField(reflect.TypeFor[T]())
		if err != nil {
			return nil, err
		}
		if p.orderColumn != "" {
			query = query.OrderBy(p.orderColumn)
		}
		query = query.OrderBy(keyColumn[T](key))
	} else {
		query = query.Limit(1)
	}
	records, err := query.Get(ctx)
	if err != nil || p.modifyRecords == nil {
		return records, err
	}
	if !scoped {
		return p.modifyRecords(ctx, records)
	}

	// Snapshot keys before the callback can change the slice in place.
	keys := make(map[string]bool, len(records))
	for index := range records {
		keys[persistenceKey(&records[index])] = true
	}
	records, err = p.modifyRecords(ctx, records)
	if err != nil {
		return nil, err
	}
	for index := range records {
		if !keys[persistenceKey(&records[index])] {
			return nil, persistenceNotFound[T]()
		}
	}

	return records, nil
}

// afterCommit runs callback once the transaction in ctx commits. A panic is
// reported like any other after-commit error, without failing a write that
// already committed.
func afterCommit(ctx *Context, callback func(ctx *Context) error) error {
	after := *ctx

	return db.AfterCommit(ctx.Context, func(committed context.Context) (err error) {
		defer func() {
			if caught := recover(); caught != nil {
				err = postSavePanic(caught)
			}
		}()
		after.Context = committed

		return callback(&after)
	})
}

func (p *ModelPersistence[T]) authorizeRecord(ctx *Context, operation PersistenceOperation) error {
	if p.authorize == nil {
		return errors.New("filament: persistence requires explicit authorization")
	}
	// Related reads already applied ownership to the whole query.
	if !p.root && operation == PersistenceOperationRead {
		return p.authorize(ctx, operation)
	}
	ownership, err := scopedOwnership[T](ctx)
	if err != nil {
		return err
	}
	if ownership != nil {
		record, err := ctx.Subject[T]()
		if err != nil {
			return err
		}
		if err := ownership.check(ctx, record, operation != PersistenceOperationRead); err != nil {
			return err
		}
	}

	err = p.authorize(ctx, operation)
	if err != nil && !p.root && operation != PersistenceOperationRead && editing(ctx) != nil {
		return editRefusal{err}
	}

	return err
}

type persistentForm struct {
	// subject is the type-only default for a form without its own Subject.
	subject       *Subject
	check         func() error
	authorizeRead func(*Context, any) error
	identity      func(*Context) (string, error)
	lock          func(*Context) error
	read          func(*Context) error
	canRead       func(*Context, string) (bool, error)
	load          func(*Context) (map[string]any, error)
	save          func(*Context, []Component, bool) error
}

type persistenceAttribute struct {
	path   string
	column string
	value  any
}

type persistedRelation[T any] struct {
	path     string
	link     *linkedLayout
	original db.Values
	check    func() error
	load     func(*Context, *T) (any, error)
	prepare  func(*Context, *T, any) (func() error, error)
	capture  func(*Context, *T, *editSnapshot, string) error
	remove   func(*Context, *T) error
}

type relationshipSetting struct {
	err            error
	parent         reflect.Type
	name           string
	link           *linkedLayout
	viewRows       func(*Context) ([]any, error)
	capture        func(*Context, *editSnapshot, string, string) error
	checkMembers   func(*Context, string) error
	build          func(string, []Component, [][]Component, []any, *Context, bool, bool, collectionGuards) any
	subject        *Subject
	itemSchemas    [][]Component
	itemSelectors  []any
	load           func(*Context, []Component) (any, bool, error)
	source         *Context
	inheritedOptIn bool
	excluded       bool
	orderColumn    string
}

// relationshipBinding pairs a Relationship with its RelationshipPersistence,
// which may be set in either order.
type relationshipBinding struct {
	// build makes the relationship's setting from the persistence, if any.
	build func(*relationshipBinding) *relationshipSetting
	// persistenceType is the *ModelPersistence the relationship needs.
	persistenceType reflect.Type
	persistence     relationshipPolicy
	others          []relationshipPolicy
	relatedModel    *Prop[string]
	morph           bool
	hasPersistence  bool
	hasCondition    bool
	singular        bool
}

// bindRelationship sets the relationship's builder, keeping any persistence.
func bindRelationship[Parent, Related any](binding *relationshipBinding, name string, collection bool) *relationshipSetting {
	binding.morph = false
	binding.build = func(binding *relationshipBinding) *relationshipSetting {
		// A nil or mismatched persistence is a startup problem, which
		// [relationshipBinding.validate] reports, so it's left out here.
		configured, _ := binding.persistence.(*ModelPersistence[Related])

		return newRelationship[Parent, Related](name, configured, collection)
	}
	if !collection {
		for field := range reflect.TypeFor[Parent]().Fields() {
			if db.ColumnName(field.Name) != db.ColumnName(name) {
				continue
			}
			kind, options, _ := strings.Cut(field.Tag.Get("model"), ",")
			if kind == "belongs_to" || kind == "morph_to" {
				binding.morph = kind == "morph_to"
				binding.build = func(binding *relationshipBinding) *relationshipSetting {
					return newLinkedRelationship[Parent, Related](field, options, binding)
				}
			}

			break
		}
	}
	binding.persistenceType = reflect.TypeFor[*ModelPersistence[Related]]()
	binding.singular = !collection

	return binding.setting()
}

// setting returns the relationship's setting, or nil without a Relationship.
func (b *relationshipBinding) setting() *relationshipSetting {
	if b.build == nil {
		return nil
	}

	return b.build(b)
}

// validate reports a RelationshipPersistence that is nil, has no
// Relationship, is for another model than the relationship's, filters a
// singular relationship or replaces the insert.
func (b *relationshipBinding) validate() error {
	switch {
	case !b.morph && (b.relatedModel != nil || len(b.others) != 0):
		return errors.New("only a morph_to relationship supports RelationshipRelatedModel or multiple persistence policies")
	case !b.hasPersistence:
		return nil
	case reflect.ValueOf(b.persistence).IsNil():
		return errors.New("its RelationshipPersistence is nil")
	case b.build == nil:
		return errors.New("it has RelationshipPersistence without Relationship")
	case !b.morph && reflect.TypeOf(b.persistence) != b.persistenceType:
		return fmt.Errorf("its RelationshipPersistence is a %s, but its Relationship needs a %s", reflect.TypeOf(b.persistence), b.persistenceType)
	case b.singular && b.persistence.modifiesRecords():
		// A filtered-out record would leave the relationship looking empty, so saving would add a second record.
		return errors.New("a singular relationship doesn't support ModifyQueryUsing() or ModifyRecordsUsing()")
	case b.persistence.createsUsing():
		return errors.New("related persistence cannot configure a CreateUsing hook")
	}

	return nil
}

// newRelationship attaches persistence, if it isn't nil, to the relationship.
func newRelationship[Parent, Related any](name string, persistence *ModelPersistence[Related], collection bool) *relationshipSetting {
	policy := NewModelPersistence[Related]()
	if persistence != nil {
		configuration := *persistence
		policy = &configuration
	}
	if policy.authorize == nil {
		policy.authorize = func(ctx *Context, operation PersistenceOperation) error {
			// Passive subjects leave read access to the application's resolver.
			if operation == PersistenceOperationRead {
				return nil
			}
			boundary, _ := ctx.Value(persistenceBoundaryKey{}).(PersistenceOperation)
			if boundary == PersistenceOperationCreate || boundary == PersistenceOperationUpdate {
				return nil
			}

			return errors.New("filament: related persistence requires an authorized form boundary")
		}
	}
	name = db.ColumnName(name)
	subject := NewSubject[Related]()
	subject.resolverType = reflect.TypeFor[Related]()
	subject.resolve = func(ctx *Context) (any, error) {
		if err := ownedRelationship[Parent, Related](name, collection); err != nil {
			return nil, err
		}
		parent, err := ctx.Subject[Parent]()
		if err != nil {
			return nil, err
		}
		if parent == nil {
			return nil, nil
		}
		var record Related
		if collection {
			selected := ctx.State.Get(join(ctx.where.path, "_record"))
			if selected == nil {
				return nil, nil
			}
			selector, err := persistenceSelector[Related](ctx, selected)
			if err != nil {
				return nil, err
			}
			loaded, _ := ctx.Value(editFillKey{}).(map[relatedKey]any)
			members, _ := loaded[relationshipKey(parent, name, strings.Join(ctx.where.container, "."))].([]Related)
			index := slices.IndexFunc(members, func(member Related) bool { return persistenceKey(&member) == selectorKey(selector) })
			if index >= 0 {
				record = members[index]
			} else {
				query, _, queryErr := policy.query(ctx, parent, name)
				if queryErr != nil {
					return nil, queryErr
				}
				record, err = query.Find(ctx, selector)
			}
			if err != nil {
				if _, missing := errors.AsType[*db.NotFoundError](err); missing && previouslyOwned(ctx, selector) {
					return nil, errEditStructure
				}

				return nil, err
			}
		} else {
			records, err := policy.fillRelated(ctx, parent, name, "")
			if err != nil || len(records) == 0 {
				return nil, err
			}
			record = records[0]
		}
		if err := policy.authorizeRecord(recordContext(ctx, &record), PersistenceOperationRead); err != nil {
			return nil, err
		}

		return &record, nil
	}

	setting := &relationshipSetting{
		parent:  reflect.TypeFor[Parent](),
		subject: subject,
		name:    name,
	}
	// A display-only collection needs the same scoped records and read
	// decisions, but no persistence mapping, write checks or record selectors.
	setting.viewRows = func(ctx *Context) ([]any, error) {
		if err := ownedRelationship[Parent, Related](name, true); err != nil {
			return nil, err
		}
		parent, err := ctx.Subject[Parent]()
		if err != nil || parent == nil {
			return nil, err
		}
		local := *policy
		local.orderColumn = setting.orderColumn
		records, err := local.loadedRecords(ctx, parent, name, true)
		if err != nil {
			return nil, err
		}
		rows := make([]any, len(records))
		for index := range records {
			if err := local.authorizeRecord(recordContext(ctx, &records[index]), PersistenceOperationRead); err != nil {
				return nil, err
			}
			rows[index] = &records[index]
		}

		return rows, nil
	}
	setting.capture = func(ctx *Context, snapshot *editSnapshot, path, relative string) error {
		parent, _ := ctx.subjectInstance().(*Parent)
		if parent == nil {
			return nil
		}
		collectionPath := ""
		if collection {
			collectionPath = ctx.where.path
		}
		records, _ := snapshot.state.loaded[relationshipKey(parent, name, collectionPath)].([]Related)
		rows := editRows[Related]{members: records, children: records, filtered: policy.modifiesRecords()}
		index := snapshot.indexes[path]
		if path != relative && rows.filtered {
			if err := captureChildren(ctx, parent, name, snapshot, path, &rows, *snapshot.tree.entries[index].field.ItemSchema()); err != nil {
				return err
			}
		}
		if edit := editing(ctx); edit != nil {
			edit.related[relationshipKey(parent, name, relative)] = rows
		}
		if err := policy.captureRelated(ctx, snapshot, path, records, collection); err != nil || len(records) == 0 {
			return err
		}
		hidden, err := snapshot.tree.schemaHidden(ctx, index, snapshot.state)
		if err != nil {
			return err
		}
		entry := &snapshot.tree.entries[index]
		if hidden && entry.dynamic && (!collection || !snapshot.tree.maySubmitWhenHidden(index)) {
			snapshot.unverified = append(snapshot.unverified, path)

			return nil
		}

		return policy.captureHidden(ctx, snapshot, index, entry.children, hidden)
	}
	setting.checkMembers = func(ctx *Context, relative string) error {
		parent, _ := ctx.subjectInstance().(*Parent)
		if parent == nil {
			return nil
		}
		rows, _ := editing(ctx).related[relationshipKey(parent, name, relative)].(editRows[Related])
		if !rows.filtered && !policy.modifiesRecords() {
			return nil
		}
		// A submitted driver can change the filter without changing the relationship or path.
		// Only the membership checked under lock may be used to infer deletions.
		local := *policy
		local.orderColumn = setting.orderColumn
		members, err := local.loadedRecords(ctx, parent, name, true)
		if err != nil {
			return err
		}
		if !reflect.DeepEqual(model.Keys(members), model.Keys(rows.members)) {
			return errEditStructure
		}

		return nil
	}
	setting.load = func(ctx *Context, schema []Component) (any, bool, error) {
		parent, err := ctx.Subject[Parent]()
		if err != nil || parent == nil {
			return nil, false, err
		}
		local := *policy
		local.schema = schema
		local.source = ctx
		local.collection = collection
		local.orderColumn = setting.orderColumn
		relation := hasMany[Parent]("", name, &local, collectionGuards{})
		if err := relation.check(); err != nil {
			return nil, false, err
		}
		value, err := relation.load(ctx, parent)

		return value, true, err
	}
	setting.build = func(path string, schema []Component, itemSchemas [][]Component, itemSelectors []any, source *Context, reconstruct, condition bool, guards collectionGuards) any {
		local := *policy
		local.schema = schema
		local.itemSchemas = itemSchemas
		local.itemSelectors = itemSelectors
		local.source = source
		local.collection = collection
		local.reconstruct = reconstruct
		local.orderColumn = setting.orderColumn
		if collection {
			return hasMany[Parent](path, name, &local, guards)
		}

		return hasOne[Parent](path, name, &local, condition)
	}

	return setting
}

// Only visible owners permit resolving withheld callbacks for deletion evidence.
func (p *ModelPersistence[T]) captureHidden(ctx *Context, snapshot *editSnapshot, owner int, indexes []int, ownerHidden bool) error {
	tree := snapshot.tree
	for _, index := range indexes {
		entry := &tree.entries[index]
		settings := settingsOf(entry.component)
		childOwner, children := owner, entry.children
		switch {
		case entry.field != nil:
			children = entry.slots
		case entry.item != "":
			childOwner = index
		case settings == nil || settings.relationship != nil:
			continue
		}
		if err := p.captureHidden(ctx, snapshot, childOwner, children, ownerHidden); err != nil {
			return err
		}
		if _, display := entry.component.(DisplayItemComponent); display || settings == nil || !entry.dynamic || entry.owner == nil {
			continue
		}
		if ownerHidden {
			snapshot.unverified = append(snapshot.unverified, tree.editOwner(index, snapshot.state))

			continue
		}
		hidden, err := tree.schemaHidden(ctx, index, snapshot.state)
		if err != nil {
			return err
		}
		record, _ := entry.owner.instance.(*T)
		if !hidden || record == nil {
			continue
		}
		source := tree.contextFor(ctx, index, snapshot.state)
		body, err := settings.schema.resolve(source, source.State)
		if err != nil {
			return err
		}
		base := tree.entries[owner].path
		prefix := cmp.Or(entry.path, strings.Join(entry.container, "."))
		local := *p
		local.deleting = true
		local.schema = []Component{&persistenceGroup{
			componentSettings: componentSettings{schema: fixed(body), statePath: strings.TrimPrefix(strings.TrimPrefix(prefix, base), ".")},
			source:            source,
		}}
		here := at(ctx, where{container: persistenceContainer(base), path: base}, source.State)
		here.subject = entry.owner
		configured, err := local.configured(here, record, NewFormState(nil))
		if err != nil {
			return err
		}
		for _, relation := range configured.related {
			if err := relation.capture(here, record, snapshot, tree.editOwner(index, snapshot.state)); err != nil {
				return err
			}
		}
	}

	return nil
}

func captureDeletion[T, R any](path, name string, mapping *ModelPersistence[R]) func(*Context, *T, *editSnapshot, string) error {
	return func(ctx *Context, parent *T, snapshot *editSnapshot, owner string) error {
		binding := join(owner, path)
		snapshot.Parents[binding] = owner
		var rows editRows[R]
		if err := captureChildren(ctx, parent, name, snapshot, binding, &rows, fixed(NewSchema(mapping.schema...))); err != nil {
			return err
		}
		if edit := editing(ctx); edit != nil {
			edit.related[relationshipKey(parent, name, path)] = rows
		}

		return nil
	}
}

func captureChildren[T, R any](ctx *Context, parent *T, name string, snapshot *editSnapshot, path string, rows *editRows[R], schema Prop[*Schema]) error {
	all, _, err := scopedRelated[R](ctx, parent, name)
	if err != nil {
		return err
	}
	edit := editing(ctx)
	if edit != nil {
		all = all.LockForUpdate()
	}
	rows.children, err = all.Get(ctx)
	if err != nil {
		return err
	}
	children := map[string]string{}
	for index := range rows.children {
		record := &rows.children[index]
		children[persistenceKey(record)] = recordFingerprint(record)
	}
	snapshot.Records[path+".*"] = fingerprint(children)
	snapshot.Parents[path+".*"] = path
	// An unseen record's fingerprint alone cannot prove its subtree.
	for index := range rows.members {
		delete(children, persistenceKey(&rows.members[index]))
	}
	if edit != nil && len(children) > 0 && mayOwnChildren(schema) {
		snapshot.unverified = append(snapshot.unverified, path)
	}

	return nil
}

// A dynamic schema or slot can reveal more relationships when an omitted
// row is reconstructed for deletion. Only a known leaf is safe to remove.
func mayOwnChildren(setting Prop[*Schema]) bool {
	schema, fixed := setting.Value()
	if !fixed {
		return true
	}
	for _, child := range schema.children() {
		if field, ok := child.(Field); ok {
			if field.base().relationship != nil || len(field.base().contentSlots) > 0 {
				return true
			}
		} else if settings := settingsOf(child); settings != nil && (settings.relationship != nil || len(settings.slots) > 0 || mayOwnChildren(settings.schema)) {
			return true
		}
	}

	return false
}

type persistenceGroup struct {
	componentSettings
	source              *Context
	item                bool
	maySubmitWhenHidden bool
}

func (p *persistenceGroup) Node() Node                        { return Node{} }
func (p *persistenceGroup) componentBase() *componentSettings { return &p.componentSettings }

// Resolve the item schema without making its children visible or opting
// reconstructed fields into submission on their behalf.
func resolvesHiddenItem(component Component) bool {
	group, ok := component.(*persistenceGroup)

	return ok && group.item && group.maySubmitWhenHidden
}

// Persistence walks the item schema through synthetic groups before reaching
// its components. Only those groups need the selectors to resolve the schema
// and its subject, including when rebuilding a transformed row.
func (c *Context) forSchemaComponent(component Component) *Context {
	if c.itemKey == "" || c.where.entryScope.displayItem {
		return c
	}
	if group, ok := component.(*persistenceGroup); ok && group.source == nil {
		return c
	}
	here := *c
	here.itemKey, here.itemIndex = "", 0

	return &here
}

type persistenceField struct {
	Field
	settings fieldSettings
	schema   *Prop[*Schema]
	source   *Context
}

func (p *persistenceField) base() *fieldSettings       { return &p.settings }
func (p *persistenceField) ItemSchema() *Prop[*Schema] { return p.schema }

func (p *ModelPersistence[T]) scoped(ctx *Context, record *T, index int) *Context {
	if p.source == nil {
		return ctx
	}
	here := *ctx
	here.State = copyState(p.source.State)
	path := p.source.where.path
	if p.collection {
		key := strconv.Itoa(index)
		if p.reconstruct && record == nil {
			key = "created-" + key
			if items, ok := p.source.State.Get(path).(Items); ok {
				for slices.ContainsFunc(items, func(item Item) bool { return item.Key == key }) {
					key += "-created"
				}
			}
		}
		if record != nil {
			if items, ok := p.source.State.Get(path).(Items); ok {
				key = "record-" + persistenceKey(record)
				for slices.ContainsFunc(items, func(item Item) bool { return item.Key == key }) {
					key += "-deleted"
				}
				for _, item := range items {
					if selector := item.Values["_record"]; selector != nil && selectorKey(selector) == persistenceKey(record) {
						key = item.Key
						break
					}
				}
			}
		}
		here.itemKey, here.itemIndex = key, index
		path = join(path, key)
	} else {
		here.itemKey, here.itemIndex = "", 0
	}
	here.where.container = persistenceContainer(path)
	here.where.path = path
	here.where.tree = p.source.where.tree
	here.where.entryScope = p.source.where.entryScope
	here.where.entryScope.subjectPath = ""

	return &here
}

func persistenceContainer(path string) []string {
	if path == "" {
		return nil
	}

	return strings.Split(path, ".")
}

func (f *fieldSettings) persistenceColumn(association *Association) string {
	if association != nil {
		// A select may use a different state path than its foreign key.
		return association.ForeignKey
	}

	return cmp.Or(f.attribute, f.name)
}

func (t *tree) persistenceFieldValue(ctx context.Context, index int, state *FormState, persistence *persistentForm) (any, bool, error) {
	here := t.contextFor(ctx, index, state)
	entry := &t.entries[index]
	field := entry.field
	if field.relationship != nil {
		var children []Component
		if setting := field.ItemSchema(); setting != nil {
			// Earlier fields may already have filled since the tree was resolved.
			t.forget()
			hidden, err := t.schemaHidden(ctx, index, state)
			if err != nil {
				return nil, false, err
			}
			children = []Component{&persistenceGroup{
				componentSettings:   componentSettings{schema: *setting, hidden: fixed(hidden)},
				item:                true,
				maySubmitWhenHidden: t.maySubmitWhenHidden(index),
			}}
		}
		here.subject = entry.owner
		value, present, err := field.relationship.load(here, children)
		if err != nil || !present {
			return nil, present, err
		}
		value, err = normalize(value)

		return value, true, err
	}
	record := entry.owner.instance
	if replacement, ok := here.replacements[entry.owner]; ok {
		record = replacement
	}
	if record == nil || isPivotAttribute(field.attributeCase) {
		// A pivot value fills from the link, not from the record.
		return nil, false, nil
	}
	association := associationOf(field.Field)
	column := field.persistenceColumn(association)
	if persistence != nil && persistence.canRead != nil && column != "" {
		root := newContext(ctx, state)
		if entry.owner == root.subject {
			if allowed, err := persistence.canRead(root, column); err != nil || !allowed {
				return nil, false, err
			}
		}
	}
	if association != nil {
		here.subject = entry.owner
		value, err := association.load(here, t.editRelativePath(index))

		return value, true, err
	}
	for _, attribute := range db.Fields(entry.owner.subjectType) {
		if attribute.Column == column {
			value, err := normalize(attribute.Value(reflect.ValueOf(record).Elem()).Interface())
			return value, true, err
		}
	}
	submitted, err := field.submitted.resolve(here, state)
	if err != nil || !submitted {
		return nil, false, err
	}

	return nil, false, fmt.Errorf("filament: %s has no column %q", entry.owner.subjectType, column)
}

// Configuration is derived on a request-local copy. In particular, resolving a
// dynamic schema must never append attributes to a shared policy.
func (p *ModelPersistence[T]) configured(ctx *Context, record *T, values *FormState) (*ModelPersistence[T], error) {
	if p.replicate != nil || p.prepareCreate != nil {
		// Related records of the copy, at any depth, must not edit a linked record either.
		here := *ctx
		here.Context = context.WithValue(ctx.Context, replicaFormKey{}, true)
		ctx = &here
	}
	local := *p
	local.attributes = slices.Clone(p.attributes)
	local.related = nil
	local.loaded = NewFormState(nil)
	state := copyState(ctx.State)
	base := strings.Join(ctx.where.container, ".")
	loading := values == nil
	nativePaths := map[string]bool{}
	if (p.deleting || p.reconstruct) && record != nil {
		for _, attribute := range db.Fields(reflect.TypeFor[T]()) {
			path := join(base, attribute.Column)
			if _, present := getPath(state, path); !present {
				value, err := normalize(attribute.Value(reflect.ValueOf(record).Elem()).Interface())
				if err != nil {
					return nil, err
				}
				state.Set(path, value)
				nativePaths[path] = true
			}
		}
	}
	var walk func(*Context, *Schema, []*slot, string, string, bool, bool) error
	walk = func(parent *Context, schema *Schema, named []*slot, container, location string, schemasHidden, inheritedOptIn bool) error {
		levels := ctx.where.container
		if container != "" {
			levels = persistenceContainer(join(base, container))
		}
		bodyParent := parent
		if schema != nil && schema.subject.set {
			source := at(parent, where{container: levels, entryScope: parent.where.entryScope}, state)
			var err error
			bodyParent, err = schema.subject.context(source, location+"/schema")
			if err != nil {
				return err
			}
		}
		components := schema.children()
		bodyScope := schema.entryScope(parent.where.entryScope)
		for index := range len(named) + len(components) {
			var component Component
			inherited := bodyParent
			scope := bodyScope
			if index < len(named) {
				component = named[index]
				inherited = parent
				scope = parent.where.entryScope
			} else {
				component = components[index-len(named)]
			}
			if _, ok := component.(formComponent); ok {
				continue
			}
			address := location + "/" + strconv.Itoa(index)
			setting := subjectSetting{}
			ownHidden := fixed(false)
			if field, ok := component.(Field); ok {
				setting = field.base().subject
				ownHidden = field.base().hidden
			} else if settings := settingsOf(component); settings != nil {
				setting = settings.subject
				ownHidden = settings.hidden
			}
			// Callback subjects are passive: the enclosing policy still owns
			// the record and every attribute and relationship written below.
			// As in `tree.walk()`, subjects, visibility and schemas resolve
			// before the tree can tell entries which fields they can preview.
			scoped := at(inherited.forSchemaComponent(component), where{container: levels, entryScope: scope}, state)
			var source *Context
			maySubmitWhenHidden := inheritedOptIn
			switch component := component.(type) {
			case *persistenceGroup:
				source = component.source
				maySubmitWhenHidden = maySubmitWhenHidden || component.maySubmitWhenHidden
			case *persistenceField:
				source = component.source
			}
			if source != nil {
				// Submission snapshots retain the subject resolved before helper
				// projection and field transformations changed the state.
				scoped.subject = source.subject
				scoped.where.entryScope = source.where.entryScope
				setting = subjectSetting{}
			}
			scoped, err := setting.context(scoped, address)
			if err != nil {
				return err
			}
			if setting.set {
				scoped.where.entryScope.subjectPath = ""
			}
			var relationship *relationshipSetting
			var body *Schema
			var slots []*slot
			var dynamic *componentSettings
			var itemSchema *Prop[*Schema]
			conditionSetting := fixed(true)
			path := container
			if field, ok := component.(Field); ok {
				settings := field.base()
				if isPivotAttribute(settings.attributeCase) {
					// The related create or edit action writes it on the link.
					continue
				}
				path = join(container, settings.name)
				relationship = settings.relationship
				association := associationOf(field)
				column := settings.persistenceColumn(association)
				if p.editResource != nil && relationship == nil && column != "" {
					allowed, err := p.editResource.canReadFormAttribute(ctx, column)
					if err != nil {
						return err
					}
					if !allowed {
						continue
					}
				}
				if association != nil {
					absolute := join(base, path)
					here := at(scoped, where{container: levels, path: absolute, entryScope: scoped.where.entryScope}, state)
					if source != nil {
						here = source
					}
					if loading && record != nil {
						value, err := association.load(recordContext(here, record), path)
						if err != nil {
							return err
						}
						local.loaded.Set(path, value)
						if _, present := getPath(state, absolute); !present || nativePaths[absolute] {
							state.Set(absolute, value)
						}
					} else if edit := editing(ctx); edit == nil || !edit.preserved[absolute] {
						local.associations = append(local.associations, persistedAssociation{association, path, here})
					}
				} else if relationship == nil {
					attribute := persistenceAttribute{path: path, column: column}
					if p.deleting || p.reconstruct {
						fieldContainer := base
						if container != "" {
							fieldContainer = join(base, container)
						}
						fieldPath := join(base, path)
						here := at(scoped, where{container: persistenceContainer(fieldContainer), path: fieldPath, tree: ctx.where.tree, entryScope: scoped.where.entryScope}, state)
						column, columnError := persistenceColumn[T](attribute.column)
						if _, present := getPath(state, fieldPath); !present || nativePaths[fieldPath] {
							// Only reconstructed values need filling; existing browser or
							// trusted submitted values have already crossed that boundary.
							formField := &formField{Field: field, fieldSettings: settings}
							var value any
							var err error
							if record != nil && columnError == nil {
								value, err = normalize(column.Value(reflect.ValueOf(record).Elem()).Interface())
								if err == nil {
									state.Set(fieldPath, value)
									value, err = formField.fillValue(here, state, value)
								}
							} else {
								value, err = formField.defaultValue(here, state)
							}
							if err != nil {
								return err
							}
							state.Set(fieldPath, value)
							delete(nativePaths, fieldPath)
						}
						if p.deleting {
							submitted, err := settings.submitted.resolve(here, state)
							if err != nil {
								return err
							}
							if submitted && columnError != nil {
								return columnError
							}
						}
					} else if loading && record != nil {
						column, err := persistenceColumn[T](attribute.column)
						if err != nil {
							fieldContainer := base
							if container != "" {
								fieldContainer = join(base, container)
							}
							here := at(scoped, where{container: persistenceContainer(fieldContainer), path: join(base, path), entryScope: scoped.where.entryScope}, state)
							submitted, resolveError := settings.submitted.resolve(here, state)
							if resolveError != nil {
								return resolveError
							}
							if submitted {
								return err
							}
							if _, present := getPath(state, join(base, path)); !present {
								value, err := settings.defaultState(field, here)
								if err != nil {
									return err
								}
								if _, present := getPath(state, join(base, path)); !present {
									state.Set(join(base, path), value)
								}
							}
						} else {
							value, err := normalize(column.Value(reflect.ValueOf(record).Elem()).Interface())
							if err != nil {
								return err
							}
							local.loaded.Set(path, value)
							if _, present := getPath(state, join(base, path)); !present {
								state.Set(join(base, path), value)
							}
						}
					} else if !loading {
						// A lossy fill or submit transform must not re-encode
						// a stored value retained during reconciliation.
						if edit := editing(ctx); edit == nil || !edit.preserved[join(base, path)] {
							local.attributes = append(local.attributes, attribute)
						}
					}
				}
				// A slot sees its owner's loaded value, but maps fields on the enclosing record, not its related rows.
				if len(settings.contentSlots) > 0 {
					hidden := schemasHidden
					if !p.deleting && !hidden && ownHidden.expr == nil {
						hidden, err = ownHidden.resolve(scoped, state)
						if err != nil {
							return err
						}
						ownHidden = fixed(hidden)
					}
					if err := walk(scoped, nil, settings.contentSlots, container, address, hidden, maySubmitWhenHidden || settings.maySubmitWhenHidden()); err != nil {
						return err
					}
				}
				if relationship == nil {
					continue
				}
				itemSchema = field.ItemSchema()
				if itemSchema == nil {
					return errors.New("filament: a collection relationship requires an item schema")
				}
				if schema, fixed := itemSchema.Value(); fixed {
					body = schema.snapshot()
				}
				maySubmitWhenHidden = maySubmitWhenHidden || relationship.inheritedOptIn || settings.maySubmitWhenHidden()
			} else if settings := settingsOf(component); settings != nil {
				if settings.statePath != "" {
					path = join(container, settings.statePath)
				}
				relationship = settings.relationship
				conditionSetting = settings.relationshipCondition
				slots = settings.slots
				// Only the outer slots can hold fields, never the display rows.
				if _, display := component.(DisplayItemComponent); !display {
					schema, _ := settings.schema.Value()
					body = schema.snapshot()
					if settings.schema.dynamic() {
						dynamic = settings
					}
				}
			} else {
				continue
			}
			if relationship != nil && p.reconstruct && !p.deleting {
				// Reconstructed writes use the same participation and condition
				// snapshot as ordinary submissions, after defaults have settled.
				continue
			}
			hidden := schemasHidden
			if relationship != nil {
				if itemSchema != nil {
					// A collection's visibility belongs to its owner, not each row.
					if !p.deleting && !hidden && ownHidden.expr == nil {
						var err error
						hidden, err = ownHidden.resolve(scoped, state)
						if err != nil {
							return err
						}
					}
					ownHidden = fixed(hidden)
				}
				// Resolve the owner's visibility and schema only after the related
				// record's read check, retaining fixed children for protected values.
				wrapper := &persistenceGroup{
					componentSettings:   componentSettings{schema: fixed(body), slots: slots},
					item:                itemSchema != nil,
					maySubmitWhenHidden: maySubmitWhenHidden,
				}
				callbackScope := where{container: levels, entryScope: scoped.where.entryScope}
				if itemSchema != nil && itemSchema.dynamic() {
					wrapper.schema = *itemSchema
				} else if dynamic != nil {
					callback := dynamic.schema
					wrapper.schema = schemaSetting(func(here *Context) (*Schema, error) {
						return callback.resolve(at(here, callbackScope, here.State), here.State)
					})
				}
				wrapper.hidden = ownHidden
				if hidden {
					wrapper.hidden = fixed(true)
				} else if ownHidden.using != nil {
					wrapper.hidden = Prop[bool]{using: func(here *Context) (bool, error) {
						return ownHidden.resolve(at(here, callbackScope, here.State), here.State)
					}}
				}
				body, slots, dynamic = NewSchema(wrapper), nil, nil
			} else if !p.deleting && !hidden {
				if ownHidden.expr == nil {
					var err error
					hidden, err = ownHidden.resolve(scoped, state)
					if err != nil {
						return err
					}
				}
			}
			if dynamic != nil {
				body = nil
				if p.deleting || !hidden || resolvesHiddenItem(component) {
					schema, err := dynamic.schema.resolve(scoped, state)
					if err != nil {
						return err
					}
					body = schema.snapshot()
				}
			}
			if relationship != nil {
				if path == "" || relationship.parent != reflect.TypeFor[T]() {
					return errors.New("filament: a relationship requires a state path and the enclosing persistence model as Parent")
				}
				if relationship.err != nil {
					return relationship.err
				}
				if relationship.link != nil {
					if ctx.Value(replicaFormKey{}) != nil {
						return errReplicaLink(relationship)
					}
					if p.deleting {
						continue
					}
					if p.editResource != nil {
						if err := relationship.link.checkRead(ctx, p.editResource.canReadFormAttribute); err != nil {
							return err
						}
					}
				}
				source := relationship.source
				if source == nil {
					containerPath := base
					if container != "" {
						containerPath = join(base, container)
					}
					source = at(scoped, where{container: persistenceContainer(containerPath), path: join(base, path), entryScope: scoped.where.entryScope}, state)
				}
				condition := true
				if _, present := getPath(values, path); present && !loading && !p.deleting {
					here := source
					if conditionSetting.dynamic() && relationship.source == nil {
						var err error
						here, err = (subjectSetting{set: true, value: relationship.subject}).context(source, join(base, path)+"/relationship-condition")
						if err != nil {
							return err
						}
					}
					var err error
					condition, err = conditionSetting.resolve(here, here.State)
					if err != nil {
						return err
					}
				}
				var guards collectionGuards
				owner := component
				if snapshot, ok := component.(*persistenceField); ok {
					owner = snapshot.Field
				}
				if collection, ok := owner.(interface{ collectionGuards() *collectionGuards }); ok {
					guards = *collection.collectionGuards()
				}
				relation := relationship.build(path, body.children(), relationship.itemSchemas, relationship.itemSelectors, source, p.reconstruct, condition, guards).(persistedRelation[T])
				if relationship.excluded && !p.deleting {
					relation.prepare = nil
				} else if relationship.link != nil && !loading {
					relation.link = relationship.link
					relation.original = relationship.link.values(record)
				}
				if err := relation.check(); err != nil {
					return err
				}
				local.related = append(local.related, relation)
				if loading && record != nil {
					value, err := relation.load(ctx, record)
					if err != nil {
						return err
					}
					local.loaded.Set(path, value)
					if _, present := getPath(state, join(base, path)); !present {
						state.Set(join(base, path), value)
					}
				}
			} else {
				scoped.where.entryScope = scoped.where.entryScope.nested(settingsOf(component))
				if err := walk(scoped, body, slots, path, address, hidden, maySubmitWhenHidden); err != nil {
					return err
				}
			}
		}

		return nil
	}
	// Each configured owner has its own scope, including same-path rows in
	// separate forms.
	for pass := range resolveLimit {
		before := state.values()
		local.related = nil
		local.associations = nil
		local.attributes = slices.Clone(p.attributes)
		if err := walk(ctx, &Schema{components: p.schema}, nil, "", fmt.Sprintf("%p/%s/persistence", ctx.subject, base), false, false); err != nil {
			return nil, err
		}
		if !p.deleting || reflect.DeepEqual(before, state.values()) {
			break
		}
		if pass == resolveLimit-1 {
			return nil, errors.New("filament: the reconstructed record's schema did not stabilize")
		}
	}
	if p.reconstruct && !p.deleting {
		here := *ctx
		here.State = state
		schema, err := p.reconstructedSchema(&here)
		if err != nil {
			return nil, err
		}
		local.schema = schema
		local.reconstruct = false
		local.attributes = slices.Clone(p.attributes)

		return local.configured(&here, record, values)
	}
	if err := local.check(); err != nil {
		return nil, err
	}
	if p.deleting {
		local.deletedState = state
	}

	return &local, nil
}

func (p *ModelPersistence[T]) reconstructedSchema(ctx *Context) ([]Component, error) {
	state := ctx.State
	for range resolveLimit {
		resolved := &tree{flags: map[int]ownFlags{}, hiddenUsing: map[int]bool{}, stale: true}
		// Keep full-root expression masking, but rebuild the item without
		// inheriting outer repeater submission opt-ins.
		if source := ctx.where.tree; source != nil {
			resolved.entries = slices.Clone(source.entries)
		}
		start := len(resolved.entries)
		if err := resolved.walk(&Schema{components: p.schema}, nil, ctx.where.container, -1, resolveMode{live: true, ctx: ctx, state: state, owner: ctx.subject, entryScope: ctx.where.entryScope}); err != nil {
			return nil, err
		}
		resolved.index()
		filled := false
		for _, index := range resolved.fieldIndexes {
			if index < start {
				continue
			}
			entry := &resolved.entries[index]
			if _, present := getPath(state, entry.path); present {
				continue
			}
			here := resolved.contextFor(ctx, index, state)
			value, err := entry.field.defaultValue(here, state)
			if err != nil {
				return nil, err
			}
			state.Set(entry.path, value)
			filled = true
		}
		if filled {
			continue
		}
		if err := resolved.checkRelationshipPaths(start); err != nil {
			return nil, err
		}
		submitted := map[int]bool{}
		excluded := map[int]bool{}
		for _, index := range resolved.fieldIndexes {
			entry := &resolved.entries[index]
			if index < start || slices.ContainsFunc(resolved.ancestors(index), func(parent int) bool { return excluded[parent] }) {
				continue
			}
			here, err := resolved.contextAround(ctx, index, state)
			if err != nil {
				return nil, err
			}
			fieldResolved, err := entry.field.resolve(here, state)
			if err != nil {
				return nil, err
			}
			participates, err := resolved.submittedAnyway(ctx, index, state, fieldResolved)
			if err != nil {
				return nil, err
			}
			if participates {
				participates, err = entry.field.submitted.resolve(here, state)
				if err != nil {
					return nil, err
				}
			}
			if !participates {
				excluded[index] = true
				continue
			}
			submitted[index] = true
		}
		indexes := []int{}
		for _, index := range resolved.roots {
			if index >= start {
				indexes = append(indexes, index)
			}
		}

		return resolved.persistenceSchema(ctx, state, indexes, submitted)
	}

	return nil, errors.New("filament: reconstructed persistence defaults kept changing the schema")
}

func ownedRelationship[T, R any](name string, collection bool) error {
	kinds := []string{"has_one", "morph_one"}
	if collection {
		kinds = []string{"has_many", "morph_many"}
	}
	for _, field := range reflect.VisibleFields(reflect.TypeFor[T]()) {
		if !strings.EqualFold(field.Name, name) && db.ColumnName(field.Name) != name {
			continue
		}
		declared, options, _ := strings.Cut(field.Tag.Get("model"), ",")
		if !slices.Contains(kinds, declared) || strings.Contains(options, "of_many=") {
			break
		}
		related := field.Type
		if related.Kind() == reflect.Pointer || related.Kind() == reflect.Slice {
			related = related.Elem()
		}
		if related == reflect.TypeFor[R]() {
			return nil
		}

		break
	}

	return fmt.Errorf("filament: %s.%s is not a relationship to %s that the component can save: a collection requires has_many or morph_many, and a layout requires has_one, morph_one, belongs_to or morph_to", reflect.TypeFor[T](), name, reflect.TypeFor[R]())
}

func persistenceSelector[T any](ctx context.Context, value any) (any, error) {
	key, err := model.KeyField(reflect.TypeFor[T]())
	if err != nil {
		return nil, err
	}
	selector := reflect.New(key.Type)
	raw, err := json.Marshal(value)
	if err != nil {
		return nil, err
	}
	if err := json.Unmarshal(raw, selector.Interface()); err != nil {
		text, ok := value.(string)
		if !ok || json.Unmarshal([]byte(text), selector.Interface()) != nil {
			return nil, wire.InvalidArguments("_record", localization.Get(ctx, "filament-forms::validation.invalid_identifier"))
		}
	}

	return selector.Elem().Interface(), nil
}

func persistenceColumn[T any](column string) (db.Field, error) {
	for _, field := range db.Fields(reflect.TypeFor[T]()) {
		if field.Column == column {
			return field, nil
		}
	}

	return db.Field{}, fmt.Errorf("filament: %s has no column %q", reflect.TypeFor[T](), column)
}

func keyColumn[T any](key reflect.StructField) string {
	for _, field := range db.Fields(reflect.TypeFor[T]()) {
		if slices.Equal(field.Index, key.Index) {
			return field.Column
		}
	}

	panic("filament: a native model key has no column")
}

func persistenceKey[T any](record *T) string {
	return selectorKey(model.Keys([]T{*record})[0])
}

func sameSelector(left, right any) bool {
	if left == nil || right == nil {
		return left == nil && right == nil
	}

	return selectorKey(left) == selectorKey(right)
}

func selectorKey(selector any) string {
	value := reflect.ValueOf(selector)
	if keys.IsScalar(value.Kind()) {
		return keys.String(value)
	}

	// Non-scalar keys such as UUIDs supply their own text representation.
	return fmt.Sprint(selector)
}

func persistenceNotFound[T any]() error {
	table := db.TableName(reflect.TypeFor[T]().Name())
	if named, ok := any(new(T)).(interface{ TableName() string }); ok {
		table = named.TableName()
	}

	return &db.NotFoundError{Table: table}
}

func rootPersistenceContext(ctx *Context) *Context {
	here := *ctx
	here.subject = nil
	here.replacements = nil
	here.Context = context.WithValue(here.Context, persistenceBoundaryKey{}, PersistenceOperation(""))

	return &here
}

type persistenceBoundaryKey struct{}
