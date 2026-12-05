package filament

import (
	"context"
	"errors"
	"fmt"
	"strings"
)

// SelectOption is one option of a [Select]: the value the form submits and
// the label the user sees.
type SelectOption struct {
	Value    string `json:"value"`
	Label    string `json:"label"`
	Disabled bool   `json:"disabled,omitzero"`
}

// Option returns an option with this value and label.
func Option(value, label string) SelectOption {
	return SelectOption{Value: value, Label: label}
}

// Select is a field for choosing one option, or several with
// [Select.Multiple]. Options can be fixed, depend on other fields' values, or
// come from a server search as the user types.
type Select struct {
	name          string
	label         string
	value         string
	placeholder   string
	helperText    string
	required      bool
	disabled      bool
	multiple      bool
	searchable    bool
	dependsOn     []string
	staticOptions []SelectOption
	optionsUsing  func(ctx context.Context, state FormState) ([]SelectOption, error)
	search        func(ctx context.Context, state FormState, search string) ([]SelectOption, error)
	optionLabel   func(ctx context.Context, state FormState, value string) (string, bool, error)
}

// NewSelect returns a select for the form value name, labelled with the name
// until [Select.WithLabel] sets one.
func NewSelect(name string) *Select {
	return &Select{name: name, label: name}
}

// WithLabel sets the label shown above the select.
func (s *Select) WithLabel(label string) *Select {
	s.label = label

	return s
}

// WithOptions sets the fixed options.
func (s *Select) WithOptions(options ...SelectOption) *Select {
	s.staticOptions = options

	return s
}

// WithOptionsUsing loads the options from the form's current values each
// time the page renders and whenever a field named in [Select.DependsOn]
// changes. A submitted value must be one of them.
func (s *Select) WithOptionsUsing(options func(ctx context.Context, state FormState) ([]SelectOption, error)) *Select {
	s.optionsUsing = options

	return s
}

// DependsOn reloads the options when the field name changes. Browsers can't
// see what a [Select.WithOptionsUsing] callback reads, so each dependency is
// named here.
func (s *Select) DependsOn(name string) *Select {
	s.dependsOn = append(s.dependsOn, name)

	return s
}

// Searchable lets the user filter the options by typing.
func (s *Select) Searchable() *Select {
	s.searchable = true

	return s
}

// WithSearchUsing searches the server for options as the user types, such as
// records in a large table. Also set [Select.WithOptionLabelUsing], which
// labels and validates chosen values.
func (s *Select) WithSearchUsing(search func(ctx context.Context, state FormState, search string) ([]SelectOption, error)) *Select {
	s.searchable = true
	s.search = search

	return s
}

// WithOptionLabelUsing finds the label of a chosen value that isn't among the
// loaded options, such as the saved value of a select that searches the
// server. ok is false when the value is invalid.
func (s *Select) WithOptionLabelUsing(label func(ctx context.Context, state FormState, value string) (text string, ok bool, err error)) *Select {
	s.optionLabel = label

	return s
}

// Multiple lets the user choose several options. The value becomes a list.
func (s *Select) Multiple() *Select {
	s.multiple = true

	return s
}

// WithDefault sets the value the select starts with when the form has none.
func (s *Select) WithDefault(value string) *Select {
	s.value = value

	return s
}

// WithPlaceholder sets the text shown when nothing is chosen.
func (s *Select) WithPlaceholder(placeholder string) *Select {
	s.placeholder = placeholder

	return s
}

// WithHelperText sets the text shown under the select.
func (s *Select) WithHelperText(text string) *Select {
	s.helperText = text

	return s
}

// Required requires a choice.
func (s *Select) Required() *Select {
	s.required = true

	return s
}

// Disabled stops the user changing the value. The form doesn't submit it.
func (s *Select) Disabled() *Select {
	s.disabled = true

	return s
}

func (s *Select) fieldName() string { return s.name }

func (s *Select) isDisabled() bool { return s.disabled }

func (s *Select) defaultValue() any {
	if s.multiple {
		return []any{}
	}

	if s.value == "" {
		return nil
	}

	return s.value
}

func (s *Select) resolveOptions(ctx context.Context, state FormState) ([]SelectOption, error) {
	if s.optionsUsing != nil {
		return s.optionsUsing(ctx, state)
	}

	return s.staticOptions, nil
}

// loadedOptions returns the options the page shows: none for a select that
// searches the server, since they come from each search.
func (s *Select) loadedOptions(ctx context.Context, state FormState) ([]SelectOption, error) {
	if s.search != nil {
		return []SelectOption{}, nil
	}

	options, err := s.resolveOptions(ctx, state)
	if options == nil {
		options = []SelectOption{}
	}

	return options, err
}

func selectedValues(value any) []string {
	switch value := value.(type) {
	case string:
		if value != "" {
			return []string{value}
		}
	case []any:
		values := make([]string, 0, len(value))
		for _, item := range value {
			if text, ok := item.(string); ok {
				values = append(values, text)
			}
		}

		return values
	}

	return nil
}

// labels labels each chosen value, from the options or the
// [Select.WithOptionLabelUsing] callback. Values without a label are left out.
func (s *Select) labels(ctx context.Context, values []string, options []SelectOption, state FormState) (map[string]string, error) {
	labels := map[string]string{}

	for _, value := range values {
		found := false

		for _, option := range options {
			if option.Value == value && !option.Disabled {
				labels[value] = option.Label
				found = true

				break
			}
		}

		if found || s.optionLabel == nil {
			continue
		}

		label, ok, err := s.optionLabel(ctx, state, value)
		if err != nil {
			return nil, err
		}

		if ok {
			labels[value] = label
		}
	}

	return labels, nil
}

func (s *Select) validate(ctx context.Context, value any, state FormState) (string, error) {
	label := strings.ToLower(s.label)
	invalid := fmt.Sprintf("The selected %s is invalid.", label)

	shapeFits := false

	if s.multiple {
		items, isList := value.([]any)
		shapeFits = isList && len(selectedValues(items)) == len(items)
	} else {
		_, isText := value.(string)
		shapeFits = value == nil || isText
	}

	if !shapeFits {
		return invalid, nil
	}

	values := selectedValues(value)
	if len(values) == 0 {
		if s.required {
			return fmt.Sprintf("The %s field is required.", label), nil
		}

		return "", nil
	}

	options, err := s.loadedOptions(ctx, state)
	if err != nil {
		return "", err
	}

	labels, err := s.labels(ctx, values, options, state)
	if err != nil {
		return "", err
	}

	if len(labels) != len(values) {
		return invalid, nil
	}

	return "", nil
}

// Node returns the select as the frontend receives it, with its fixed options.
func (s *Select) Node() Node {
	options := s.staticOptions
	if options == nil || s.search != nil {
		options = []SelectOption{}
	}

	return Node{Type: "select", Props: s.props(options, map[string]string{})}
}

func (s *Select) render(sc scope) (Node, error) {
	if s.search != nil && s.optionLabel == nil {
		return Node{}, errors.New("filament: the select " + s.name + " searches the server, so it needs WithOptionLabelUsing")
	}

	options, err := s.loadedOptions(sc.ctx, sc.state)
	if err != nil {
		return Node{}, err
	}

	labels, err := s.labels(sc.ctx, selectedValues(sc.state[s.name]), options, sc.state)
	if err != nil {
		return Node{}, err
	}

	return Node{Type: "select", Props: s.props(options, labels)}, nil
}

func (s *Select) props(options []SelectOption, labels map[string]string) map[string]any {
	dependsOn := s.dependsOn
	if dependsOn == nil {
		dependsOn = []string{}
	}

	return map[string]any{
		"name":           s.name,
		"label":          s.label,
		"placeholder":    nullable(s.placeholder),
		"helperText":     nullable(s.helperText),
		"required":       s.required,
		"disabled":       s.disabled,
		"multiple":       s.multiple,
		"searchable":     s.searchable,
		"searchesServer": s.search != nil,
		"dependsOn":      dependsOn,
		"options":        options,
		"optionLabels":   labels,
	}
}
