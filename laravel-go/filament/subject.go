package filament

import (
	"errors"
	"reflect"
	"strings"
)

// Subject supplies a trusted type and optional object without filling or persisting form
// state. Use the same configuration on schemas, forms, layout components and custom
// fields. A nil Subject explicitly stops inheritance.
type Subject struct {
	subjectType  reflect.Type
	resolverType reflect.Type
	resolve      func(*Context) (any, error)
	fixed        bool
	view         *displaySubject
}

// NewSubject identifies a native type without constructing an instance.
func NewSubject[T any]() *Subject {
	return &Subject{subjectType: reflect.TypeFor[T]()}
}

// NewMapSubject snapshots values for entries to read by name. Use
// [Subject.ResolveUsing] on a map subject for request-specific values instead.
func NewMapSubject(values map[string]any) *Subject {
	snapshot := cloneValue(values).(map[string]any)
	subject := NewSubject[map[string]any]().ResolveUsing(func(*Context) (*map[string]any, error) {
		return &snapshot, nil
	})
	subject.fixed = true

	return subject
}

// ResolveUsing resolves an existing instance on the server. The callback must
// perform a scoped lookup and authorize the action before returning it.
// Errors reach the host unchanged; a nil instance is a configuration error,
// never a request to create an instance instead.
func (s *Subject) ResolveUsing[T any](resolve func(ctx *Context) (*T, error)) *Subject {
	s.fixed = false
	s.resolverType = reflect.TypeFor[T]()
	s.resolve = func(ctx *Context) (any, error) {
		instance, err := resolve(ctx)
		if err != nil {
			return nil, err
		}
		if instance == nil {
			return nil, errors.New("filament: an existing-instance resolver returned nil")
		}

		return instance, nil
	}

	return s
}

// requireSubject returns subject, and panics for nil, which WithoutSubject
// replaces.
func requireSubject(subject *Subject) *Subject {
	if subject == nil {
		panic("filament: Subject takes a subject, not nil; use WithoutSubject to clear the inherited one")
	}

	return subject
}

type subjectSetting struct {
	set   bool
	value *Subject
	// authorize checks each instance the resolver returns, such as a
	// persistent form's read access to its root record.
	authorize func(*Context, any) error
}

type subjectScope struct {
	subjectType        reflect.Type
	instance           any
	parent             *subjectScope
	resource           ResourceReader
	explicitConnection bool
	view               *displaySubject
	// A projected resource keeps its declared column types, but exposes only the scoped map.
	modelType reflect.Type
	// Resolver refreshes keep the scope; only explicit subject replacement changes its revision.
	revision   uint64
	resolution uint64
}

type resolvedSubject struct {
	configuration    *Subject
	parent           *subjectScope
	parentVersion    uint64
	parentResolution uint64
	scope            *subjectScope
	container        string
	state            *FormState
}

func (s subjectSetting) context(ctx *Context, address string) (*Context, error) {
	if !s.set {
		return ctx, nil
	}

	here := *ctx
	here.subject = nil
	if s.value == nil {
		return &here, nil
	}

	configuration := s.value
	if configuration.resolve != nil && configuration.subjectType != configuration.resolverType {
		return nil, errors.New("filament: the instance resolver's type does not match the subject")
	}

	var parentVersion, parentResolution uint64
	if ctx.subject != nil {
		parentVersion = ctx.subject.revision
		parentResolution = ctx.subject.resolution
	}

	var scope *subjectScope
	memo := memoOf(ctx)
	if memo != nil {
		if kept, ok := memo.subjects[address]; ok && kept.configuration.subjectType == configuration.subjectType {
			// A type-only child belongs to its parent scope, but does not
			// depend on which instance is bound there.
			typeOnly := kept.configuration.resolve == nil && configuration.resolve == nil
			sameScope := kept.parent == ctx.subject && kept.container == strings.Join(ctx.where.container, ".")
			if sameScope && (typeOnly || kept.configuration == configuration && kept.parentVersion == parentVersion) {
				// An explicit replacement remains authoritative for this request.
				if typeOnly || kept.scope.revision > 0 || kept.parentResolution == parentResolution && kept.state.sameValues(ctx.State) {
					here.subject = kept.scope

					return &here, nil
				}
				scope = kept.scope
			}
		}
	}

	if scope == nil {
		scope = &subjectScope{subjectType: configuration.subjectType, parent: ctx.subject, view: configuration.view}
	}
	if configuration.resolve != nil {
		resolving := newContext(ctx, ctx.State)
		instance, err := configuration.resolve(resolving)
		if err != nil {
			return nil, err
		}
		if s.authorize != nil {
			if err := s.authorize(resolving, instance); err != nil {
				return nil, err
			}
		}
		scope.instance = instance
		scope.resolution++
	}

	if memo != nil {
		var state *FormState
		if configuration.resolve != nil && ctx.State != nil {
			state = copyState(ctx.State)
		}
		memo.subjects[address] = resolvedSubject{
			configuration:    configuration,
			parent:           ctx.subject,
			parentVersion:    parentVersion,
			parentResolution: parentResolution,
			scope:            scope,
			container:        strings.Join(ctx.where.container, "."),
			state:            state,
		}
	}
	here.subject = scope

	return &here, nil
}

// SubjectType returns the native type, or nil in a data-only scope.
func (c *Context) SubjectType() reflect.Type {
	if c.subject == nil {
		return nil
	}

	return c.subject.subjectType
}

// ParentSubject returns the immediate parent's instance, such as the post owning
// a comment in a persistence callback. Every form starts a new ancestry boundary.
func (c *Context) ParentSubject[T any]() (*T, error) {
	here := *c
	here.subject = nil
	if c.subject != nil {
		here.subject = c.subject.parent
	}
	here.replacements = nil

	return here.Subject[T]()
}

func recordContext[T any](ctx *Context, instance *T) *Context {
	here := *ctx
	here.subject = &subjectScope{subjectType: reflect.TypeFor[T](), instance: instance, parent: ctx.subject}
	if instance == nil {
		here.subject.instance = nil
	}
	here.replacements = nil

	return &here
}

// Subject returns the nearest resolved instance, or nil when none is bound.
// Asking for a different type is a developer error, not an absent instance.
// A map[string]any subject is copied so callbacks cannot mutate the snapshot.
func (c *Context) Subject[T any]() (*T, error) {
	if c.subject == nil {
		return nil, nil
	}
	if c.subject.subjectType != reflect.TypeFor[T]() {
		return nil, errors.New("filament: the requested instance type does not match the subject type")
	}

	instance := c.subjectInstance()
	if instance == nil {
		return nil, nil
	}
	if _, ok := instance.(*map[string]any); ok {
		instance = cloneValue(instance)
	}

	return instance.(*T), nil
}

func (c *Context) subjectInstance() any {
	if c.subject == nil {
		return nil
	}
	if replacement, ok := c.replacements[c.subject]; ok {
		return replacement
	}

	return c.subject.instance
}

// ReplaceSubject replaces this scope's instance after application code writes it.
// Only submit handlers and writing methods may publish replacements, and
// only when they succeed. It neither persists nor clears the form's state.
func (c *Context) ReplaceSubject[T any](instance *T) error {
	if c.replacements == nil {
		return errors.New("filament: subjects can only be replaced by a submit handler or writing method")
	}
	if c.subject == nil || c.subject.subjectType != reflect.TypeFor[T]() || instance == nil {
		return errors.New("filament: a replacement instance must match the subject type")
	}

	c.replacements[c.subject] = instance

	return nil
}

func (c *Context) writing() *Context {
	here := *c
	here.replacements = map[*subjectScope]any{}

	return &here
}

func (c *Context) publishSubjects() func() {
	if len(c.replacements) == 0 {
		return nil
	}

	before := map[*subjectScope]subjectScope{}
	for scope, instance := range c.replacements {
		before[scope] = *scope
		scope.instance = instance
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
