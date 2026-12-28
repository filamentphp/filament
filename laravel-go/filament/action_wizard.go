package filament

import "cmp"

// Steps replaces the action schema with a wizard. Its callbacks read the
// action form's draft, not the form that opened the action.
func (a *ActionBase[Self]) Steps[V wizardSteps](steps V) Self {
	a.wizard = NewWizard(steps).Contained(false)
	a.actionSchema = new(fixed(NewSchema(a.wizard)))

	return a.self
}

// StartOnStep sets the one-based initial step of the action's wizard.
func (a *ActionBase[Self]) StartOnStep[V int | func(*Context) (int, error) | Expression[int]](position V) Self {
	a.wizardStart = new(NewProp[int](position))

	return a.self
}

// SkippableSteps allows free navigation without changing final validation.
func (a *ActionBase[Self]) SkippableSteps[V flagSetting](condition V) Self {
	a.wizardSkippable = NewProp[bool](condition)

	return a.self
}

// ModifyWizardUsing customizes the wizard after the action applies its defaults.
func (a *ActionBase[Self]) ModifyWizardUsing[V func(*Wizard) | func(*Wizard) *Wizard](configure V) Self {
	switch callback := any(configure).(type) {
	case func(*Wizard):
		a.modifyWizard = func(wizard *Wizard) *Wizard {
			callback(wizard)
			return wizard
		}
	case func(*Wizard) *Wizard:
		a.modifyWizard = callback
	}

	return a.self
}

// WithoutModifyWizardUsing restores the wizard built by the action.
func (a *ActionBase[Self]) WithoutModifyWizardUsing() Self {
	a.modifyWizard = nil

	return a.self
}

func (a *ActionBase[Self]) getActionSchema() *Prop[*Schema] {
	if a.wizard == nil {
		return a.actionSchema
	}

	// Each placement configures its own wizard after inheriting the action's defaults.
	wizard := new(*a.wizard)
	wizard.self = wizard
	if a.wizardStart != nil {
		wizard.startStep = *a.wizardStart
	}
	wizard.skippable = a.wizardSkippable
	if a.modifyWizard != nil {
		wizard = cmp.Or(a.modifyWizard(wizard), wizard)
	}
	wizard.usesFormActions = true

	return new(fixed(NewSchema(wizard)))
}
