package filament

import (
	"context"
	"errors"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/validation"
)

// HasAttribute is a case of a typed string constant that describes one field
// of a record, such as an order's total, with its [Attribute].
type HasAttribute interface {
	Attribute() *Attribute
}

// ResourceAttribute is an [Attribute] or [AttributeGroup] on a resource.
type ResourceAttribute interface {
	Name() string
	members(context.Context, bool) ([]*Attribute, bool, error)
}

// Attribute describes a field independently of the record that holds it.
type Attribute struct {
	name          string
	readable      func(context.Context) (bool, error)
	readableUsing bool
	sortable      func(context.Context) (bool, error)
	searchable    func(context.Context) (bool, error)
	label         *Prop[string]
	description   *Prop[string]
	rules         []attributeRules
	options       *Prop[[]SelectOption]
	dependencies  []string
	view          func(*Context) error
	update        func(*Context) error
	// The case's view decision also applies to resource reads.
	attributeCase HasAttribute
}

type attributeRules struct {
	rules     Prop[[]validation.Rule]
	condition Prop[bool]
}

// NewAttribute returns a readable column that callers can't sort by yet.
func NewAttribute(name string) *Attribute {
	return &Attribute{name: name}
}

// NewAttributeFromAttribute keeps a case's settings and access decisions when
// adding it to a resource or attribute group. Overrides affect only this copy.
func NewAttributeFromAttribute(attributeCase HasAttribute) *Attribute {
	attribute := *attributeCase.Attribute()
	attribute.attributeCase = attributeCase
	// A local check can further restrict the case, never replace it.
	attribute.view = nil
	attribute.update = nil

	return &attribute
}

func attributesFromCases(cases []HasAttribute) []ResourceAttribute {
	attributes := make([]ResourceAttribute, len(cases))
	for index, attributeCase := range cases {
		attributes[index] = NewAttributeFromAttribute(attributeCase)
	}

	return attributes
}

// Name returns the field's name.
func (a *Attribute) Name() string { return a.name }

// Label replaces the field's display name.
func (a *Attribute) Label[V string | func(*Context) (string, error) | Expression[string]](label V) *Attribute {
	a.label = new(NewProp[string](label))

	return a
}

// GetLabel returns nil when no label was set.
func (a *Attribute) GetLabel(ctx *Context) (*string, error) {
	return attributeText(ctx, a.label)
}

// Description sets additional information about the field.
func (a *Attribute) Description[V string | func(*Context) (string, error)](description V) *Attribute {
	a.description = new(NewProp[string](description))

	return a
}

// GetDescription returns nil when no description was set.
func (a *Attribute) GetDescription(ctx *Context) (*string, error) {
	return attributeText(ctx, a.description)
}

// Rules adds Laravel validation rules without running them.
func (a *Attribute) Rules[V []validation.Rule | func(*Context) ([]validation.Rule, error)](rules V) *Attribute {
	return a.RulesWhen(rules, true)
}

// RulesWhen adds rules only when the condition holds.
func (a *Attribute) RulesWhen[V []validation.Rule | func(*Context) ([]validation.Rule, error), C bool | func(*Context) (bool, error) | Expression[bool]](rules V, condition C) *Attribute {
	setting := NewProp[[]validation.Rule](rules)
	setting.value = slices.Clone(setting.value)
	a.rules = append(a.rules, attributeRules{setting, NewProp[bool](condition)})

	return a
}

// GetRules resolves the rules in declaration order.
func (a *Attribute) GetRules(ctx *Context) ([]validation.Rule, error) {
	var rules []validation.Rule
	for _, setting := range a.rules {
		enabled, err := setting.condition.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if !enabled {
			continue
		}
		resolved, err := setting.rules.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		rules = append(rules, resolved...)
	}

	return rules, nil
}

// DependsOn replaces the names of the fields this attribute depends on.
func (a *Attribute) DependsOn[V ~string](fields ...V) *Attribute {
	a.dependencies = make([]string, len(fields))
	for index, field := range fields {
		a.dependencies[index] = string(field)
	}

	return a
}

// Dependencies returns the names supplied to [Attribute.DependsOn].
func (a *Attribute) Dependencies() []string { return slices.Clone(a.dependencies) }

// Type returns the field's non-pointer type, or nil for an unknown field.
func (a *Attribute) Type(record any) reflect.Type {
	field := a.fieldType(record)
	for field != nil && field.Kind() == reflect.Pointer {
		field = field.Elem()
	}

	return field
}

// IsNullable reports whether the field can hold nil and whether it was found.
func (a *Attribute) IsNullable(record any) (nullable, found bool) {
	field := a.fieldType(record)
	if field == nil {
		return false, false
	}
	switch field.Kind() {
	case reflect.Pointer, reflect.Map, reflect.Slice, reflect.Interface, reflect.Func, reflect.Chan, reflect.UnsafePointer:
		return true, true
	}

	return false, true
}

// Options overrides the field type's options with the same choices a select accepts.
func (a *Attribute) Options[V SelectOptionSetting](options V) *Attribute {
	a.options = new(NewSelectOptionsProp(options))

	return a
}

// WithoutOptions restores inference from the field type.
func (a *Attribute) WithoutOptions() *Attribute {
	a.options = nil

	return a
}

// GetOptions uses the field type's Options method on its zero value unless overridden.
func (a *Attribute) GetOptions(ctx *Context, record any) ([]SelectOption, error) {
	var options []SelectOption
	if a.options != nil {
		var err error
		options, err = a.options.Resolve(ctx)
		if err != nil {
			return nil, err
		}
	} else {
		options = fieldOptions(a.Type(record))
	}

	return resolveSelectOptions(ctx, options), nil
}

// Display components only need typed keys. Never execute a form's options
// callback or expression to render a read-only value.
func (a *Attribute) displayOptions(field reflect.Type) []SelectOption {
	if a.options != nil {
		return a.options.value
	}

	return fieldOptions(field)
}

func fieldOptions(field reflect.Type) []SelectOption {
	if field == nil {
		return nil
	}
	for field.Kind() == reflect.Pointer {
		field = field.Elem()
	}
	if provider, ok := reflect.Zero(field).Interface().(interface{ Options() []SelectOption }); ok {
		return provider.Options()
	}

	return nil
}

// AuthorizeView sets the check for reading this field on the current subject.
func (a *Attribute) AuthorizeView(authorize func(*Context) error) *Attribute {
	a.view = authorize

	return a
}

// AuthorizeUpdate sets the update decision independently of [Attribute.AuthorizeView].
func (a *Attribute) AuthorizeUpdate(authorize func(*Context) error) *Attribute {
	a.update = authorize

	return a
}

// ViewAuthorization returns the view decision for record, such as an *Order,
// or for no record when it's nil, allowing access by default. The check gets
// record as its context's subject.
func (a *Attribute) ViewAuthorization(ctx context.Context, record any) error {
	subject := recordSubject(record, nil)
	if a.attributeCase != nil {
		if err := authorizeAttribute(ctx, a.attributeCase.Attribute().view, subject); err != nil {
			return err
		}
	}

	return authorizeAttribute(ctx, a.view, subject)
}

// UpdateAuthorization returns the update decision for record, as
// [Attribute.ViewAuthorization] does.
func (a *Attribute) UpdateAuthorization(ctx context.Context, record any) error {
	subject := recordSubject(record, nil)
	if a.attributeCase != nil {
		if err := authorizeAttribute(ctx, a.attributeCase.Attribute().update, subject); err != nil {
			return err
		}
	}

	return authorizeAttribute(ctx, a.update, subject)
}

// authorizeAttribute runs an attribute's check with subject, which holds the
// record or is nil without one, and the form state of ctx, if any.
func authorizeAttribute(ctx context.Context, authorize func(*Context) error, subject *subjectScope) error {
	if authorize == nil {
		return nil
	}
	var state *FormState
	if parent, ok := ctx.(*Context); ok {
		state = parent.State
	}
	here := newContext(ctx, state)
	here.subject = subject

	return authorize(here)
}

// recordSubject returns a subject that holds record, a pointer such as an
// *Order or a value to copy, or nil for no record.
func recordSubject(record any, parent *subjectScope) *subjectScope {
	value := reflect.ValueOf(record)
	if !value.IsValid() || value.Kind() == reflect.Pointer && value.IsNil() {
		return nil
	}
	if value.Kind() != reflect.Pointer {
		pointer := reflect.New(value.Type())
		pointer.Elem().Set(value)
		value = pointer
	}

	return &subjectScope{subjectType: value.Type().Elem(), instance: value.Interface(), parent: parent}
}

// attributeDenial returns the denial of the view decision, or with update the
// update decision, of attributeCase's attribute for subject, or nil when it
// allows access or there's no case. Other errors are failures.
func attributeDenial(ctx context.Context, attributeCase HasAttribute, update bool, subject *subjectScope) (denial, err error) {
	if attributeCase == nil {
		return nil, nil
	}
	attribute := attributeCase.Attribute()
	authorize := attribute.view
	if update {
		authorize = attribute.update
	}
	err = authorizeAttribute(ctx, authorize, subject)
	if _, denied := errors.AsType[*auth.Denial](err); denied {
		return err, nil
	}

	return nil, err
}

// componentAttributeDenial returns attributeDenial for the record a
// component's context ctx is for: its subject, or the record a resource's
// display subject reads.
func componentAttributeDenial(ctx context.Context, attributeCase HasAttribute, update bool) (denial, err error) {
	if attributeCase == nil {
		return nil, nil
	}
	if pivot, ok := attributeCase.(pivotAttribute); ok {
		return pivotDenial(ctx, pivot, update)
	}
	var subject *subjectScope
	if here, ok := ctx.(*Context); ok && here.subject != nil {
		instance := here.subjectInstance()
		if display, ok := instance.(*displaySubject); ok {
			if instance, err = display.record(here); err != nil {
				return nil, err
			}
		}
		subject = recordSubject(instance, here.subject.parent)
	}

	return attributeDenial(ctx, attributeCase, update, subject)
}

// Readable controls whether this caller may read, filter or sort by the column.
func (a *Attribute) Readable[V bool | func(context.Context) (bool, error)](condition V) *Attribute {
	a.readable = resourceSetting[bool](condition)
	_, a.readableUsing = any(condition).(func(context.Context) (bool, error))

	return a
}

// Sortable allows callers to request this column as a sort.
func (a *Attribute) Sortable[V bool | func(context.Context) (bool, error)](condition V) *Attribute {
	a.sortable = resourceSetting[bool](condition)

	return a
}

// IsSortable reports whether the caller may sort by the field.
func (a *Attribute) IsSortable(ctx context.Context) (bool, error) {
	if a.sortable == nil {
		return false, nil
	}

	return a.sortable(ctx)
}

// Searchable includes this field in the default global search for lists.
func (a *Attribute) Searchable[V bool | func(context.Context) (bool, error)](condition V) *Attribute {
	a.searchable = resourceSetting[bool](condition)

	return a
}

// IsSearchable reports whether the field is marked searchable for the caller.
func (a *Attribute) IsSearchable(ctx context.Context) (bool, error) {
	if a.searchable == nil {
		return false, nil
	}

	return a.searchable(ctx)
}

func (a *Attribute) checksView() bool {
	return a != nil && (a.view != nil || a.attributeCase != nil && a.attributeCase.Attribute().view != nil)
}

func (a *Attribute) fieldType(record any) reflect.Type {
	recordType := reflect.TypeOf(record)
	for recordType != nil && recordType.Kind() == reflect.Pointer {
		recordType = recordType.Elem()
	}
	if recordType != nil && recordType.Kind() == reflect.Struct {
		for _, field := range db.Fields(recordType) {
			if field.Column == a.name {
				return recordType.FieldByIndex(field.Index).Type
			}
		}
	}

	return nil
}

func (a *Attribute) members(context.Context, bool) ([]*Attribute, bool, error) {
	return []*Attribute{a}, true, nil
}

// FromAttribute returns the component newComponent makes with the case's
// name, with the attribute's settings copied through the field, column or
// entry base it embeds, and keeps the case for AttributeCase. A custom
// component's constructor uses it as the built-in ones do:
//
//	import "github.com/filamentphp/filament-laravel-go"
//
//	func NewRatingFromAttribute(attributeCase filament.HasAttribute) *Rating {
//		return filament.FromAttribute(attributeCase, NewRating)
//	}
func FromAttribute[C interface {
	fromAttribute(HasAttribute, *Attribute)
}](attributeCase HasAttribute, newComponent func(name string) C,
) C {
	attribute := attributeCase.Attribute()
	component := newComponent(attribute.Name())
	component.fromAttribute(attributeCase, attribute)

	return component
}

func init() {
	fields.DisplayOptions = func(attribute any, subject reflect.Type) any {
		definition := attribute.(*Attribute)
		var field reflect.Type
		if definition.options == nil && subject != nil {
			field = definition.Type(reflect.New(subject).Interface())
		}

		return definition.displayOptions(field)
	}
	fields.PivotOptions = func(attribute any) any {
		if attribute.(*Attribute).options == nil {
			return nil
		}

		return fields.AttributeOptions(attribute)
	}
	fields.AttributeOptions = func(attribute any) any {
		options := attribute.(*Attribute).options
		switch {
		case options == nil:
			// Infer the options from the field type of each request's subject.
			return func(ctx *Context) ([]SelectOption, error) {
				subject := ctx.SubjectType()
				if subject == nil {
					return []SelectOption{}, nil
				}
				inferred, err := attribute.(*Attribute).GetOptions(ctx, reflect.New(subject).Interface())
				if inferred == nil {
					inferred = []SelectOption{}
				}

				return inferred, err
			}
		case options.using != nil:
			return options.using
		case options.expr != nil:
			return Expression[[]SelectOption]{options.expr}
		}

		return cloneSelectOptions(options.value)
	}
	fields.AttributeLabel = func(attribute any) (string, bool) {
		if label := attribute.(*Attribute).label; label != nil {
			return label.Value()
		}

		return "", false
	}
}

func attributeText(ctx *Context, setting *Prop[string]) (*string, error) {
	if setting == nil {
		return nil, nil
	}
	text, err := setting.Resolve(ctx)

	return &text, err
}

// AttributeGroup adds a shared readability check without nesting the values.
type AttributeGroup struct {
	name          string
	readable      func(context.Context) (bool, error)
	readableUsing bool
	attributes    []*Attribute
}

// NewAttributeGroup returns an empty group.
func NewAttributeGroup(name string) *AttributeGroup {
	return &AttributeGroup{name: name}
}

// Name returns the group's name.
func (g *AttributeGroup) Name() string { return g.name }

// Readable adds a check that must pass before each member's own check.
func (g *AttributeGroup) Readable[V bool | func(context.Context) (bool, error)](condition V) *AttributeGroup {
	g.readable = resourceSetting[bool](condition)
	_, g.readableUsing = any(condition).(func(context.Context) (bool, error))

	return g
}

// Attributes replaces the group's members.
func (g *AttributeGroup) Attributes(attributes ...*Attribute) *AttributeGroup {
	g.attributes = slices.Clone(attributes)

	return g
}

func (g *AttributeGroup) members(ctx context.Context, read bool) ([]*Attribute, bool, error) {
	if !read {
		return g.attributes, true, nil
	}
	allowed, err := isReadable(ctx, g.readable, g.readableUsing)

	return g.attributes, allowed, err
}

// isReadable runs a readable setting, except that while inspection lists the
// attributes a read may return, a callback counts as readable without running.
func isReadable(ctx context.Context, readable func(context.Context) (bool, error), using bool) (bool, error) {
	if readable == nil {
		return true, nil
	}
	if using && ctx.Value(inspectingReadability{}) != nil {
		return true, nil
	}

	return readable(ctx)
}

type inspectingReadability struct{}
