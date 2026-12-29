package filament

import (
	"cmp"
	"errors"

	"go.laravel.com/str"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Wizard groups steps in one form, validating each before advancing.
type Wizard struct {
	ComponentBase[*Wizard]
	label, queryKey                    Prop[string]
	keyLabel                           string
	startStep                          Prop[int]
	skippable, contained, hiddenHeader Prop[bool]
	usesFormActions                    bool
	previous, next                     func(*Context, *Action) (*Action, error)
}

type wizardSteps interface {
	[]*Step | func(*Context) ([]*Step, error)
}

// NewWizard starts on the first visible step.
func NewWizard[V wizardSteps](steps V) *Wizard {
	wizard := &Wizard{startStep: fixed(1), contained: fixed(true)}
	wizard.ComponentBase = NewComponentBase(wizard)

	return wizard.Steps(steps)
}

// Steps replaces the steps, in display order.
func (w *Wizard) Steps[V wizardSteps](steps V) *Wizard {
	switch steps := any(steps).(type) {
	case []*Step:
		w.schema = fixed(stepSchema(steps))
	case func(*Context) ([]*Step, error):
		w.schema = Prop[*Schema]{using: func(ctx *Context) (*Schema, error) {
			resolved, err := steps(ctx)
			if err != nil {
				return nil, err
			}

			return stepSchema(resolved), nil
		}}
	}

	return w
}

// Schema accepts only steps as direct children.
func (w *Wizard) Schema[V wizardSteps](steps V) *Wizard { return w.Steps(steps) }

// Label names the list of steps.
func (w *Wizard) Label[V TextContent](label V) *Wizard {
	w.label = PlainTextProp(label)
	w.keyLabel, _ = any(label).(string)

	return w
}

// StartOnStep sets the one-based position among visible steps.
func (w *Wizard) StartOnStep[V int | func(*Context) (int, error) | Expression[int]](position V) *Wizard {
	w.startStep = NewProp[int](position)

	return w
}

// Skippable allows free navigation without running step validation or hooks.
func (w *Wizard) Skippable[V flagSetting](condition V) *Wizard {
	w.skippable = NewProp[bool](condition)

	return w
}

// PersistStepInQueryString remembers the step in the "step" query parameter.
func (w *Wizard) PersistStepInQueryString() *Wizard { return w.PersistStepInQueryStringKey("step") }

// PersistStepInQueryStringKey remembers the step under a custom parameter.
func (w *Wizard) PersistStepInQueryStringKey[V textSetting](key V) *Wizard {
	w.queryKey = NewProp[string](key)

	return w
}

// WithoutStepInQueryString stops remembering the current step in the URL.
func (w *Wizard) WithoutStepInQueryString() *Wizard { return w.PersistStepInQueryStringKey("") }

// Contained draws a card around the wizard. Defaults to true.
func (w *Wizard) Contained[V flagSetting](condition V) *Wizard {
	w.contained = NewProp[bool](condition)

	return w
}

// HiddenHeader hides the list of steps.
func (w *Wizard) HiddenHeader[V flagSetting](condition V) *Wizard {
	w.hiddenHeader = NewProp[bool](condition)

	return w
}

// SubmitAction displays an action or other content on the last step.
func (w *Wizard) SubmitAction[V fixedSlotContent | *Action](action V) *Wizard {
	return w.Slot("submitAction", schemaSetting(action).value)
}

// WithoutSubmitAction clears the last step's submit content.
func (w *Wizard) WithoutSubmitAction() *Wizard {
	w.withoutSlot("submitAction")

	return w
}

// CancelAction displays an action or other content on the first step.
func (w *Wizard) CancelAction[V fixedSlotContent | *Action](action V) *Wizard {
	return w.Slot("cancelAction", schemaSetting(action).value)
}

// WithoutCancelAction clears the first step's cancel content.
func (w *Wizard) WithoutCancelAction() *Wizard {
	w.withoutSlot("cancelAction")

	return w
}

type wizardActionCustomizer interface {
	func(*Action) *Action | func(*Action) | func(*Context, *Action) (*Action, error) | func(*Context, *Action) error
}

// NextAction customizes the Next action.
func (w *Wizard) NextAction[V wizardActionCustomizer](configure V) *Wizard {
	w.next = wizardActionCallback(configure)

	return w
}

// WithoutNextAction restores the default Next action.
func (w *Wizard) WithoutNextAction() *Wizard {
	w.next = nil

	return w
}

// PreviousAction customizes the Previous action.
func (w *Wizard) PreviousAction[V wizardActionCustomizer](configure V) *Wizard {
	w.previous = wizardActionCallback(configure)

	return w
}

// WithoutPreviousAction restores the default Previous action.
func (w *Wizard) WithoutPreviousAction() *Wizard {
	w.previous = nil

	return w
}

// GetKey infers a key from a fixed plain-text label and state path unless Key sets one.
func (w *Wizard) GetKey() string { return w.componentBase().key }

// Node selects the wizard renderer.
func (w *Wizard) Node() Node { return Node{Type: "wizard"} }

// Render returns the wizard's navigation settings.
func (w *Wizard) Render(*Context) (Node, error) {
	props := map[string]any{}
	if w.label.dynamic() || w.label.value != "" {
		props["label"] = MapProp(w.label, wire.TextOrNull)
	}
	if w.queryKey.dynamic() || w.queryKey.value != "" {
		props["stepQueryStringKey"] = MapProp(w.queryKey, wire.TextOrNull)
	}
	if w.startStep.dynamic() || w.startStep.value != 1 {
		props["startStep"] = w.startStep
	}
	if w.skippable.dynamic() || w.skippable.value {
		props["skippable"] = w.skippable
	}
	if w.hiddenHeader.dynamic() || w.hiddenHeader.value {
		props["hiddenHeader"] = w.hiddenHeader
	}
	if w.contained.dynamic() || !w.contained.value {
		props["contained"] = w.contained
	}
	if w.usesFormActions {
		props["usesFormActions"] = true
	}

	return Node{Type: "wizard", Props: props}, nil
}

func stepSchema(steps []*Step) *Schema {
	components := make([]Component, len(steps))
	for index, step := range steps {
		components[index] = step
	}

	return NewSchema(components...)
}

// PlainTextProp resolves HTML content as plain text for controls without markup.
func PlainTextProp[V TextContent](label V) Prop[string] {
	switch value := any(label).(type) {
	case HTMLString:
		return fixed(value.Plain())
	case func(*Context) (HTMLString, error):
		return Prop[string]{using: func(ctx *Context) (string, error) {
			text, err := value(ctx)
			return text.Plain(), err
		}}
	default:
		return NewProp[string](label)
	}
}

func wizardSlug(label string) string {
	if slug := str.Slug(str.ASCII(label)); slug != "" {
		return slug
	}

	return str.Slug(label)
}

func (w *Wizard) componentBase() *componentSettings {
	settings := w.ComponentBase.componentBase()
	if settings.key != "" {
		return settings
	}

	inferred := *settings
	inferred.key = "wizard"
	if settings.statePath != "" {
		inferred.key = settings.statePath + "::" + inferred.key
	}
	if slug := wizardSlug(w.keyLabel); slug != "" {
		inferred.key = slug + "::" + inferred.key
	}

	return &inferred
}

func wizardActionCallback[V wizardActionCustomizer](configure V) func(*Context, *Action) (*Action, error) {
	switch callback := any(configure).(type) {
	case func(*Action):
		return func(_ *Context, action *Action) (*Action, error) { callback(action); return action, nil }
	case func(*Action) *Action:
		return func(_ *Context, action *Action) (*Action, error) { return callback(action), nil }
	case func(*Context, *Action) error:
		return func(ctx *Context, action *Action) (*Action, error) { return action, callback(ctx, action) }
	default:
		return any(configure).(func(*Context, *Action) (*Action, error))
	}
}

func (w *Wizard) ownedSlots() []*slot {
	next := NewWriteMethod(w.nextStep).SettleUpdates(true)

	return []*slot{
		w.navigationSlot("previousAction", NewAction("previous").Label(translated("filament-schemas::components.wizard.actions.previous_step.label")).Color(ColorGray), w.previous),
		w.navigationSlot("nextAction", NewAction("next").Label(translated("filament-schemas::components.wizard.actions.next_step.label")).Action(next), w.next),
	}
}

func (w *Wizard) navigationSlot(name string, action *Action, configure func(*Context, *Action) (*Action, error)) *slot {
	child := newContentSlot(name, NewSchema(action)).StatePath("")
	child.fieldRestriction = errors.New("filament: a wizard navigation action cannot contain fields")
	if configure != nil {
		child.Schema(func(ctx *Context) (*Schema, error) {
			// A slot reads the owner's children, but the modifier runs on the wizard itself.
			if w.statePath != "" {
				ctx.where.container = ctx.where.container[:len(ctx.where.container)-1]
			}
			button := action.snapshot()
			configured, err := configure(ctx, button)
			if err != nil {
				return nil, err
			}

			return NewSchema(cmp.Or(configured, button)), nil
		})
	}

	return child
}

func (w *Wizard) nextStep(ctx *Context, arguments map[string]any) (any, error) {
	resolved := ctx.where.tree
	if resolved == nil {
		return false, nil
	}
	button := resolved.indexOf(ctx.where.key)
	owner := resolved.entries[resolved.entries[button].parent].parent
	var steps []int
	for _, index := range resolved.entries[owner].children {
		if _, ok := resolved.entries[index].component.(*Step); !ok {
			continue
		}
		hidden, _, _, err := resolved.hiddenDisabled(ctx, index, ctx.State)
		if err != nil {
			return nil, err
		}
		if !hidden {
			steps = append(steps, index)
		}
	}

	position, ok := arguments["currentStepIndex"].(float64)
	index := int(position)
	if !ok || float64(index) != position || index < 0 || index >= len(steps)-1 || resolved.entries[steps[index]].key != arguments["currentStepKey"] {
		return false, nil
	}
	skippable, err := w.skippable.Resolve(resolved.contextFor(ctx, owner, ctx.State))
	if err != nil || skippable {
		return skippable, err
	}

	entry := &resolved.entries[steps[index]]
	step := entry.component.(*Step)
	here := resolved.contextFor(ctx, steps[index], ctx.State)
	here.replacements, here.validateSchema = ctx.replacements, ctx.validateSchema
	if step.beforeValidation != nil {
		if err := step.beforeValidation(here); err != nil {
			return nil, err
		}
	}
	if err := here.ValidateSchema(entry.key); err != nil {
		return nil, err
	}
	if step.afterValidation != nil {
		if err := step.afterValidation(here); err != nil {
			return nil, err
		}
	}

	return true, nil
}
