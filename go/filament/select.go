package filament

import (
	"context"
	"fmt"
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
	fieldBase[*Select]

	value         string
	placeholder   string
	multiple      bool
	searchable    bool
	dependsOn     []string
	staticOptions []SelectOption
	optionsUsing  func(ctx *Context) ([]SelectOption, error)
	search        func(ctx *Context, search string) ([]SelectOption, error)
	optionLabel   func(ctx *Context, value string) (string, bool, error)
}

// NewSelect returns a select for the form value name. Until
// [Select.WithLabel] sets one, its label comes from the name, as in Filament
// PHP: `owner_id` is labelled "Owner id".
func NewSelect(name string) *Select {
	field := &Select{}
	field.fieldBase = newFieldBase(field, name)

	return field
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
// Read the values from ctx.State. When the options reload, they come from the
// browser without validation, so authorize the user with ctx before querying
// with them.
func (s *Select) WithOptionsUsing(options func(ctx *Context) ([]SelectOption, error)) *Select {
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
// search and ctx.State come from the browser without validation, so
// authorize the user with ctx before querying with them.
func (s *Select) WithSearchUsing(search func(ctx *Context, search string) ([]SelectOption, error)) *Select {
	s.searchable = true
	s.search = search

	return s
}

// WithOptionLabelUsing finds the label of a chosen value of a select that
// searches the server, such as its saved value. ok is false when the value is
// invalid, so this callback is the select's validation: it must only accept
// the values that [Select.WithSearchUsing] can return to this user.
func (s *Select) WithOptionLabelUsing(label func(ctx *Context, value string) (text string, ok bool, err error)) *Select {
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

// Key returns the select's name, so its form's key and its name, such as
// `settings.city`, address its methods.
func (s *Select) Key() string { return s.name }

// Methods returns what the select's React component calls: options, which
// loads the options for the form's values when a field named in
// [Select.DependsOn] changes, and search, for a select with
// [Select.WithSearchUsing], which takes `{ "search": "..." }`. Like every
// field, it also has afterStateUpdated with [Select.WithAfterStateUpdated].
func (s *Select) Methods() map[string]Method {
	methods := map[string]Method{
		"options": NewMethod(func(ctx *Context, _ struct{}) ([]SelectOption, error) {
			options, err := s.resolveOptions(ctx, ctx.State)
			if options == nil {
				options = []SelectOption{}
			}

			return options, err
		}),
	}

	if s.search != nil {
		methods["search"] = NewMethod(func(ctx *Context, arguments struct {
			Search *string `json:"search"`
		},
		) ([]SelectOption, error) {
			if arguments.Search == nil {
				return nil, invalidArguments("arguments.search", "The search field is required.")
			}

			options, err := s.search(ctx, *arguments.Search)
			if options == nil {
				options = []SelectOption{}
			}

			return options, err
		})
	}

	return methods
}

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
		return s.optionsUsing(newContext(ctx, state))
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
		return s.optionLabel(newContext(ctx, state), value)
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
func (s *Select) Render(ctx *Context) (Node, error) {
	state := ctx.State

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
	AfterStateUpdated bool              `json:"afterStateUpdated"`
	DependsOn         []string          `json:"dependsOn"`
	Disabled          bool              `json:"disabled"`
	HelperText        *string           `json:"helperText"`
	Label             string            `json:"label"`
	Multiple          bool              `json:"multiple"`
	Name              string            `json:"name"`
	OptionLabels      map[string]string `json:"optionLabels"`
	Options           []SelectOption    `json:"options"`
	Placeholder       *string           `json:"placeholder"`
	Required          bool              `json:"required"`
	Searchable        bool              `json:"searchable"`
	SearchesServer    bool              `json:"searchesServer"`
}

func (s *Select) props(options []SelectOption, labels map[string]string) selectProps {
	dependsOn := s.dependsOn
	if dependsOn == nil {
		dependsOn = []string{}
	}

	return selectProps{
		AfterStateUpdated: s.afterUpdated != nil && !s.disabled,
		DependsOn:         dependsOn,
		Disabled:          s.disabled,
		HelperText:        optionalText(s.helperText),
		Label:             s.label,
		Multiple:          s.multiple,
		Name:              s.name,
		OptionLabels:      labels,
		Options:           options,
		Placeholder:       optionalText(s.placeholder),
		Required:          s.required,
		Searchable:        s.searchable,
		SearchesServer:    s.search != nil,
	}
}
