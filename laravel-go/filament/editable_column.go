package filament

import (
	"encoding/json"
	"errors"
	"maps"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/validation"
)

type editableColumn interface {
	Column
	canRead(ctx *Context, record Record) (bool, error)
	editableProps(ctx *Context, editor *tableEditor, props map[string]any) error
	updateState(ctx *Context, editor *tableEditor, current, input any) error
	validateField() error
	prepareCells(cells []preparedCell) error
	searchesOptions() bool
	searchOptions(ctx *Context, editor *tableEditor, current any, arguments map[string]any) (any, error)
}

// EditableColumnBase uses a form field to display, validate and submit one cell.
// State is the type the field submits after validation.
type EditableColumnBase[Self, State any] struct {
	columnCore[Self]
	field                 Field
	disabled              Prop[bool]
	authorize             func(*Context) error
	tooltip               *Prop[string]
	before, update, after func(*Context, State) error
	// fieldProps are the field's own props each cell sends, and
	// fieldMethods the field's methods searchTableColumnOptions may run, in
	// order of preference.
	fieldProps, fieldMethods []string
}

func init() {
	fields.EditableCellField = func(column any, props, methods []string) {
		column.(interface{ useCellField(props, methods []string) }).useCellField(props, methods)
	}
}

func (c *EditableColumnBase[Self, State]) useCellField(props, methods []string) {
	c.fieldProps, c.fieldMethods = slices.Clone(props), slices.Clone(methods)
}

// NewEditableColumnBase binds the cell to the named attribute. A dotted name
// is a relationship, not a form state path.
func NewEditableColumnBase[State, Self any, F Field](self Self, kind, name string, makeField func(string) F) EditableColumnBase[Self, State] {
	base := NewColumnBase(self, kind, name)
	if strings.Contains(name, ".") {
		name = "value"
	}
	field := makeField(name)
	field.base().label = base.settings.label

	return EditableColumnBase[Self, State]{columnCore: base.columnCore, field: field}
}

// Label changes both the column heading and the default validation label.
func (c *EditableColumnBase[Self, State]) Label[V textSetting](label V) Self {
	c.columnCore.Label(label)
	c.field.base().label = c.settings.label

	return c.self
}

// Disabled prevents editing even when the caller has permission.
func (c *EditableColumnBase[Self, State]) Disabled[V flagSetting](condition V) Self {
	c.disabled = NewProp[bool](condition)

	return c.self
}

// Authorize adds a decision to the resource and attribute checks. Return an
// auth.Denial to disable editing, or another error to fail the request.
func (c *EditableColumnBase[Self, State]) Authorize[V bool | func(*Context) error | func(*Context) (bool, error)](decision V) Self {
	switch value := any(decision).(type) {
	case bool:
		c.authorize = func(*Context) error { return auth.Allow(value) }
	case func(*Context) error:
		if value == nil {
			panic("filament: use WithoutAuthorize to remove the column authorization")
		}
		c.authorize = value
	case func(*Context) (bool, error):
		allowed := NewProp[bool](value)
		c.authorize = func(ctx *Context) error {
			ok, err := allowed.Resolve(ctx)
			if err != nil {
				return err
			}

			return auth.Allow(ok)
		}
	}

	return c.self
}

// WithoutAuthorize removes only the column's own authorization check.
func (c *EditableColumnBase[Self, State]) WithoutAuthorize() Self {
	c.authorize = nil

	return c.self
}

// Rules adds rules to the field's checks and any rules from its attribute.
func (c *EditableColumnBase[Self, State]) Rules[V []validation.Rule | func(*Context) ([]validation.Rule, error)](rules V) Self {
	setting := NewProp[[]validation.Rule](rules)
	if fixedRules, ok := setting.Value(); ok {
		setting = fixed(slices.Clone(fixedRules))
	}
	field := c.field.base()
	field.rules = append(field.rules, setting)

	return c.self
}

// ValidationAttribute changes the name used in validation messages.
func (c *EditableColumnBase[Self, State]) ValidationAttribute[V textSetting](label V) Self {
	c.field.base().attributeName = NewProp[string](label)

	return c.self
}

// WithoutValidationAttribute restores the column label in validation messages.
func (c *EditableColumnBase[Self, State]) WithoutValidationAttribute() Self {
	return c.ValidationAttribute("")
}

// ValidationMessages replaces the field's messages by Laravel rule name.
func (c *EditableColumnBase[Self, State]) ValidationMessages[V map[string]string | func(*Context) (map[string]string, error) | Expression[map[string]string]](messages V) Self {
	setting := NewProp[map[string]string](messages)
	if fixedMessages, ok := setting.Value(); ok {
		setting = fixed(maps.Clone(fixedMessages))
	}
	c.field.base().messages = setting

	return c.self
}

// Tooltip sets the hint shown on the input.
func (c *EditableColumnBase[Self, State]) Tooltip[V string | func(*Context) (string, error)](tooltip V) Self {
	c.tooltip = new(NewProp[string](tooltip))

	return c.self
}

// WithoutTooltip removes the input hint.
func (c *EditableColumnBase[Self, State]) WithoutTooltip() Self {
	c.tooltip = nil

	return c.self
}

// ExtraAttributes replaces the attributes on the control's outer element.
func (c *EditableColumnBase[Self, State]) ExtraAttributes[V map[string]string | func(*Context) (map[string]string, error)](attributes V) Self {
	c.field.base().extraAttributes = []Prop[map[string]string]{attributeSetting(attributes)}

	return c.self
}

// MergeExtraAttributes adds attributes to the outer element, joining classes.
func (c *EditableColumnBase[Self, State]) MergeExtraAttributes[V map[string]string | func(*Context) (map[string]string, error)](attributes V) Self {
	field := c.field.base()
	field.extraAttributes = append(field.extraAttributes, attributeSetting(attributes))

	return c.self
}

// ExtraInputAttributes replaces the attributes on the input.
func (c *EditableColumnBase[Self, State]) ExtraInputAttributes[V map[string]string | func(*Context) (map[string]string, error)](attributes V) Self {
	c.field.base().extraInput = []Prop[map[string]string]{attributeSetting(attributes)}

	return c.self
}

// MergeExtraInputAttributes adds attributes to the input, joining classes.
func (c *EditableColumnBase[Self, State]) MergeExtraInputAttributes[V map[string]string | func(*Context) (map[string]string, error)](attributes V) Self {
	field := c.field.base()
	field.extraInput = append(field.extraInput, attributeSetting(attributes))

	return c.self
}

// BeforeStateUpdated runs after validation and before saving.
func (c *EditableColumnBase[Self, State]) BeforeStateUpdated(callback func(ctx *Context, state State) error) Self {
	if callback == nil {
		panic("filament: use WithoutBeforeStateUpdated to remove the callback")
	}
	c.before = callback

	return c.self
}

// WithoutBeforeStateUpdated removes the before hook.
func (c *EditableColumnBase[Self, State]) WithoutBeforeStateUpdated() Self {
	c.before = nil

	return c.self
}

// UpdateStateUsing replaces the default write to a single model attribute.
func (c *EditableColumnBase[Self, State]) UpdateStateUsing(callback func(ctx *Context, state State) error) Self {
	if callback == nil {
		panic("filament: use WithoutUpdateStateUsing to remove the callback")
	}
	c.update = callback

	return c.self
}

// WithoutUpdateStateUsing restores the default write for bound model attributes.
func (c *EditableColumnBase[Self, State]) WithoutUpdateStateUsing() Self {
	c.update = nil

	return c.self
}

// AfterStateUpdated runs only after a successful save.
func (c *EditableColumnBase[Self, State]) AfterStateUpdated(callback func(ctx *Context, state State) error) Self {
	if callback == nil {
		panic("filament: use WithoutAfterStateUpdated to remove the callback")
	}
	c.after = callback

	return c.self
}

// WithoutAfterStateUpdated removes the after hook.
func (c *EditableColumnBase[Self, State]) WithoutAfterStateUpdated() Self {
	c.after = nil

	return c.self
}

func (c *EditableColumnBase[Self, State]) fromAttribute(attributeCase HasAttribute, attribute *Attribute) {
	c.columnCore.fromAttribute(attributeCase, attribute)
	c.field.base().fromAttribute(attributeCase, attribute)
}

func (c *EditableColumnBase[Self, State]) canRead(ctx *Context, record Record) (bool, error) {
	if _, present := record.Attributes[c.settings.name]; !present && c.settings.bound() {
		return false, nil
	}
	denial, err := componentAttributeDenial(ctx, c.AttributeCase(), false)

	return denial == nil, err
}

func (c *EditableColumnBase[Self, State]) editContext(ctx *Context, current any) (*Context, error) {
	// As when a form fills the field, a number reaches BrowserState as a `json.Number`.
	current, err := wire.Normalize(current)
	if err != nil {
		return nil, err
	}
	state, err := c.field.BrowserState(ctx.Clone(), current)
	if err != nil {
		return nil, err
	}
	here := *ctx
	here.where.columnState = state

	return &here, nil
}

func (c *EditableColumnBase[Self, State]) authorizeUpdate(ctx *Context, editor *tableEditor) error {
	if c.update == nil && (editor == nil || !c.settings.bound() || c.settings.name == editor.key || ctx.subject.explicitConnection) {
		return auth.Allow(false)
	}
	disabled, err := c.disabled.Resolve(ctx)
	if err != nil {
		return err
	}
	if disabled {
		return auth.Allow(false)
	}
	if c.authorize != nil {
		if err := c.authorize(ctx.Clone()); err != nil {
			return err
		}
	}
	denial, err := componentAttributeDenial(ctx, c.AttributeCase(), true)
	if err != nil {
		return err
	}

	return denial
}

func (c *EditableColumnBase[Self, State]) editableProps(ctx *Context, editor *tableEditor, props map[string]any) error {
	current, err := c.editContext(ctx, props["state"])
	if err != nil {
		return err
	}
	state := current.where.columnState
	props["state"] = state
	allowed, err := resourceAllowed(c.authorizeUpdate(current, editor))
	if err != nil {
		return err
	}
	props["disabled"] = !allowed
	field := c.field.base()
	here, err := c.cellContext(ctx, state)
	if err != nil {
		return err
	}
	if len(c.fieldProps) > 0 {
		resolved, err := field.resolve(here, here.State)
		if err != nil {
			return err
		}
		own, err := c.field.Props(here, resolved)
		if err != nil {
			return err
		}
		settings, _ := own.(map[string]any)
		settings, _, err = resolveProps(here, settings)
		if err != nil {
			return err
		}
		for _, name := range c.fieldProps {
			if value, ok := settings[name]; ok {
				props[name] = value
			}
		}
	}
	if c.tooltip != nil {
		tooltip, err := c.tooltip.Resolve(here)
		if err != nil {
			return err
		}
		props["tooltip"] = tooltip
	}
	if attributes, err := resolveAttributes(here, field.extraInput); err != nil {
		return err
	} else if attributes != nil {
		props["extraInputAttributes"] = attributes
	}
	if attributes, err := resolveAttributes(here, field.extraAttributes); err != nil {
		return err
	} else if attributes != nil {
		props["extraAttributes"] = attributes
	}

	return nil
}

func (c *EditableColumnBase[Self, State]) updateState(ctx *Context, editor *tableEditor, current, input any) error {
	here, err := c.editContext(ctx, current)
	if err != nil {
		return err
	}
	if err := c.authorizeUpdate(here, editor); err != nil {
		return err
	}
	name := c.field.base().name
	subject := &Subject{subjectType: ctx.SubjectType(), resolverType: ctx.SubjectType(), resolve: func(*Context) (any, error) {
		return ctx.subjectInstance(), nil
	}}
	values, err := c.cellState(ctx, input)
	if err != nil {
		return err
	}
	schema := []Component{c.field}
	for _, dependency := range slices.Sorted(maps.Keys(values)) {
		if dependency != name {
			schema = append(schema, NewHidden(dependency).Submitted(false))
		}
	}
	form := NewForm("cell").Subject(subject).Schema(schema).SubmitDirectly(true)
	form.submitUsing = func(writing *Context) (any, error) {
		value, present := getPath(writing.State, name)
		if !present {
			return nil, auth.Allow(false)
		}
		// A field such as a select submits nil when nothing is chosen.
		state, ok := value.(State)
		if !ok && (value != nil || reflect.TypeFor[State]().Kind() != reflect.Interface) {
			return nil, errors.New("filament: the field's submitted value does not match its editable column's state type")
		}
		writing.where.columnState = state
		if c.before != nil {
			if err := c.before(writing, state); err != nil {
				return nil, err
			}
		}
		var err error
		if c.update != nil {
			err = c.update(writing, state)
		} else {
			err = editor.save(writing, c.field)
		}
		if err != nil || c.after == nil {
			return nil, err
		}
		if err := c.after(writing, state); err != nil {
			return nil, unconfirmedColumnSave(ctx, c.settings.name, err)
		}

		return nil, nil
	}

	return form.submitOnce(filterContext(ctx), "cell", values)
}

// preparedCell is a row's cell of an editable column on the page being
// rendered, with the state its column cell shows.
type preparedCell struct {
	here  *Context
	state any
}

// prepareCells notes the chosen values of a page's cells, grouped by the values of the fields the attribute
// depends on, so the column can label them with one lookup.
func (c *EditableColumnBase[Self, State]) prepareCells(cells []preparedCell) error {
	if len(cells) == 0 {
		return nil
	}
	pages := map[string][]string{}
	for _, cell := range cells {
		here, err := c.editContext(cell.here, cell.state)
		if err != nil {
			return err
		}
		value, ok := here.where.columnState.(string)
		if !ok || value == "" {
			continue
		}
		values, err := c.cellState(here, value)
		if err != nil {
			return err
		}
		delete(values, c.field.base().name)
		dependencies, err := json.Marshal(values)
		if err != nil {
			return err
		}
		if page := pages[string(dependencies)]; !slices.Contains(page, value) {
			pages[string(dependencies)] = append(page, value)
		}
	}
	for dependencies, values := range pages {
		if _, err := fields.RememberInRequest(cells[0].here, fields.PageCells{Column: c, Dependencies: dependencies}, func() (any, error) { return values, nil }); err != nil {
			return err
		}
	}

	return nil
}

// validateField checks the field's settings once, as the table's startup
// checks run.
func (c *EditableColumnBase[Self, State]) validateField() error { return c.field.Validate() }

// searchesOptions reports whether the field has one of the methods
// fieldMethods names, such as a select's search.
func (c *EditableColumnBase[Self, State]) searchesOptions() bool {
	methods := c.field.Methods()

	return slices.ContainsFunc(c.fieldMethods, func(name string) bool {
		_, ok := methods[name]

		return ok
	})
}

// searchOptions runs the first of the field's methods that fieldMethods names
// for the cell, once the user may edit it.
func (c *EditableColumnBase[Self, State]) searchOptions(ctx *Context, editor *tableEditor, current any, arguments map[string]any) (any, error) {
	here, err := c.editContext(ctx, current)
	if err != nil {
		return nil, err
	}
	if err := c.authorizeUpdate(here, editor); err != nil {
		return nil, err
	}
	methods := c.field.Methods()
	for _, name := range c.fieldMethods {
		if method, ok := methods[name]; ok {
			cell, err := c.cellContext(ctx, here.where.columnState)
			if err != nil {
				return nil, err
			}

			return method.call(cell, arguments)
		}
	}

	return nil, auth.DenyAsNotFound()
}

// cellContext returns the context of the cell's field, whose state is
// cellState's.
func (c *EditableColumnBase[Self, State]) cellContext(ctx *Context, state any) (*Context, error) {
	values, err := c.cellState(ctx, state)

	return at(ctx, where{columnState: state}, NewFormState(values)), err
}

// cellState returns the cell's form state: its own value, then the record's
// values of the fields its attribute depends on, which option callbacks can
// read with ctx.Get as a form's fields read them. They never come from the
// browser.
func (c *EditableColumnBase[Self, State]) cellState(ctx *Context, state any) (map[string]any, error) {
	own := c.field.base().name
	values := map[string]any{own: state}
	attributeCase := c.AttributeCase()
	if attributeCase == nil {
		return values, nil
	}
	dependencies := slices.DeleteFunc(attributeCase.Attribute().Dependencies(), func(name string) bool { return name == own })
	for _, name := range dependencies {
		values[name] = nil
	}
	switch subject := ctx.subjectInstance().(type) {
	case nil:
	case *Record:
		for _, name := range dependencies {
			values[name] = cloneValue(subject.Attributes[name])
		}
	default:
		record := reflect.Indirect(reflect.ValueOf(subject))
		if record.Kind() != reflect.Struct {
			break
		}
		for _, field := range db.Fields(record.Type()) {
			if _, wanted := values[field.Column]; wanted && field.Column != own {
				values[field.Column] = columnDisplayValue(record.FieldByIndex(field.Index).Interface())
			}
		}
	}
	for _, name := range dependencies {
		value, err := wire.Normalize(values[name])
		if err != nil {
			return nil, err
		}
		values[name] = value
	}

	return values, nil
}
