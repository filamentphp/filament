package filament

import (
	"context"
	"fmt"
	"maps"
	"slices"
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

// DisabledOption returns an option that the user sees but can't choose, and
// that the form rejects.
func DisabledOption(value, label string) SelectOption {
	return SelectOption{Value: value, Label: label, Disabled: true}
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

// NewSelect returns a select for the form value name. Until
// [Select.WithLabel] sets one, its label comes from the name, as in Filament
// PHP: `owner_id` is labelled "Owner id".
func NewSelect(name string) *Select {
	return &Select{name: name, label: defaultLabel(name)}
}

// WithLabel sets the label shown above the select.
func (s *Select) WithLabel(label string) *Select {
	s.label = label

	return s
}

// WithOptions sets the fixed options.
func (s *Select) WithOptions(options ...SelectOption) *Select {
	s.staticOptions = slices.Clone(options)

	return s
}

// WithOptionsUsing loads the options from the form's current values each
// time the page renders and whenever a field named in [Select.DependsOn]
// changes. A submitted value must be one of them.
//
// On the route that reloads the options, state comes from the browser
// without validation, so authorize the user with ctx before querying with
// it.
func (s *Select) WithOptionsUsing(options func(ctx context.Context, state FormState) ([]SelectOption, error)) *Select {
	s.optionsUsing = options

	return s
}

// DependsOn reloads the options when one of the fields names changes, adding
// to the names of earlier calls. Browsers can't see what a
// [Select.WithOptionsUsing] callback reads, so each dependency is named here.
func (s *Select) DependsOn(names ...string) *Select {
	s.dependsOn = append(s.dependsOn, names...)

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
//
// state comes from the browser without validation, so authorize the user
// with ctx before querying with it.
func (s *Select) WithSearchUsing(search func(ctx context.Context, state FormState, search string) ([]SelectOption, error)) *Select {
	s.searchable = true
	s.search = search

	return s
}

// WithOptionLabelUsing finds the label of a chosen value of a select that
// searches the server, such as its saved value. ok is false when the value is
// invalid, so this callback is the select's validation: it must only accept
// the values that [Select.WithSearchUsing] can return to this user.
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
// A multiple select starts with no values, and can't have a default.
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

func (s *Select) dehydrate(value any) any { return value }

// hydrate converts filled numbers and bools to text, as option values are.
// A multiple select filled with nil starts with nothing chosen.
func (s *Select) hydrate(value any) any {
	if value == nil && s.multiple {
		return []any{}
	}

	items, isList := value.([]any)
	if !isList {
		return textOf(value, true)
	}

	hydrated := make([]any, 0, len(items))
	for _, item := range items {
		hydrated = append(hydrated, textOf(item, true))
	}

	return hydrated
}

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
		return s.optionsUsing(ctx, maps.Clone(state))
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

// labelOf returns the label of a chosen value: from the
// [Select.WithOptionLabelUsing] callback for a select that searches the
// server, otherwise from its enabled options. ok is false when the value is
// invalid.
func (s *Select) labelOf(ctx context.Context, value string, options []SelectOption, state FormState) (string, bool, error) {
	if s.search != nil && s.optionLabel != nil {
		return s.optionLabel(ctx, maps.Clone(state), value)
	}

	for _, option := range options {
		if option.Value == value && !option.Disabled {
			return option.Label, true, nil
		}
	}

	return "", false, nil
}

func (s *Select) validate(ctx context.Context, value any, state FormState) (string, error) {
	label := attribute(s.label)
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

	// Checking duplicates first, and stopping at the first invalid value,
	// keeps a long list from running a label lookup for each item.
	unique := map[string]bool{}
	for _, value := range values {
		if unique[value] {
			return invalid, nil
		}

		unique[value] = true
	}

	options, err := s.loadedOptions(ctx, state)
	if err != nil {
		return "", err
	}

	for _, value := range values {
		_, ok, err := s.labelOf(ctx, value, options, state)
		if err != nil {
			return "", err
		}

		if !ok {
			return invalid, nil
		}
	}

	return "", nil
}

// Node returns the select with its fixed options, without the options and
// labels that depend on the form's values.
func (s *Select) Node() Node {
	options := s.staticOptions
	if options == nil || s.search != nil {
		options = []SelectOption{}
	}

	return Node{Type: "select", Props: s.props(options, map[string]string{})}
}

// Render returns the select with its options for the form's values state,
// and the labels of its chosen values.
func (s *Select) Render(ctx context.Context, state FormState) (Node, error) {
	options, err := s.loadedOptions(ctx, state)
	if err != nil {
		return Node{}, err
	}

	labels := map[string]string{}

	for _, value := range selectedValues(state[s.name]) {
		label, ok, err := s.labelOf(ctx, value, options, state)
		if err != nil {
			return Node{}, err
		}

		if ok {
			labels[value] = label
		}
	}

	return Node{Type: "select", Props: s.props(options, labels)}, nil
}

// selectProps are the props of a select, as `SelectFieldProps` in
// `ui/core/contract.ts` types them. Their fields are in the order of their
// keys, as a map's would be.
type selectProps struct {
	DependsOn      []string          `json:"dependsOn"`
	Disabled       bool              `json:"disabled"`
	HelperText     *string           `json:"helperText"`
	Label          string            `json:"label"`
	Multiple       bool              `json:"multiple"`
	Name           string            `json:"name"`
	OptionLabels   map[string]string `json:"optionLabels"`
	Options        []SelectOption    `json:"options"`
	Placeholder    *string           `json:"placeholder"`
	Required       bool              `json:"required"`
	Searchable     bool              `json:"searchable"`
	SearchesServer bool              `json:"searchesServer"`
}

func (s *Select) props(options []SelectOption, labels map[string]string) selectProps {
	dependsOn := s.dependsOn
	if dependsOn == nil {
		dependsOn = []string{}
	}

	return selectProps{
		DependsOn:      dependsOn,
		Disabled:       s.disabled,
		HelperText:     optionalText(s.helperText),
		Label:          s.label,
		Multiple:       s.multiple,
		Name:           s.name,
		OptionLabels:   labels,
		Options:        options,
		Placeholder:    optionalText(s.placeholder),
		Required:       s.required,
		Searchable:     s.searchable,
		SearchesServer: s.search != nil,
	}
}
