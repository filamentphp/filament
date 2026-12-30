package forms

import (
	"cmp"
	"errors"
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/slots"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

type optionManagement struct {
	createForm, editForm                      optionActionForm
	createHeading, editHeading                filament.Prop[string]
	create, update                            func(value string) filament.Method
	fill                                      func(ctx *filament.Context, value string) (any, error)
	configure, configureCreate, configureEdit configureOption
}

type optionActionForm func(*filament.Action)

type optionCustomizer interface {
	func(*filament.Action) *filament.Action |
		func(*filament.Context, *filament.Action) (*filament.Action, error) |
		func(*filament.Context, *filament.Action, string) (*filament.Action, error)
}

type configureOption func(ctx *filament.Context, action *filament.Action, value string) (*filament.Action, error)

// ManageOptionForm gives creation and editing the same modal schema.
func (s *Select) ManageOptionForm[V filament.SchemaContent](schema V) *Select {
	s.management.createForm = optionSchema(schema)
	s.management.editForm = s.management.createForm

	return s.syncOptionActions()
}

// WithoutManageOptionForm removes both dialogs without clearing their callbacks.
func (s *Select) WithoutManageOptionForm() *Select {
	s.management.createForm, s.management.editForm = nil, nil

	return s.syncOptionActions()
}

// CreateOptionForm sets the schema for adding a related record or a custom option.
func (s *Select) CreateOptionForm[V filament.SchemaContent](schema V) *Select {
	s.management.createForm = optionSchema(schema)

	return s.syncOptionActions()
}

// WithoutCreateOptionForm removes only the creation dialog.
func (s *Select) WithoutCreateOptionForm() *Select {
	s.management.createForm = nil

	return s.syncOptionActions()
}

// EditOptionForm sets the schema for editing the single enabled selection.
func (s *Select) EditOptionForm[V filament.SchemaContent](schema V) *Select {
	s.management.editForm = optionSchema(schema)

	return s.syncOptionActions()
}

// WithoutEditOptionForm removes only the editing dialog.
func (s *Select) WithoutEditOptionForm() *Select {
	s.management.editForm = nil

	return s.syncOptionActions()
}

// CreateOptionUsing creates an option from validated input and selects the
// returned key. Multiple selects append the key without repeating it.
func (s *Select) CreateOptionUsing[T any, Key ~string | ~int | ~int8 | ~int16 | ~int32 | ~int64 | ~uint | ~uint8 | ~uint16 | ~uint32 | ~uint64](create func(ctx *filament.Context, data T) (Key, error)) *Select {
	s.management.create = func(string) filament.Method {
		return filament.NewWriteMethod(func(ctx *filament.Context, data T) (any, error) {
			key, err := create(ctx, data)
			if err != nil {
				return nil, err
			}
			value := fmt.Sprint(key)
			if value == "" {
				return nil, errors.New("filament: CreateOptionUsing must return a non-empty option key")
			}

			return nil, s.selectCreated(ctx, value)
		})
	}

	return s
}

// WithoutCreateOptionUsing removes the creation callback.
func (s *Select) WithoutCreateOptionUsing() *Select {
	s.management.create = nil

	return s
}

// FillEditOptionActionFormUsing loads editable values for the selected key.
func (s *Select) FillEditOptionActionFormUsing[T any](fill func(ctx *filament.Context, value string) (T, error)) *Select {
	s.management.fill = func(ctx *filament.Context, value string) (any, error) { return fill(ctx, value) }

	return s
}

// WithoutFillEditOptionActionFormUsing restores automatic fill for relationships or the form defaults.
func (s *Select) WithoutFillEditOptionActionFormUsing() *Select {
	s.management.fill = nil

	return s
}

// UpdateOptionUsing updates the selected key with validated input.
func (s *Select) UpdateOptionUsing[T any](update func(ctx *filament.Context, value string, data T) error) *Select {
	s.management.update = func(value string) filament.Method {
		return filament.NewWriteMethod(func(ctx *filament.Context, data T) (any, error) {
			return nil, update(ctx, value, data)
		})
	}

	return s
}

// WithoutUpdateOptionUsing removes the update callback.
func (s *Select) WithoutUpdateOptionUsing() *Select {
	s.management.update = nil

	return s
}

// ManageOptionActions customizes both actions before their own customizers.
// The optional value argument is empty for creation and the selected key for editing.
func (s *Select) ManageOptionActions[V optionCustomizer](configure V) *Select {
	s.management.configure = optionConfiguration(configure)

	return s
}

// WithoutManageOptionActions removes the common customization.
func (s *Select) WithoutManageOptionActions() *Select {
	s.management.configure = nil

	return s
}

// CreateOptionAction customizes the creation action, for example to authorize it.
func (s *Select) CreateOptionAction[V optionCustomizer](configure V) *Select {
	s.management.configureCreate = optionConfiguration(configure)

	return s
}

// WithoutCreateOptionAction removes only the creation customization.
func (s *Select) WithoutCreateOptionAction() *Select {
	s.management.configureCreate = nil

	return s
}

// EditOptionAction customizes the edit action for the selected option.
func (s *Select) EditOptionAction[V optionCustomizer](configure V) *Select {
	s.management.configureEdit = optionConfiguration(configure)

	return s
}

// WithoutEditOptionAction removes only the edit customization.
func (s *Select) WithoutEditOptionAction() *Select {
	s.management.configureEdit = nil

	return s
}

// CreateOptionModalHeading sets the creation dialog's heading.
func (s *Select) CreateOptionModalHeading[V string | func(*filament.Context) (string, error) | filament.Expression[string]](heading V) *Select {
	s.management.createHeading = filament.NewProp[string](heading)

	return s
}

// WithoutCreateOptionModalHeading restores the heading "Create".
func (s *Select) WithoutCreateOptionModalHeading() *Select {
	return s.CreateOptionModalHeading(translated("filament-forms::components.select.actions.create_option.modal.heading"))
}

// EditOptionModalHeading sets the editing dialog's heading.
func (s *Select) EditOptionModalHeading[V string | func(*filament.Context) (string, error) | filament.Expression[string]](heading V) *Select {
	s.management.editHeading = filament.NewProp[string](heading)

	return s
}

// WithoutEditOptionModalHeading restores the heading "Edit".
func (s *Select) WithoutEditOptionModalHeading() *Select {
	return s.EditOptionModalHeading(translated("filament-forms::components.select.actions.edit_option.modal.heading"))
}

// IsLive keeps the available actions in sync with the current selection.
func (s *Select) IsLive(ctx *filament.Context) (bool, error) {
	if s.management.editForm != nil {
		return true, nil
	}
	if s.management.createForm != nil {
		if multiple, err := s.multiple.Resolve(ctx); err != nil || multiple {
			return multiple, err
		}
	}

	return s.FieldBase.IsLive(ctx)
}

func optionSchema[V filament.SchemaContent](schema V) optionActionForm {
	switch fixed := any(schema).(type) {
	case []filament.Component:
		return optionComponents(fixed)
	case []string:
		return optionComponents(fixed)
	case []filament.HTMLString:
		return optionComponents(fixed)
	case *filament.Schema:
		if fixed == nil {
			return nil
		}
		snapshot := *fixed

		return func(action *filament.Action) { action.Schema(&snapshot) }
	}

	return func(action *filament.Action) { action.Schema(schema) }
}

func optionComponents[V []filament.Component | []string | []filament.HTMLString](components V) optionActionForm {
	if len(components) == 0 {
		return nil
	}
	schema := filament.NewSchema().Components(components)

	return func(action *filament.Action) { action.Schema(schema) }
}

// Register a writing action so fixed schemas get the same startup checks as
// any other modal form. The request supplies the actual handler and settings.
func (f optionActionForm) action(name string) *filament.Action {
	action := filament.NewAction(name)
	f(action)

	return action.Action(filament.NewWriteMethod(func(*filament.Context, map[string]any) (any, error) {
		return nil, errors.New("filament: set CreateOptionUsing or UpdateOptionUsing to save a select option")
	}))
}

func optionConfiguration[V optionCustomizer](configure V) configureOption {
	switch configure := any(configure).(type) {
	case func(*filament.Action) *filament.Action:
		return func(_ *filament.Context, action *filament.Action, _ string) (*filament.Action, error) {
			return configure(action), nil
		}
	case func(*filament.Context, *filament.Action) (*filament.Action, error):
		return func(ctx *filament.Context, action *filament.Action, _ string) (*filament.Action, error) {
			return configure(ctx, action)
		}
	case func(*filament.Context, *filament.Action, string) (*filament.Action, error):
		return configure
	}

	panic("filament: invalid select action customizer")
}

func (s *Select) managesOptions() bool {
	return s.management.createForm != nil || s.management.editForm != nil
}

func (s *selectField[Self]) selectCreated(ctx *filament.Context, value string) error {
	multiple, err := s.multiple.Resolve(ctx)
	if err != nil {
		return err
	}
	var selection any = value
	if multiple {
		selection, err = s.BrowserState(ctx, append(s.currentItems(ctx), value))
		if err != nil {
			return err
		}
	}
	ctx.Set(s.stateName, selection)

	return nil
}

func (s *Select) syncOptionActions() *Select {
	var declared []filament.Component
	if s.management.createForm != nil {
		declared = append(declared, s.management.createForm.action("createOption"))
	}
	if s.management.editForm != nil {
		declared = append(declared, s.management.editForm.action("editOption"))
	}
	var resolve func(*filament.Context) ([]filament.Component, error)
	if len(declared) > 0 {
		resolve = s.optionActions
	}
	slots.SetSuffixActions(s, declared, resolve)

	return s
}

// The draft may still hold a single key when Multiple has just changed.
func (s *selectField[Self]) currentItems(ctx *filament.Context) []any {
	value := ctx.Get(s.stateName)
	if items, ok := value.([]any); ok {
		return items
	}
	if value == nil || value == "" {
		return nil
	}

	return []any{value}
}

func (s *Select) optionActions(ctx *filament.Context) ([]filament.Component, error) {
	multiple, err := s.multiple.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	var buttons []filament.Component
	if s.management.createForm != nil {
		if multiple {
			limit, err := s.itemCount.max.Resolve(ctx)
			if err != nil {
				return nil, err
			}
			count := len(s.currentItems(ctx))
			if limit > 0 && count >= limit || s.searchesServer() && count >= maxLabels {
				return nil, nil
			}
		}
		create, err := s.optionAction(ctx, "", multiple)
		if err != nil {
			return nil, err
		}
		buttons = append(buttons, create)
	}
	value := ctx.String(s.stateName)
	if multiple || value == "" || s.management.editForm == nil {
		return buttons, nil
	}
	canEdit := s.relationship.canEdit
	if canEdit == nil {
		canEdit = s.hasEnabledLabel
	}
	enabled, err := canEdit(ctx, value)
	if err != nil {
		return nil, err
	}
	if !enabled {
		return buttons, nil
	}
	edit, err := s.optionAction(ctx, value, false)
	if err != nil {
		return nil, err
	}

	return append(buttons, edit), nil
}

func (s *selectField[Self]) hasEnabledLabel(ctx *filament.Context, value string) (bool, error) {
	options, err := s.selectedOptions(ctx, []string{value})
	_, enabled := enabledLabels(options)[value]

	return enabled, err
}

func (s *Select) optionAction(ctx *filament.Context, value string, multiple bool) (*filament.Action, error) {
	settings := &s.management
	name, label, submit, icon := "createOption", localization.Get(ctx, "filament-forms::components.select.actions.create_option.label"), localization.Get(ctx, "filament-forms::components.select.actions.create_option.modal.actions.create.label"), "forms::components.select.actions.create-option"
	form, heading, handler, customize := settings.createForm, settings.createHeading, settings.create, settings.configureCreate
	if value != "" {
		name, label, submit, icon = "editOption", localization.Get(ctx, "filament-forms::components.select.actions.edit_option.label"), localization.Get(ctx, "filament-forms::components.select.actions.edit_option.modal.actions.save.label"), "forms::components.select.actions.edit-option"
		form, heading, handler, customize = settings.editForm, settings.editHeading, settings.update, settings.configureEdit
	}
	title, err := heading.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	modal := schemas.NewModal().Heading(title).SubmitActionLabel(submit)
	if multiple {
		modal.ExtraFooterActions(filament.NewAction("createAnother").Label(translated("filament-forms::components.select.actions.create_option.modal.actions.create_another.label")).Submit().ResetFormAfterSubmit())
	}
	action := form.action(name).Label(label).Color(filament.ColorGray).Icon(icon).Modal(modal)
	if s.relationship.bindOption != nil {
		s.relationship.bindOption(action, value)
	}
	if value != "" && settings.fill != nil {
		action.FillForm(func(ctx *filament.Context) (any, error) { return settings.fill(ctx, value) })
	}
	if handler != nil {
		action.Action(handler(value))
	}
	for _, configure := range []configureOption{settings.configure, customize} {
		if configure == nil {
			continue
		}
		configured, err := configure(ctx.Clone(), action, value)
		if err != nil {
			return nil, err
		}
		action = cmp.Or(configured, action)
	}
	if value != "" {
		action.Modal(func(modal *schemas.Modal) { modal.Key("editOption:" + value) })
	}

	return action.RequiresEnabledOwner(true), nil
}
