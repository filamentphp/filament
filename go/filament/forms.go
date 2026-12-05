package filament

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"strings"
	"unicode"

	"go.laravel.com/validation"
)

// FormState holds the values of a form's fields, as the user last sent them.
// Callbacks receive it as an argument, so a select's options can depend on
// another field.
type FormState map[string]any

// String returns the text value of the field name, or "" when it's empty or
// not text.
func (s FormState) String(name string) string {
	value, _ := s[name].(string)

	return value
}

// Decode copies the values into dst, such as a pointer to a struct with a
// json-tagged field for each one.
func (s FormState) Decode(dst any) error {
	raw, err := json.Marshal(s)
	if err != nil {
		return err
	}

	return json.Unmarshal(raw, dst)
}

// Form is a form in a page's schema. Its panel serves a route that validates
// the fields' values and passes them to the [Form.WithSubmit] handler, and a
// route that loads select options.
type Form struct {
	key         string
	schema      []Component
	submitLabel string
	fill        func(ctx context.Context) (any, error)
	submit      func(ctx context.Context, state FormState) error
}

// NewForm returns a form. key tells the page's forms apart in their URLs.
func NewForm(key string) *Form {
	return &Form{key: key, submitLabel: "Save"}
}

// WithSchema sets the fields and other components inside the form.
func (f *Form) WithSchema(components ...Component) *Form {
	f.schema = components

	return f
}

// WithSubmitLabel sets the label of the submit button.
func (f *Form) WithSubmitLabel(label string) *Form {
	f.submitLabel = label

	return f
}

// WithFill loads the form's initial values each time the page renders, such
// as a record's attributes. fill returns a value that encodes to a JSON
// object; fields without a value there use their defaults.
func (f *Form) WithFill(fill func(ctx context.Context) (any, error)) *Form {
	f.fill = fill

	return f
}

// WithSubmit handles a valid submission. state holds the values of the form's
// enabled fields; [FormState.Decode] copies them into a struct. The page then
// reloads with the form's values.
func (f *Form) WithSubmit(submit func(ctx context.Context, state FormState) error) *Form {
	f.submit = submit

	return f
}

// Node returns the form as the frontend receives it, without loading its
// values.
func (f *Form) Node() Node {
	return Node{Type: "form", Props: f.props("", FormState{}), Schema: nodes(f.schema)}
}

func (f *Form) render(sc scope) (Node, error) {
	action := sc.url + "/forms/" + f.key

	state, err := f.initialState(sc.ctx)
	if err != nil {
		return Node{}, err
	}

	children, err := renderAll(f.schema, scope{ctx: sc.ctx, url: sc.url, state: state})
	if err != nil {
		return Node{}, err
	}

	return Node{Type: "form", Props: f.props(action, state), Schema: children}, nil
}

func (f *Form) props(action string, state FormState) map[string]any {
	return map[string]any{
		"action":      action,
		"optionsUrl":  action + "/options",
		"state":       state,
		"submitLabel": f.submitLabel,
	}
}

func (f *Form) fields() []field {
	var fields []field

	var collect func(components []Component)
	collect = func(components []Component) {
		for _, component := range components {
			switch component := component.(type) {
			case field:
				fields = append(fields, component)
			case *Section:
				collect(component.schema)
			}
		}
	}
	collect(f.schema)

	return fields
}

// initialState returns each field's default, replaced by any filled value.
func (f *Form) initialState(ctx context.Context) (FormState, error) {
	filled := FormState{}

	if f.fill != nil {
		value, err := f.fill(ctx)
		if err != nil {
			return nil, err
		}

		raw, err := json.Marshal(value)
		if err != nil {
			return nil, fmt.Errorf("filament: encoding the values of the form %q: %w", f.key, err)
		}

		if err := json.Unmarshal(raw, &filled); err != nil {
			return nil, fmt.Errorf("filament: the values of the form %q aren't a JSON object: %w", f.key, err)
		}
	}

	state := FormState{}
	for _, field := range f.fields() {
		if value, ok := filled[field.fieldName()]; ok {
			state[field.fieldName()] = value
		} else {
			state[field.fieldName()] = field.defaultValue()
		}
	}

	return state, nil
}

// handleSubmit validates submitted values and passes the enabled fields'
// values to the submit handler. It returns the validation errors, if any.
func (f *Form) handleSubmit(ctx context.Context, input map[string]any) (validation.Errors, error) {
	state := FormState(input)
	values := FormState{}

	var invalid validation.Errors

	for _, field := range f.fields() {
		if field.isDisabled() {
			continue
		}

		value, ok := input[field.fieldName()]
		if !ok {
			value = field.defaultValue()
		}

		message, err := field.validate(ctx, value, state)
		if err != nil {
			return nil, err
		}

		if message != "" {
			invalid.Add(field.fieldName(), message)
		} else {
			values[field.fieldName()] = value
		}
	}

	if len(invalid) > 0 {
		return invalid, nil
	}

	if f.submit == nil {
		return nil, nil
	}

	return nil, f.submit(ctx, values)
}

// options returns the options of the select name: the ones matching search
// for a select that searches the server, otherwise its options for state. ok
// is false when the form has no such select.
func (f *Form) options(ctx context.Context, name string, search *string, state FormState) ([]SelectOption, bool, error) {
	for _, field := range f.fields() {
		selectField, isSelect := field.(*Select)
		if !isSelect || selectField.name != name {
			continue
		}

		var (
			options []SelectOption
			err     error
		)

		if search != nil && selectField.search != nil {
			options, err = selectField.search(ctx, state, *search)
		} else {
			options, err = selectField.resolveOptions(ctx, state)
		}

		if options == nil {
			options = []SelectOption{}
		}

		return options, true, err
	}

	return nil, false, nil
}

// field is a component whose value a form submits.
type field interface {
	Component
	renderer
	fieldName() string
	isDisabled() bool
	defaultValue() any
	// validate returns the validation message for value, or "" when it's valid.
	validate(ctx context.Context, value any, state FormState) (string, error)
}

// TextInput is a single-line text field.
type TextInput struct {
	name        string
	label       string
	kind        string
	value       string
	placeholder string
	helperText  string
	prefix      string
	suffix      string
	required    bool
	disabled    bool
	maxLength   int
}

// NewTextInput returns a text input for the form value name, labelled with
// the name until [TextInput.WithLabel] sets one.
func NewTextInput(name string) *TextInput {
	return &TextInput{name: name, label: name, kind: "text"}
}

// WithLabel sets the label shown above the input.
func (t *TextInput) WithLabel(label string) *TextInput {
	t.label = label

	return t
}

// Email accepts only email addresses, and shows the email keyboard on phones.
func (t *TextInput) Email() *TextInput {
	t.kind = "email"

	return t
}

// WithDefault sets the value the input starts with when the form has none.
func (t *TextInput) WithDefault(value string) *TextInput {
	t.value = value

	return t
}

// WithPlaceholder sets the text shown in the empty input.
func (t *TextInput) WithPlaceholder(placeholder string) *TextInput {
	t.placeholder = placeholder

	return t
}

// WithHelperText sets the text shown under the input.
func (t *TextInput) WithHelperText(text string) *TextInput {
	t.helperText = text

	return t
}

// WithPrefix shows text before the input, such as https://.
func (t *TextInput) WithPrefix(prefix string) *TextInput {
	t.prefix = prefix

	return t
}

// WithSuffix shows text after the input, such as a unit.
func (t *TextInput) WithSuffix(suffix string) *TextInput {
	t.suffix = suffix

	return t
}

// Required requires a value.
func (t *TextInput) Required() *TextInput {
	t.required = true

	return t
}

// Disabled stops the user changing the value. The form doesn't submit it.
func (t *TextInput) Disabled() *TextInput {
	t.disabled = true

	return t
}

// WithMaxLength limits the value to this many characters.
func (t *TextInput) WithMaxLength(length int) *TextInput {
	t.maxLength = length

	return t
}

func (t *TextInput) fieldName() string { return t.name }

func (t *TextInput) isDisabled() bool { return t.disabled }

func (t *TextInput) defaultValue() any { return t.value }

func (t *TextInput) validate(_ context.Context, value any, _ FormState) (string, error) {
	label := strings.ToLower(t.label)

	text, ok := value.(string)
	if !ok && value != nil {
		return fmt.Sprintf("The %s field must be a string.", label), nil
	}

	switch {
	case strings.TrimSpace(text) == "":
		if t.required {
			return fmt.Sprintf("The %s field is required.", label), nil
		}
	case t.maxLength > 0 && len([]rune(text)) > t.maxLength:
		return fmt.Sprintf("The %s field must not be greater than %d characters.", label, t.maxLength), nil
	case t.kind == "email" && !isEmail(text):
		return fmt.Sprintf("The %s field must be a valid email address.", label), nil
	}

	return "", nil
}

func isEmail(text string) bool {
	local, domain, found := strings.Cut(text, "@")

	return found && local != "" && strings.Contains(domain, ".") && !strings.Contains(domain, "@") &&
		!strings.ContainsFunc(text, unicode.IsSpace)
}

// Node returns the text input as the frontend receives it.
func (t *TextInput) Node() Node {
	props := map[string]any{
		"name":        t.name,
		"label":       t.label,
		"type":        t.kind,
		"placeholder": nullable(t.placeholder),
		"helperText":  nullable(t.helperText),
		"prefix":      nullable(t.prefix),
		"suffix":      nullable(t.suffix),
		"required":    t.required,
		"disabled":    t.disabled,
		"maxLength":   nil,
	}
	if t.maxLength > 0 {
		props["maxLength"] = t.maxLength
	}

	return Node{Type: "text-input", Props: props}
}

func (t *TextInput) render(scope) (Node, error) {
	return t.Node(), nil
}

// nullable sends an empty string as null, like an unset option.
func nullable(text string) any {
	if text == "" {
		return nil
	}

	return text
}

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
