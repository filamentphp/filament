package filament

import "github.com/filamentphp/filament-laravel-go/internal/wire"

// Step contains one wizard panel and its validation hooks.
type Step struct {
	ComponentBase[*Step]
	title                                   string
	label, description, icon, completedIcon Prop[string]
	hiddenLabel                             Prop[bool]
	beforeValidation, afterValidation       func(*Context) error
}

// NewStep uses the initial label for the default key, even if Label changes.
func NewStep(label string) *Step {
	step := &Step{title: label}
	step.ComponentBase = NewComponentBase(step)

	return step.Label(label)
}

// Label sets the step's name in the header.
func (s *Step) Label[V TextContent](label V) *Step {
	s.label = PlainTextProp(label)

	return s
}

// HiddenLabel hides the visible label without removing its accessible name.
func (s *Step) HiddenLabel[V flagSetting](condition V) *Step {
	s.hiddenLabel = NewProp[bool](condition)

	return s
}

// Description adds a line of text below the label.
func (s *Step) Description[V textSetting](description V) *Step {
	s.description = NewProp[string](description)

	return s
}

// Icon replaces the step number with an icon.
func (s *Step) Icon[V textSetting](icon V) *Step {
	s.icon = NewProp[string](icon)

	return s
}

// CompletedIcon replaces the check mark on a completed step.
func (s *Step) CompletedIcon[V textSetting](icon V) *Step {
	s.completedIcon = NewProp[string](icon)

	return s
}

// BeforeValidation runs before Next validates this step. Return ErrHalt to stop.
func (s *Step) BeforeValidation(hook func(*Context) error) *Step {
	s.beforeValidation = hook

	return s
}

// WithoutBeforeValidation clears the hook before validation.
func (s *Step) WithoutBeforeValidation() *Step { return s.BeforeValidation(nil) }

// AfterValidation runs only after this step passes validation on Next.
func (s *Step) AfterValidation(hook func(*Context) error) *Step {
	s.afterValidation = hook

	return s
}

// WithoutAfterValidation clears the hook after validation.
func (s *Step) WithoutAfterValidation() *Step { return s.AfterValidation(nil) }

// GetKey infers a key from the title and state path unless Key sets one.
func (s *Step) GetKey() string { return s.componentBase().key }

// Node selects the step renderer.
func (s *Step) Node() Node { return Node{Type: "wizard-step"} }

// Render returns the step's label, icons and description.
func (s *Step) Render(*Context) (Node, error) {
	props := map[string]any{"label": OrIfBlank(s.label, s.title)}
	if s.hiddenLabel.dynamic() || s.hiddenLabel.value {
		props["hiddenLabel"] = s.hiddenLabel
	}
	for name, setting := range map[string]Prop[string]{"description": s.description, "icon": s.icon, "completedIcon": s.completedIcon} {
		if setting.dynamic() || setting.value != "" {
			props[name] = MapProp(setting, wire.TextOrNull)
		}
	}

	return Node{Type: "wizard-step", Props: props}, nil
}

func (s *Step) componentBase() *componentSettings {
	settings := s.ComponentBase.componentBase()
	if settings.key != "" {
		return settings
	}
	inferred := *settings
	inferred.key = wizardSlug(s.title) + "::"
	if settings.statePath != "" {
		inferred.key += settings.statePath + "::"
	}
	inferred.key += "wizard-step"

	return &inferred
}
