package filament

import (
	"context"
	"fmt"
	"maps"
	"slices"
	"strconv"
	"strings"
)

// SelectOption is one option of a [Select]: the value the form submits and
// the label the user sees.
type SelectOption struct {
	Value    string `json:"value"`
	Label    string `json:"label"`
	Disabled bool   `json:"disabled,omitzero"`
}

// NewSelectOption returns an option with this value and label. For one that
// the user sees but can't choose, and that the form rejects, set Disabled.
func NewSelectOption(value, label string) SelectOption {
	return SelectOption{Value: value, Label: label}
}

// Select is a field for choosing one option, or several with
// [Select.Multiple]. Options can be fixed, depend on other fields' values, or
// come from a server search as the user types. Options that depend on another
// field follow it when that field is [Select.Live].
type Select struct {
	FieldBase[*Select]

	value       Prop[string]
	placeholder Prop[string]
	multiple    Prop[bool]
	searchable  Prop[bool]
	defaulted   bool
	options     Prop[[]SelectOption]
	search      func(ctx *Context, search string) ([]SelectOption, error)
	optionLabel func(ctx *Context, value string) (string, bool, error)
	clearable   Prop[bool]
	messages    selectMessages
}

// selectMessages holds the select's own text, each sent as nil until it's
// set, which keeps the browser's English.
type selectMessages struct {
	noOptions               Prop[string]
	noSearchResults         Prop[string]
	searchPrompt            Prop[string]
	searching               Prop[string]
	searchFailed            Prop[string]
	searchResults           Prop[map[string]string]
	searchPlaceholder       Prop[string]
	searchInputLabel        Prop[string]
	removeOptionActionLabel Prop[string]
	clearActionLabel        Prop[string]
}

// pluralCategories are the plural categories a result count's forms may use,
// as Intl.PluralRules names them.
var pluralCategories = []string{"zero", "one", "two", "few", "many", "other"}

// NewSelect returns a select for the form value name. Until
// [Select.Label] sets one, its label comes from the name: `owner_id` is
// labelled "Owner id".
func NewSelect(name string) *Select {
	field := &Select{clearable: fixed(true)}
	field.FieldBase = NewFieldBase(field, "select", name)

	return field
}

// Options sets the options: a list, a callback that loads them from
// ctx each time the form renders, or an [Expression] that the browser follows as
// the user changes the form, such as a list for each country:
//
//	Options(filament.Switch(filament.State("country"), []filament.SelectOption{},
//		filament.Case("uk", ukCities)))
//
// A submitted value must be one of them. A callback runs again only when a
// [Select.Live] field changes, so make each field it reads live. Read the
// values from ctx.State. After the page loads, they come from the browser
// without validation, so authorize the user with ctx before querying with
// them.
func (s *Select) Options[V []SelectOption | func(ctx *Context) ([]SelectOption, error) | Expression[[]SelectOption]](options V) *Select {
	s.options = NewProp[[]SelectOption](options)
	if fixedOptions, ok := any(options).([]SelectOption); ok {
		s.options = fixed(slices.Clone(fixedOptions))
	}

	return s
}

// Searchable sets whether the user can filter the options by typing: a
// bool, a callback, or an [Expression] the browser follows. A select that searches
// the server always can.
func (s *Select) Searchable[V bool | func(ctx *Context) (bool, error) | Expression[bool]](searchable V) *Select {
	s.searchable = NewProp[bool](searchable)

	return s
}

// SearchUsing searches the server for options as the user types, such as
// records in a large table. Also set [Select.OptionLabelUsing], which
// labels and validates chosen values.
//
// search and ctx.State come from the browser without validation, so
// authorize the user with ctx before querying with them.
func (s *Select) SearchUsing(search func(ctx *Context, search string) ([]SelectOption, error)) *Select {
	s.search = search

	return s
}

// OptionLabelUsing finds the label of a chosen value of a select that
// searches the server, such as its saved value. ok is false when the value is
// invalid, so this callback is the select's validation: it must only accept
// the values that [Select.SearchUsing] can return to this user.
func (s *Select) OptionLabelUsing(label func(ctx *Context, value string) (text string, ok bool, err error)) *Select {
	s.optionLabel = label

	return s
}

// Multiple sets whether the user can choose several options, which makes
// the value a list: a bool, a callback that works it out from ctx each time
// the form renders, validates and fills, such as for some users only, or an
// [Expression] the browser follows. A value of the other shape becomes this one: a
// list keeps its first value, and a value becomes a list of it.
func (s *Select) Multiple[V bool | func(ctx *Context) (bool, error) | Expression[bool]](multiple V) *Select {
	s.multiple = NewProp[bool](multiple)

	return s
}

// Default sets the value the select starts with when the form has none:
// a string, or a callback that works it out from ctx, such as from the user's
// settings. An empty text chooses none. A multiple select starts with no
// values, ignores a callback's, and can't have a fixed one.
func (s *Select) Default[V string | func(ctx *Context) (string, error) | Expression[string]](value V) *Select {
	s.value = NewProp[string](value)
	text, ok := any(value).(string)
	s.defaulted = ok && text != ""

	return s
}

// Placeholder sets the text shown when nothing is chosen: a string, a
// callback, or an [Expression] the browser follows. An empty text shows none.
func (s *Select) Placeholder[V string | func(ctx *Context) (string, error) | Expression[string]](placeholder V) *Select {
	s.placeholder = NewProp[string](placeholder)

	return s
}

// Clearable sets whether the user can clear a single select back to nothing
// chosen, which it can unless this is false: a bool, a callback, or an [Expression]
// the browser follows. Clearing is separate from [Select.Required]: a
// required select that the user clears fails validation on submit. A
// multiple select ignores it, since each chosen option has its own remove
// button.
func (s *Select) Clearable[V bool | func(ctx *Context) (bool, error) | Expression[bool]](clearable V) *Select {
	s.clearable = NewProp[bool](clearable)

	return s
}

// NoOptionsMessage sets the message shown when the select has no options.
// Like every message and label of the select, it takes a string, a callback,
// such as one that translates it for the user's locale, or an [Expression], and an
// empty text keeps the English one.
func (s *Select) NoOptionsMessage[V string | func(ctx *Context) (string, error) | Expression[string]](message V) *Select {
	s.messages.noOptions = NewProp[string](message)

	return s
}

// NoSearchResultsMessage sets the message shown when no option matches the
// user's search.
func (s *Select) NoSearchResultsMessage[V string | func(ctx *Context) (string, error) | Expression[string]](message V) *Select {
	s.messages.noSearchResults = NewProp[string](message)

	return s
}

// SearchPrompt sets the message a select that searches the server shows
// before the user types.
func (s *Select) SearchPrompt[V string | func(ctx *Context) (string, error) | Expression[string]](message V) *Select {
	s.messages.searchPrompt = NewProp[string](message)

	return s
}

// SearchingMessage sets the message shown while a server search loads.
func (s *Select) SearchingMessage[V string | func(ctx *Context) (string, error) | Expression[string]](message V) *Select {
	s.messages.searching = NewProp[string](message)

	return s
}

// SearchFailedMessage sets the message shown when a server search fails.
func (s *Select) SearchFailedMessage[V string | func(ctx *Context) (string, error) | Expression[string]](message V) *Select {
	s.messages.searchFailed = NewProp[string](message)

	return s
}

// SearchResultsMessage sets the message that counts a server search's
// results, with a form for each plural category the language uses (zero,
// one, two, few, many and other), in which `:count` is the number, such as
// `map[string]string{"one": ":count result", "other": ":count results"}`.
// Set the optional "locale" entry to the text's language, including after
// translation fallback. The browser selects a cardinal form and formats
// `:count` in that language, or the page's language when omitted, then uses
// other, which every message needs. An empty map keeps the English one.
func (s *Select) SearchResultsMessage[V map[string]string | func(ctx *Context) (map[string]string, error) | Expression[map[string]string]](message V) *Select {
	s.messages.searchResults = NewProp[map[string]string](message)

	return s
}

// SearchPlaceholder sets the placeholder of a single select's search field.
func (s *Select) SearchPlaceholder[V string | func(ctx *Context) (string, error) | Expression[string]](placeholder V) *Select {
	s.messages.searchPlaceholder = NewProp[string](placeholder)

	return s
}

// SearchInputLabel sets the accessible label of a single select's search field,
// in which `:label` is the field's label.
func (s *Select) SearchInputLabel[V string | func(ctx *Context) (string, error) | Expression[string]](label V) *Select {
	s.messages.searchInputLabel = NewProp[string](label)

	return s
}

// RemoveOptionActionLabel sets the accessible label of the button that removes a
// chosen option from a multiple select, in which `:label` is the option's
// label.
func (s *Select) RemoveOptionActionLabel[V string | func(ctx *Context) (string, error) | Expression[string]](label V) *Select {
	s.messages.removeOptionActionLabel = NewProp[string](label)

	return s
}

// ClearActionLabel sets the accessible label of the button that clears the
// select, in which `:label` is the field's label.
func (s *Select) ClearActionLabel[V string | func(ctx *Context) (string, error) | Expression[string]](label V) *Select {
	s.messages.clearActionLabel = NewProp[string](label)

	return s
}

// Methods returns what the select's React component calls: search, for a
// select with [Select.SearchUsing], which takes `{ "search": "..." }`.
// They only read: its changes reach the server through its form's
// afterStateUpdated.
func (s *Select) Methods() map[string]Method {
	methods := map[string]Method{}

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

// BrowserState converts filled numbers and bools to text, as option values
// are, and a value of the other shape to this one's: a list keeps its first
// value, and a value becomes a list of it, without repeats. A multiple
// select filled with nil starts with nothing chosen.
func (s *Select) BrowserState(ctx *Context, value any) (any, error) {
	multiple, err := s.multiple.resolve(ctx, ctx.State)
	if err != nil {
		return nil, err
	}

	items, isList := value.([]any)

	switch {
	case !isList && multiple && (value == nil || value == ""):
		return []any{}, nil
	case !isList && multiple:
		return []any{textOf(value)}, nil
	case !isList:
		return textOf(value), nil
	case !multiple && len(items) == 0:
		return nil, nil
	case !multiple:
		return textOf(items[0]), nil
	}

	// A value chosen twice counts once, as the browser can't choose it
	// twice.
	converted := make([]any, 0, len(items))
	seen := map[string]bool{}

	for _, item := range items {
		item = textOf(item)

		if text, isText := item.(string); isText {
			if seen[text] {
				continue
			}

			seen[text] = true
		}

		converted = append(converted, item)
	}

	return converted, nil
}

// SubmittedState submits nil for a single select with nothing chosen,
// whether or not the app converts empty strings itself, and an empty list
// for a multiple select the browser still holds as nil.
func (s *Select) SubmittedState(ctx *Context, value any) (any, error) {
	if value != nil && value != "" {
		return value, nil
	}

	multiple, err := s.multiple.resolve(ctx, ctx.State)
	if err != nil || !multiple {
		return nil, err
	}

	return []any{}, nil
}

// DefaultState returns Default's value, or nothing chosen.
func (s *Select) DefaultState(ctx *Context) (any, error) {
	multiple, err := s.multiple.resolve(ctx, ctx.State)
	if err != nil || multiple {
		return []any{}, err
	}

	value, err := s.value.resolve(ctx, ctx.State)
	if err != nil || value == "" {
		return nil, err
	}

	return value, nil
}

// ValidateState checks each chosen value is one of the options, or one
// OptionLabelUsing labels.
func (s *Select) ValidateState(ctx *Context, value any, field ResolvedField) (string, error) {
	state := ctx.State
	invalid := field.ValidationMessage("in", "The selected :attribute is invalid.")

	shapeFits := false

	multiple, err := s.multiple.resolve(ctx, state)
	if err != nil {
		return "", err
	}

	if multiple {
		// A multiple select the browser still holds as nil, such as when the
		// field that makes it multiple isn't live, is empty.
		items, isList := value.([]any)
		shapeFits = value == nil || isList && len(selectedValues(items)) == len(items)
	} else {
		_, isText := value.(string)
		shapeFits = value == nil || isText
	}

	if !shapeFits {
		return invalid, nil
	}

	values := selectedValues(value)
	if len(values) == 0 {
		return field.RequiredError(nil), nil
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

	// Each label from OptionLabelUsing may query the database, so a
	// select that searches the server accepts at most as many values as it
	// labels when it renders.
	if s.search != nil && len(values) > maxLabels {
		message := field.ValidationMessage("max_items", "The :attribute field must not have more than :max items.")

		return strings.ReplaceAll(message, ":max", strconv.Itoa(maxLabels)), nil
	}

	options, err := s.loadedOptions(ctx, state)
	if err != nil {
		return "", err
	}

	labels := enabledLabels(options)

	for _, value := range values {
		_, ok, err := s.labelOf(ctx, value, labels, state)
		if err != nil {
			return "", err
		}

		if !ok {
			return invalid, nil
		}
	}

	return "", nil
}

// Problems reports a select that searches the server without
// OptionLabelUsing, or the reverse, and a multiple select with a default.
func (s *Select) Problems() []string {
	var problems []string

	switch {
	case s.search != nil && s.optionLabel == nil:
		problems = append(problems, "it searches the server, so it needs OptionLabelUsing, which labels and validates chosen values")
	case s.search == nil && s.optionLabel != nil:
		problems = append(problems, "it has OptionLabelUsing without SearchUsing, which is the only kind of select that uses it")
	}

	if multiple, ok := s.multiple.Value(); ok && multiple && s.defaulted {
		problems = append(problems, "it has Default, which a multiple select doesn't support")
	}

	if forms, ok := s.messages.searchResults.Value(); ok && len(forms) > 0 {
		for _, category := range slices.Sorted(maps.Keys(forms)) {
			if category != "locale" && !slices.Contains(pluralCategories, category) {
				problems = append(problems, fmt.Sprintf("its SearchResultsMessage has the form %q, which isn't one of %s", category, strings.Join(pluralCategories, ", ")))
			}
		}

		if _, ok := forms["other"]; !ok {
			problems = append(problems, `its SearchResultsMessage has no "other" form, which every language uses`)
		}
	}

	return problems
}

// Props returns the select's settings and options for the form's state in
// ctx, and the labels of its chosen values.
func (s *Select) Props(ctx *Context, field ResolvedField) (any, error) {
	state := ctx.State

	options, err := s.loadedOptions(ctx, state)
	if err != nil {
		return nil, err
	}

	enabled := enabledLabels(options)
	labels := map[string]string{}

	// The browser decides which values the state holds, and each label may
	// query the database, so each value is looked up once, and only the
	// first ones.
	values := selectedValues(state.Get(field.StatePath()))
	seen := map[string]bool{}
	values = slices.DeleteFunc(values, func(value string) bool {
		repeated := seen[value]
		seen[value] = true

		return repeated
	})

	for _, value := range values[:min(len(values), maxLabels)] {
		label, ok, err := s.labelOf(ctx, value, enabled, state)
		if err != nil {
			return nil, err
		}

		if ok {
			labels[value] = label
		}
	}

	props := map[string]any{
		"placeholder":    MapProp(s.placeholder, textOrNull),
		"multiple":       s.multiple,
		"searchable":     s.searchable,
		"searchesServer": s.search != nil,
		"options":        ResolvedProp(options, s.options),
		"optionLabels":   labels,

		"clearable":               s.clearable,
		"noOptionsMessage":        MapProp(s.messages.noOptions, textOrNull),
		"noSearchResultsMessage":  MapProp(s.messages.noSearchResults, textOrNull),
		"searchPrompt":            MapProp(s.messages.searchPrompt, textOrNull),
		"searchingMessage":        MapProp(s.messages.searching, textOrNull),
		"searchFailedMessage":     MapProp(s.messages.searchFailed, textOrNull),
		"searchResultsMessage":    MapProp(s.messages.searchResults, formsOrNull),
		"searchPlaceholder":       MapProp(s.messages.searchPlaceholder, textOrNull),
		"searchInputLabel":        MapProp(s.messages.searchInputLabel, textOrNull),
		"removeOptionActionLabel": MapProp(s.messages.removeOptionActionLabel, textOrNull),
		"clearActionLabel":        MapProp(s.messages.clearActionLabel, textOrNull),
	}

	if s.search != nil {
		props["searchable"] = true
		props["options"] = options
	}

	return props, nil
}

// loadedOptions returns the options the page shows: none for a select that
// searches the server, since they come from each search.
func (s *Select) loadedOptions(ctx context.Context, state *FormState) ([]SelectOption, error) {
	if s.search != nil {
		return []SelectOption{}, nil
	}

	options, err := s.options.resolve(ctx, state)
	if options == nil {
		options = []SelectOption{}
	}

	return options, err
}

// formsOrNull returns a plural message's forms, or nil when it has none, as
// the browser receives an unset message.
func formsOrNull(forms map[string]string) any {
	if len(forms) == 0 {
		return nil
	}

	return forms
}

// maxLabels is the most chosen values a select looks up labels for when it
// renders, and the most a select that searches the server accepts.
const maxLabels = 100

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

// enabledLabels returns the label of each enabled option by value, the first
// one's where options share a value, so each chosen value's label is one
// lookup.
func enabledLabels(options []SelectOption) map[string]string {
	labels := make(map[string]string, len(options))

	for _, option := range options {
		if _, seen := labels[option.Value]; !seen && !option.Disabled {
			labels[option.Value] = option.Label
		}
	}

	return labels
}

// labelOf returns the label of a chosen value: from the
// [Select.OptionLabelUsing] callback for a select that searches the
// server, otherwise from labels, those of its enabled options. ok is false
// when the value is invalid.
func (s *Select) labelOf(ctx context.Context, value string, labels map[string]string, state *FormState) (string, bool, error) {
	if s.search != nil && s.optionLabel != nil {
		return s.optionLabel(newContext(ctx, state), value)
	}

	label, ok := labels[value]

	return label, ok, nil
}
