package forms

import (
	"cmp"
	"context"
	"maps"
	"slices"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

var _ filament.Field = (*ModalTableSelect)(nil)

// ModalTableSelect uses Select's options, validation and relationship persistence.
type ModalTableSelect struct {
	selectField[*ModalTableSelect]
	configuration filament.Prop[*filament.Table]
	arguments     filament.Prop[map[string]any]
	action        configureOption
	badge         *filament.Prop[bool]
	badgeColor    *filament.Prop[filament.Color]
}

// NewModalTableSelect opens a read-only table to choose existing options.
func NewModalTableSelect(name string) *ModalTableSelect {
	field := &ModalTableSelect{}
	field.init(field, name, "modalTableSelect")

	return field
}

// TableConfiguration sets a dedicated table or a resource's GetTable().
func (s *ModalTableSelect) TableConfiguration[V *filament.Table | func(*filament.Context) (*filament.Table, error)](table V) *ModalTableSelect {
	s.configuration = filament.NewProp[*filament.Table](table)

	return s
}

// TableArguments supplies ctx.TableArguments() to the table's callbacks.
func (s *ModalTableSelect) TableArguments[V map[string]any | func(*filament.Context) (map[string]any, error)](arguments V) *ModalTableSelect {
	s.arguments = filament.NewProp[map[string]any](arguments)

	return s
}

// SelectAction customizes the button and its modal without changing the operation.
func (s *ModalTableSelect) SelectAction[V func(*filament.Action) *filament.Action | func(*filament.Context, *filament.Action) (*filament.Action, error)](configure V) *ModalTableSelect {
	s.action = optionConfiguration(configure)

	return s
}

// WithoutSelectAction restores the default trigger and modal.
func (s *ModalTableSelect) WithoutSelectAction() *ModalTableSelect {
	s.action = nil

	return s
}

// Badge displays the chosen labels as badges instead of text.
func (s *ModalTableSelect) Badge[V bool | func(*filament.Context) (bool, error) | filament.Expression[bool]](condition V) *ModalTableSelect {
	s.badge = new(filament.NewProp[bool](condition))

	return s
}

// WithoutBadge restores badges for multiple choices and text for a single choice.
func (s *ModalTableSelect) WithoutBadge() *ModalTableSelect {
	s.badge = nil

	return s
}

// BadgeColor sets the color of the chosen labels.
func (s *ModalTableSelect) BadgeColor[V filament.Color | func(*filament.Context) (filament.Color, error)](color V) *ModalTableSelect {
	s.badgeColor = new(filament.NewProp[filament.Color](color))

	return s
}

// WithoutBadgeColor restores the default badge color.
func (s *ModalTableSelect) WithoutBadgeColor() *ModalTableSelect {
	s.badgeColor = nil

	return s
}

// Validate checks the table configuration and the ordinary option settings.
func (s *ModalTableSelect) Validate() error {
	problems := s.optionProblems()
	if table, fixed := s.configuration.Value(); fixed && table == nil {
		problems = append(problems, "a modal table select requires TableConfiguration")
	}
	if s.relationship.nonPrimaryKey {
		problems = append(problems, "a modal table select requires the related primary key")
	}

	return joinProblems(problems)
}

// Methods exposes only the table's read and selection operation.
func (s *ModalTableSelect) Methods() map[string]filament.Method {
	return map[string]filament.Method{"getRecords": fields.PickerMethod(s.preparePicker).(filament.Method)}
}

func (s *ModalTableSelect) pickerAction(ctx *filament.Context, label string, props map[string]any) error {
	action := filament.NewAction("select").
		Label(translated("filament-forms::components.modal_table_select.actions.select.label")).
		Icon("forms::components.modal-table-select.actions.select").
		Modal(schemas.NewModal().SlideOver(true).Width(filament.WidthFourExtraLarge).Heading(label).
			SubmitActionLabel(translated("filament-forms::components.modal_table_select.actions.select.actions.select.label")).
			CancelActionLabel(translated("filament-actions::modal.actions.cancel.label")))
	if configure := s.action; configure != nil {
		modified, err := configure(ctx.Clone(), action, "")
		if err != nil {
			return err
		}
		action = cmp.Or(modified, action)
	}

	return fields.PickerAction(ctx, action, props)
}

func (s *ModalTableSelect) pickerLabels(ctx *filament.Context, values []string) (map[string]any, error) {
	labels := map[string]any{}
	batchSize := max(len(values), 1)
	if s.limitsLabels() {
		batchSize = maxLabels
	}
	for batch := range slices.Chunk(values, batchSize) {
		options, err := s.selectedOptions(ctx, batch)
		if err != nil {
			return nil, err
		}
		available := enabledLabels(options)
		// Custom option sources can narrow but never widen the relationship.
		if s.relationship.load != nil && (s.relationship.customLabels || s.optionLabels == nil) {
			eligible, err := s.relationship.load(ctx, optionLookup{values: batch})
			if err != nil {
				return nil, err
			}
			eligible, err = s.checkedOptions(ctx, eligible)
			if err != nil {
				return nil, err
			}
			allowed := enabledLabels(eligible)
			maps.DeleteFunc(available, func(key string, _ any) bool { return allowed[key] == nil })
		}
		for _, key := range batch {
			if label, ok := available[key]; ok {
				labels[key] = label
			}
		}
	}

	return labels, nil
}

// Props returns only the chosen labels and the picker controls.
func (s *ModalTableSelect) Props(ctx *filament.Context, field filament.ResolvedField) (any, error) {
	multiple, err := s.multiple.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	var values []string
	if !fields.LinksUnavailable(ctx) {
		values = selectedValues(ctx.State.Get(field.StatePath()))
		if s.limitsLabels() {
			values = firstUniqueValues(values)
		}
	}
	labels, err := s.pickerLabels(ctx, values)
	if err != nil {
		return nil, err
	}
	mode := filament.ResolvedProp(multiple, s.multiple)
	props := map[string]any{
		"multiple": mode, "optionLabels": labels, "placeholder": filament.MapProp(s.placeholder, wire.TextOrNull),
		"badge": mode, "badgeColor": nil,
	}
	if s.badge != nil {
		props["badge"] = *s.badge
	}
	if s.badgeColor != nil {
		props["badgeColor"], err = filament.ColorProp(ctx, *s.badgeColor, "badge")
		if err != nil {
			return nil, err
		}
	}
	if !fields.IsLocked(field) {
		err = s.pickerAction(ctx, field.Label(), props)
	}

	return props, err
}

func (s *ModalTableSelect) preparePicker(request context.Context, initialize bool) (*fields.TablePicker, error) {
	ctx := request.(*filament.Context)
	multiple, err := s.multiple.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	label, err := s.GetLabel(ctx)
	if err != nil {
		return nil, err
	}
	if err := s.pickerAction(ctx, label, nil); err != nil {
		return nil, err
	}
	picker := &fields.TablePicker{Maximum: 1, Labels: func(values []string) (map[string]any, error) {
		return s.pickerLabels(ctx, values)
	}}
	if multiple {
		picker.Maximum, err = s.itemCount.max.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if s.limitsLabels() && (picker.Maximum <= 0 || picker.Maximum > maxLabels) {
			picker.Maximum = maxLabels
		}
	}
	if initialize {
		picker.Initial = selectedValues(ctx.Get(s.stateName))
	}
	arguments, err := s.arguments.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	ctx.Context = context.WithValue(ctx.Context, fields.TableArguments{}, arguments)
	picker.Table, err = s.configuration.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if s.relationship.load != nil {
		_, err = s.relationship.load(ctx, optionLookup{table: picker})
	}

	return picker, err
}
