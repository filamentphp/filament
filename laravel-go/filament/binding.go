package filamentlaravel

import (
	"errors"
	"reflect"
	"strings"
)

// Binding supplies trusted model context without filling or persisting form
// state. Use the same configuration on forms, layout components and custom
// fields. A nil Binding explicitly stops inheritance.
type Binding struct {
	model         reflect.Type
	resolverModel reflect.Type
	resolve       func(*Context) (any, error)
}

// NewBinding identifies a host model type without constructing a record.
func NewBinding[T any]() *Binding {
	return &Binding{model: reflect.TypeFor[T]()}
}

// RecordUsing resolves an existing record on the server. The callback must
// perform a scoped lookup and authorize the action before returning it.
// Errors reach the host unchanged; a nil record is a configuration error,
// never a request to create a record instead.
func (b *Binding) RecordUsing[T any](resolve func(*Context) (*T, error)) *Binding {
	b.resolverModel = reflect.TypeFor[T]()
	b.resolve = func(ctx *Context) (any, error) {
		record, err := resolve(ctx)
		if err != nil {
			return nil, err
		}
		if record == nil {
			return nil, errors.New("filament: an existing-record resolver returned nil")
		}

		return record, nil
	}

	return b
}

type bindingSetting struct {
	set   bool
	value *Binding
}

type bindingScope struct {
	model  reflect.Type
	record any
	parent *bindingScope
	// Resolver refreshes keep the scope; only explicit rebinding changes its revision.
	revision   uint64
	resolution uint64
}

type resolvedBinding struct {
	configuration    *Binding
	parent           *bindingScope
	parentVersion    uint64
	parentResolution uint64
	scope            *bindingScope
	container        string
	state            *FormState
}

func (b bindingSetting) context(ctx *Context, address string) (*Context, error) {
	if !b.set {
		return ctx, nil
	}

	here := *ctx
	here.binding = nil
	if b.value == nil {
		return &here, nil
	}

	configuration := b.value
	if configuration.resolve != nil && configuration.model != configuration.resolverModel {
		return nil, errors.New("filament: the record resolver's model does not match the binding")
	}

	var parentVersion, parentResolution uint64
	if ctx.binding != nil {
		parentVersion = ctx.binding.revision
		parentResolution = ctx.binding.resolution
	}

	var scope *bindingScope
	memo := memoOf(ctx)
	if memo != nil {
		if kept, ok := memo.bindings[address]; ok && kept.configuration.model == configuration.model {
			same := kept.configuration == configuration || kept.configuration.resolve == nil && configuration.resolve == nil
			parentSame := kept.parent == ctx.binding && kept.parentVersion == parentVersion
			containerSame := kept.container == strings.Join(ctx.where.container, ".")
			// An explicit replacement remains authoritative for this request.
			inputSame := kept.scope.revision > 0 || kept.parentResolution == parentResolution && reflect.DeepEqual(kept.state, ctx.State)
			if same && (configuration.resolve == nil || parentSame && containerSame) {
				if configuration.resolve == nil || inputSame {
					here.binding = kept.scope

					return &here, nil
				}
				scope = kept.scope
			}
		}
	}

	if scope == nil {
		scope = &bindingScope{model: configuration.model, parent: ctx.binding}
	}
	if configuration.resolve != nil {
		record, err := configuration.resolve(newContext(ctx, ctx.State))
		if err != nil {
			return nil, err
		}
		scope.record = record
		scope.resolution++
	}

	if memo != nil {
		var state *FormState
		if configuration.resolve != nil && ctx.State != nil {
			state = copyState(ctx.State)
		}
		memo.bindings[address] = resolvedBinding{
			configuration:    configuration,
			parent:           ctx.binding,
			parentVersion:    parentVersion,
			parentResolution: parentResolution,
			scope:            scope,
			container:        strings.Join(ctx.where.container, "."),
			state:            state,
		}
	}
	here.binding = scope

	return &here, nil
}

// Model returns the host model's struct type, or nil in a data-only scope.
func (c *Context) Model() reflect.Type {
	if c.binding == nil {
		return nil
	}

	return c.binding.model
}

// ParentRecord returns the immediate parent's record, such as the post owning
// a comment in a persistence callback. Every form starts a new ancestry boundary.
func (c *Context) ParentRecord[T any]() (*T, error) {
	here := *c
	here.binding = nil
	if c.binding != nil {
		here.binding = c.binding.parent
	}
	here.replacements = nil

	return here.Record[T]()
}

func recordContext[T any](ctx *Context, record *T) *Context {
	here := *ctx
	here.binding = &bindingScope{model: reflect.TypeFor[T](), record: record, parent: ctx.binding}
	if record == nil {
		here.binding.record = nil
	}
	here.replacements = nil

	return &here
}

// Record returns the nearest authorized record, or nil when none is bound.
// Asking for a different type is a developer error, not an absent record.
func (c *Context) Record[T any]() (*T, error) {
	if c.binding == nil {
		return nil, nil
	}
	if c.binding.model != reflect.TypeFor[T]() {
		return nil, errors.New("filament: the requested record type does not match the bound model")
	}

	record := c.binding.record
	if replacement, ok := c.replacements[c.binding]; ok {
		record = replacement
	}
	if record == nil {
		return nil, nil
	}

	return record.(*T), nil
}

// Rebind replaces this scope's record after application code writes it.
// Only submit handlers and writing methods may publish replacements, and
// only when they succeed. It neither persists nor clears the form's state.
func (c *Context) Rebind[T any](record *T) error {
	if c.replacements == nil {
		return errors.New("filament: records can only be rebound by a submit handler or writing method")
	}
	if c.binding == nil || c.binding.model != reflect.TypeFor[T]() || record == nil {
		return errors.New("filament: a replacement record must match the bound model")
	}

	c.replacements[c.binding] = record

	return nil
}

func (c *Context) writing() *Context {
	here := *c
	here.replacements = map[*bindingScope]any{}

	return &here
}

func (c *Context) publishBindings() func() {
	if len(c.replacements) == 0 {
		return nil
	}

	before := map[*bindingScope]bindingScope{}
	for scope, record := range c.replacements {
		before[scope] = *scope
		scope.record = record
		scope.revision++
	}
	memoOf(c).forget()

	return func() {
		for scope, previous := range before {
			*scope = previous
		}
		memoOf(c).forget()
	}
}
