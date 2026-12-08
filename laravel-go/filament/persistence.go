package filamentlaravel

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/db"
	"go.laravel.com/model"
)

// Operation is a persistence operation the application must authorize.
type Operation string

const (
	// OperationRead loads a record into state or callback context.
	OperationRead Operation = "read"
	// OperationCreate creates a new record.
	OperationCreate Operation = "create"
	// OperationUpdate updates an existing record.
	OperationUpdate Operation = "update"
	// OperationDelete removes an owned related record.
	OperationDelete Operation = "delete"
)

// Persistence maps one model in a form's opt-in persistence tree. Only
// configured attributes are loaded or written. Each Form owns its own root.
type Persistence[T any] struct {
	resolve    func(*Context) (*T, error)
	authorize  func(*Context, Operation) error
	attributes []persistenceAttribute
	related    []persistedRelation[T]
	save       func(*Context) (*T, error)
	afterSave  func(*Context) error
}

// NewPersistence configures a new root record, or an owned related model.
// Reads of existing records and writes require explicit AuthorizeUsing rules.
func NewPersistence[T any]() *Persistence[T] {
	return &Persistence[T]{}
}

// RecordUsing selects an existing root through an application-scoped lookup.
// A lookup error or nil result never becomes a request to create a record.
func (p *Persistence[T]) RecordUsing(resolve func(*Context) (*T, error)) *Persistence[T] {
	p.resolve = resolve

	return p
}

// AuthorizeUsing authorizes each operation with its existing Record, if any.
// For related models, ParentRecord supplies the immediate owner. The callback
// may run more than once and must not write data.
func (p *Persistence[T]) AuthorizeUsing(authorize func(*Context, Operation) error) *Persistence[T] {
	p.authorize = authorize

	return p
}

// Attribute maps a form state path to a native database column in both
// directions. Primary keys cannot be mapped as writable attributes.
func (p *Persistence[T]) Attribute(path, column string) *Persistence[T] {
	p.attributes = append(p.attributes, persistenceAttribute{path: path, column: column})

	return p
}

// Value supplies a server-controlled column value without exposing it in
// state. It takes a fixed value or func(*Context) (any, error), and replaces
// a mapped value of the same column, if any.
func (p *Persistence[T]) Value(column string, value any) *Persistence[T] {
	p.attributes = append(p.attributes, persistenceAttribute{column: column, value: value})

	return p
}

// HasOne loads and saves an owned singular native relationship at path.
// A submitted object creates or updates it, explicit nil deletes it after
// authorization, and an absent path leaves it unchanged.
func (p *Persistence[T]) HasOne[R any](path, relationship string, mapping *Persistence[R]) *Persistence[T] {
	p.related = append(p.related, persistedRelation[T]{
		path: path,
		check: func() error {
			if err := ownedRelationship[T, R](relationship, "has_one"); err != nil {
				return err
			}

			return mapping.checkChild()
		},
		load: func(ctx *Context, parent *T) (any, error) {
			records, err := model.Related[R](parent, relationship).Limit(1).Get(ctx)
			if err != nil || len(records) == 0 {
				return nil, err
			}

			return mapping.load(ctx, &records[0])
		},
		save: func(ctx *Context, parent *T, value any) error {
			records, err := model.Related[R](parent, relationship).Limit(1).Get(ctx)
			if err != nil {
				return err
			}
			var record *R
			if len(records) > 0 {
				record = &records[0]
			}
			if value == nil {
				if record != nil {
					return mapping.delete(ctx, record)
				}

				return nil
			}
			values, ok := value.(map[string]any)
			if !ok {
				return errors.New("filament: a singular relationship requires an object or nil")
			}
			saved, err := mapping.write(ctx, record, values, func(ctx *Context, record *R) error {
				return model.CreateRelated(ctx, parent, relationship, record)
			})
			if err != nil {
				return err
			}
			_, err = model.Related[R](parent, relationship).Find(ctx, model.Keys([]R{*saved})[0])

			return err
		},
		remove: func(ctx *Context, parent *T) error {
			records, err := model.Related[R](parent, relationship).Limit(1).Get(ctx)
			if err != nil || len(records) == 0 {
				return err
			}

			return mapping.delete(ctx, &records[0])
		},
	})

	return p
}

// HasMany loads and saves an owned native collection. _record is an untrusted
// record selector, not a repeater's browser key. Missing selectors create;
// existing ones must belong to this relationship. Omitted existing rows are
// individually authorized and deleted. An absent path leaves it unchanged.
func (p *Persistence[T]) HasMany[R any](path, relationship string, mapping *Persistence[R]) *Persistence[T] {
	p.related = append(p.related, persistedRelation[T]{
		path: path,
		check: func() error {
			if err := ownedRelationship[T, R](relationship, "has_many"); err != nil {
				return err
			}

			return mapping.checkChild()
		},
		load: func(ctx *Context, parent *T) (any, error) {
			key, err := model.KeyField(reflect.TypeFor[R]())
			if err != nil {
				return nil, err
			}
			column := keyColumn[R](key)
			records, err := model.Related[R](parent, relationship).OrderBy(column).Get(ctx)
			if err != nil {
				return nil, err
			}
			values := make([]any, 0, len(records))
			for index := range records {
				attributes, err := mapping.load(ctx, &records[index])
				if err != nil {
					return nil, err
				}
				attributes["_record"] = model.Keys(records[index : index+1])[0]
				values = append(values, attributes)
			}

			return values, nil
		},
		save: func(ctx *Context, parent *T, value any) error {
			items, ok := value.([]any)
			if !ok {
				return errors.New("filament: a collection relationship requires a list")
			}
			retained := map[string]bool{}
			for _, item := range items {
				values, ok := item.(map[string]any)
				if !ok {
					return errors.New("filament: a related item requires an object")
				}
				values = maps.Clone(values)
				selected := values["_record"]
				delete(values, "_record")
				var record *R
				if selected != nil {
					selector, err := persistenceSelector[R](selected)
					if err != nil {
						return err
					}
					found, err := model.Related[R](parent, relationship).Find(ctx, selector)
					if err != nil {
						return err
					}
					key := persistenceKey(&found)
					if retained[key] {
						return invalidArguments("_record", "A record may only appear once.")
					}
					retained[key] = true
					record = &found
				}
				saved, err := mapping.write(ctx, record, values, func(ctx *Context, record *R) error {
					return model.CreateRelated(ctx, parent, relationship, record)
				})
				if err != nil {
					return err
				}
				if _, err := model.Related[R](parent, relationship).Find(ctx, model.Keys([]R{*saved})[0]); err != nil {
					return err
				}
				retained[persistenceKey(saved)] = true
			}
			records, err := model.Related[R](parent, relationship).Get(ctx)
			if err != nil {
				return err
			}
			for index := range records {
				if !retained[persistenceKey(&records[index])] {
					if err := mapping.delete(ctx, &records[index]); err != nil {
						return err
					}
				}
			}

			return nil
		},
		remove: func(ctx *Context, parent *T) error {
			records, err := model.Related[R](parent, relationship).Get(ctx)
			if err != nil {
				return err
			}
			for index := range records {
				if err := mapping.delete(ctx, &records[index]); err != nil {
					return err
				}
			}

			return nil
		},
	})

	return p
}

// Save replaces this model's native write while retaining authorization,
// the transaction and related writes. The callback must return the saved
// model and maintain its owning relationship when creating it.
func (p *Persistence[T]) Save[V any](save func(*Context, V) (*T, error)) *Persistence[T] {
	p.save = func(ctx *Context) (*T, error) {
		var input V
		if err := ctx.State.decode(&input); err != nil {
			return nil, fmt.Errorf("filament: the persistence input doesn't fit its handler: %w", err)
		}

		return save(ctx, input)
	}

	return p
}

// AfterSave runs after a root transaction commits with its saved Record
// available. Use it for a server-session or edit-route continuation. An error
// here cannot roll back committed data. Related mappings cannot use this hook.
func (p *Persistence[T]) AfterSave(callback func(*Context) error) *Persistence[T] {
	p.afterSave = callback

	return p
}

func (p *Persistence[T]) form() *persistentForm {
	binding := NewBinding[T]()
	if p.resolve != nil {
		binding.RecordUsing(func(ctx *Context) (*T, error) {
			record, err := p.resolve(ctx)
			if err != nil {
				return nil, err
			}
			if record == nil {
				return nil, errors.New("filament: an existing-record resolver returned nil")
			}
			if err := p.authorizeRecord(recordContext(rootPersistenceContext(ctx), record), OperationRead); err != nil {
				return nil, err
			}

			return record, nil
		})
	}

	return &persistentForm{
		binding: binding,
		check:   p.check,
		load: func(ctx *Context) (any, error) {
			if err := p.check(); err != nil {
				return nil, err
			}
			record, err := ctx.Record[T]()
			if err != nil || record == nil {
				return nil, err
			}

			return p.load(rootPersistenceContext(ctx), record)
		},
		save: func(ctx *Context) error {
			if err := p.check(); err != nil {
				return err
			}
			record, err := ctx.Record[T]()
			if err != nil {
				return err
			}
			saved, err := db.TransactionValue(ctx, func(transaction context.Context) (*T, error) {
				here := *rootPersistenceContext(ctx)
				here.Context = transaction

				saved, err := p.write(&here, record, ctx.State, func(ctx *Context, record *T) error {
					return model.Create(ctx, record)
				})
				if err != nil {
					return nil, err
				}
				if p.afterSave != nil {
					after := *recordContext(rootPersistenceContext(ctx), saved)
					if err := db.AfterCommit(transaction, func(committed context.Context) error {
						after.Context = committed
						return p.afterSave(&after)
					}); err != nil {
						return nil, err
					}
				}

				return saved, nil
			})
			if err != nil {
				return err
			}
			if err := ctx.Rebind(saved); err != nil {
				return err
			}

			return nil
		},
	}
}

func (p *Persistence[T]) check() error {
	if p.authorize == nil {
		return errors.New("filament: persistence requires explicit authorization")
	}
	key, err := model.KeyField(reflect.TypeFor[T]())
	if err != nil {
		return err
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
	for _, relation := range p.related {
		if err := relation.check(); err != nil {
			return err
		}
	}

	return nil
}

func (p *Persistence[T]) checkChild() error {
	if p.resolve != nil || p.afterSave != nil {
		return errors.New("filament: related persistence cannot configure a root resolver or AfterSave hook")
	}

	return p.check()
}

func (p *Persistence[T]) load(parent *Context, record *T) (map[string]any, error) {
	if err := p.check(); err != nil {
		return nil, err
	}
	ctx := recordContext(parent, record)
	if err := p.authorizeRecord(ctx, OperationRead); err != nil {
		return nil, err
	}
	values := FormState{}
	for _, attribute := range p.attributes {
		if attribute.path != "" {
			field, err := persistenceColumn[T](attribute.column)
			if err != nil {
				return nil, err
			}
			values.Set(attribute.path, field.Value(reflect.ValueOf(record).Elem()).Interface())
		}
	}
	for _, relation := range p.related {
		value, err := relation.load(ctx, record)
		if err != nil {
			return nil, err
		}
		values.Set(relation.path, value)
	}

	return values, nil
}

func (p *Persistence[T]) write(parent *Context, record *T, values FormState, create func(*Context, *T) error) (*T, error) {
	if err := p.check(); err != nil {
		return nil, err
	}
	ctx := recordContext(newContext(parent, values), record)
	operation := OperationCreate
	if record != nil {
		operation = OperationUpdate
	}
	if err := p.authorizeRecord(ctx, operation); err != nil {
		return nil, err
	}
	var saved *T
	if p.save != nil {
		var err error
		saved, err = p.save(ctx)
		if err != nil {
			return nil, err
		}
		if saved == nil {
			return nil, errors.New("filament: a persistence handler returned nil")
		}
	} else {
		var target T
		if record != nil {
			target = *record
		}
		updates := db.Values{}
		// Trusted values run last, so browser input cannot replace them.
		for _, serverOnly := range []bool{false, true} {
			for _, attribute := range p.attributes {
				if (attribute.path == "") != serverOnly {
					continue
				}
				value, present := getPath(values, attribute.path)
				if serverOnly {
					value, present = attribute.value, true
					if callback, ok := value.(func(*Context) (any, error)); ok {
						var err error
						value, err = callback(ctx)
						if err != nil {
							return nil, err
						}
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
					return nil, invalidArguments(attribute.path, "The value has an invalid type.")
				}
				raw, err := json.Marshal(value)
				if err != nil {
					return nil, err
				}
				if err := json.Unmarshal(raw, destination.Interface()); err != nil {
					return nil, invalidArguments(attribute.path, "The value has an invalid type.")
				}
				updates[attribute.column] = destination.Elem().Interface()
				if record == nil {
					field.Value(reflect.ValueOf(&target).Elem()).Set(destination.Elem())
				}
			}
		}
		var err error
		if record == nil {
			err = create(ctx, &target)
		} else {
			err = model.Update(ctx, &target, updates)
		}
		if err != nil {
			return nil, err
		}
		saved = &target
	}
	ctx = recordContext(newContext(parent, values), saved)
	for _, relation := range p.related {
		if value, present := getPath(values, relation.path); present {
			if err := relation.save(ctx, saved, value); err != nil {
				return nil, err
			}
		}
	}

	return saved, nil
}

func (p *Persistence[T]) delete(parent *Context, record *T) error {
	if err := p.check(); err != nil {
		return err
	}
	ctx := recordContext(parent, record)
	if err := p.authorizeRecord(ctx, OperationDelete); err != nil {
		return err
	}
	for _, relation := range p.related {
		if err := relation.remove(ctx, record); err != nil {
			return err
		}
	}

	return model.Delete(ctx, record)
}

func (p *Persistence[T]) authorizeRecord(ctx *Context, operation Operation) error {
	if p.authorize == nil {
		return errors.New("filament: persistence requires explicit authorization")
	}

	return p.authorize(ctx, operation)
}

type persistentForm struct {
	binding *Binding
	check   func() error
	load    func(*Context) (any, error)
	save    func(*Context) error
}

type persistenceAttribute struct {
	path   string
	column string
	value  any
}

type persistedRelation[T any] struct {
	path   string
	check  func() error
	load   func(*Context, *T) (any, error)
	save   func(*Context, *T, any) error
	remove func(*Context, *T) error
}

func ownedRelationship[T, R any](name, kind string) error {
	for _, field := range reflect.VisibleFields(reflect.TypeFor[T]()) {
		if !strings.EqualFold(field.Name, name) && db.ColumnName(field.Name) != name {
			continue
		}
		declared, options, _ := strings.Cut(field.Tag.Get("model"), ",")
		if declared != kind || strings.Contains(options, "of_many=") {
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

	return fmt.Errorf("filament: %s.%s is not an owned %s relationship of %s", reflect.TypeFor[T](), name, kind, reflect.TypeFor[R]())
}

func persistenceSelector[T any](value any) (any, error) {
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
			return nil, invalidArguments("_record", "The record identifier is invalid.")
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
	return fmt.Sprint(model.Keys([]T{*record})[0])
}

func rootPersistenceContext(ctx *Context) *Context {
	here := *ctx
	here.binding = nil
	here.replacements = nil

	return &here
}
