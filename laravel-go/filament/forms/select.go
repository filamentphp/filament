package forms

import (
	"errors"
	"fmt"
	"maps"
	"slices"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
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
	filament.FieldBase[*Select]

	value          func(*filament.Context) (any, error)
	dynamicDefault bool
	placeholder    filament.Prop[string]
	multiple       filament.Prop[bool]
	searchable     filament.Prop[bool]
	options        filament.Prop[[]SelectOption]
	search         func(ctx *filament.Context, search string) ([]SelectOption, error)
	resolveOptions func(ctx *filament.Context, values []string) ([]SelectOption, error)
	disableOption  func(ctx *filament.Context, value, label string) (bool, error)
	searchDebounce filament.Prop[time.Duration]
	optionsLimit   filament.Prop[int]
	caseSensitive  filament.Prop[bool]
	clearable      filament.Prop[bool]
	itemCount      itemCount
	messages       selectMessages
}

// selectMessages holds the select's own text, each sent as nil until it's
// set, which keeps the browser's English.
type selectMessages struct {
	noOptions               filament.Prop[string]
	noSearchResults         filament.Prop[string]
	searchPrompt            filament.Prop[string]
	searching               filament.Prop[string]
	searchFailed            filament.Prop[string]
	searchResults           filament.Prop[map[string]string]
	searchPlaceholder       filament.Prop[string]
	searchInputLabel        filament.Prop[string]
	removeOptionActionLabel filament.Prop[string]
	clearActionLabel        filament.Prop[string]
	maxItems                filament.Prop[string]
}

// pluralCategories are the plural categories a result count's forms may use,
// as Intl.PluralRules names them.
var pluralCategories = []string{"zero", "one", "two", "few", "many", "other"}

var _ filament.Field = (*Select)(nil)

// NewSelect returns a select for the form value name. Until
// [Select.Label] sets one, its label comes from the name: `owner_id` is
// labelled "Owner id".
func NewSelect(name string) *Select {
	field := &Select{
		clearable:      filament.NewProp[bool](true),
		searchDebounce: filament.NewProp[time.Duration](300 * time.Millisecond),
	}
	field.FieldBase = filament.NewFieldBase(field, "select", name)

	return field
}

// Options sets the options: a list, a callback that loads them from
// ctx each time the form renders, or an [filament.Expression] that the browser follows as
// the user changes the form, such as a list for each country:
//
//	import (
//		"github.com/filamentphp/filament-laravel-go"
//		"github.com/filamentphp/filament-laravel-go/forms"
//	)
//
//	forms.NewSelect("city").
//		Options(filament.Switch(
//			filament.State("country"),
//			[]forms.SelectOption{},
//			filament.Case("uk", []forms.SelectOption{
//				forms.NewSelectOption("london", "London"),
//				forms.NewSelectOption("edinburgh", "Edinburgh"),
//			}),
//		))
//
// A submitted value must be one of them unless you set [Select.SearchOptionsUsing].
// Then these options appear when the search is empty, and
// [Select.ResolveOptionsUsing] labels and validates every choice.
//
// Make each field a callback reads live with [filament.FieldBase.Live] to refresh its
// options when that field changes. Read values
// with [filament.Context.Get]. They come from the browser without validation, so
// authorize the user with ctx before querying with them.
func (s *Select) Options[V []SelectOption | func(ctx *filament.Context) ([]SelectOption, error) | filament.Expression[[]SelectOption]](options V) *Select {
	s.options = filament.NewProp[[]SelectOption](options)
	if fixedOptions, ok := any(options).([]SelectOption); ok {
		s.options = filament.NewProp[[]SelectOption](slices.Clone(fixedOptions))
	}

	return s
}

// Searchable sets whether the user can filter the options by typing: a
// bool, a callback, or an [filament.Expression] the browser follows. A select that searches
// the server always can.
func (s *Select) Searchable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](searchable V) *Select {
	s.searchable = filament.NewProp[bool](searchable)

	return s
}

// SearchOptionsUsing searches the server for options as the user types.
// Also set [Select.ResolveOptionsUsing], which resolves and validates chosen values.
//
// search and ctx.State come from the browser without validation, so
// authorize the user with ctx before querying with them.
func (s *Select) SearchOptionsUsing(search func(ctx *filament.Context, search string) ([]SelectOption, error)) *Select {
	s.search = search

	return s
}

// SearchDebounce sets how long typing must pause before a server search
// runs, 300 milliseconds until you set it: a duration or a callback. The
// browser reads it when the select first renders.
func (s *Select) SearchDebounce[V time.Duration | func(ctx *filament.Context) (time.Duration, error)](debounce V) *Select {
	s.searchDebounce = filament.NewProp[time.Duration](debounce)

	return s
}

// OptionsLimit sets the most matching options the list shows while the
// user can filter it, such as 20: an int, a callback, or an [filament.Expression] the
// browser follows. Zero shows every match. It limits what the browser
// shows, not what a search callback returns, and chosen values keep their
// labels.
func (s *Select) OptionsLimit[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](limit V) *Select {
	s.optionsLimit = filament.NewProp[int](limit)

	return s
}

// CaseSensitiveSearch sets whether filtering loaded options matches letter
// case, which it doesn't until this is true: a bool, a callback, or an
// [filament.Expression] the browser follows. The default follows the user's language. A
// server search matches in its own callback.
func (s *Select) CaseSensitiveSearch[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](caseSensitive V) *Select {
	s.caseSensitive = filament.NewProp[bool](caseSensitive)

	return s
}

// ResolveOptionsUsing resolves up to 100 exact chosen IDs in one batch,
// including for a single select. Return canonical options in any order,
// omitting unknown or unauthorized IDs. Missing and disabled options fail
// validation. Use the same access scope as the search.
func (s *Select) ResolveOptionsUsing(resolve func(ctx *filament.Context, values []string) ([]SelectOption, error)) *Select {
	s.resolveOptions = resolve

	return s
}

// DisableOptionWhen disables each option when the callback returns true,
// in addition to its explicit flag. It receives isolated field context and
// the exact option value and label. It replaces the previous predicate.
// Options expressions resolve only on the server while this is configured.
func (s *Select) DisableOptionWhen(disable func(ctx *filament.Context, value, label string) (bool, error)) *Select {
	s.disableOption = disable

	return s
}

// Multiple sets whether the user can choose several options, which makes
// the value a list: a bool, a callback that works it out from ctx each time
// the form renders, validates and fills, such as for some users only, or an
// [filament.Expression] the browser follows. A value of the other shape becomes this one: a
// list keeps its first value, and a value becomes a list of it.
func (s *Select) Multiple[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](multiple V) *Select {
	s.multiple = filament.NewProp[bool](multiple)

	return s
}

// MinItems sets the fewest options a multiple select accepts, none until it's
// set: an int, a callback, or an [filament.Expression] the browser follows. An empty
// selection fails it even when the field isn't [filament.FieldBase.Required]. A
// single select ignores it. Its message is "min_items" in
// [filament.FieldBase.ValidationMessages], in which `:min` is the minimum.
func (s *Select) MinItems[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](count V) *Select {
	s.itemCount.min = filament.NewProp[int](count)

	return s
}

// MaxItems sets the most options a multiple select accepts, none until it's
// set: an int, a callback, or an [filament.Expression] the browser follows. At the
// maximum, the user can't choose the other options, and the server rejects
// more whatever the browser sends. A single select ignores it. Its message
// is "max_items" in [filament.FieldBase.ValidationMessages], in which `:max` is the
// maximum. It doesn't raise the 100 values a select that searches the server
// accepts.
func (s *Select) MaxItems[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](count V) *Select {
	s.itemCount.max = filament.NewProp[int](count)

	return s
}

// Default sets the initial choice or ordered choices: text, a list of text,
// a callback, or an expression. Only a missing value uses the default; explicit
// nil and empty lists don't. The current mode converts a list to its first
// choice or text to a one-item list.
func (s *Select) Default[V string | []string | func(ctx *filament.Context) (string, error) | func(ctx *filament.Context) ([]string, error) | filament.Expression[string] | filament.Expression[[]string]](value V) *Select {
	switch value := any(value).(type) {
	case []string:
		s.value, s.dynamicDefault = defaultChoice[[]string](slices.Clone(value))
	case func(*filament.Context) ([]string, error), filament.Expression[[]string]:
		s.value, s.dynamicDefault = defaultChoice[[]string](value)
	default:
		s.value, s.dynamicDefault = defaultChoice[string](value)
	}

	return s
}

// Placeholder sets the text shown when nothing is chosen: a string, a
// callback, or an [filament.Expression] the browser follows. An empty text shows none.
func (s *Select) Placeholder[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](placeholder V) *Select {
	s.placeholder = filament.NewProp[string](placeholder)

	return s
}

// Clearable sets whether the user can clear a single select back to nothing
// chosen, which it can unless this is false: a bool, a callback, or an [filament.Expression]
// the browser follows. Clearing is separate from [Select.Required]: a
// required select that the user clears fails validation on submit. A
// multiple select ignores it, since each chosen option has its own remove
// button.
func (s *Select) Clearable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](clearable V) *Select {
	s.clearable = filament.NewProp[bool](clearable)

	return s
}

// NoOptionsMessage sets the message shown when the select has no options.
// Like every message and label of the select, it takes a string, a callback,
// such as one that translates it for the user's locale, or an [filament.Expression], and an
// empty text keeps the English one.
func (s *Select) NoOptionsMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *Select {
	s.messages.noOptions = filament.NewProp[string](message)

	return s
}

// NoSearchResultsMessage sets the message shown when no option matches the
// user's search.
func (s *Select) NoSearchResultsMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *Select {
	s.messages.noSearchResults = filament.NewProp[string](message)

	return s
}

// SearchPrompt sets the message a select that searches the server shows
// when the search is empty and there are no initial options.
func (s *Select) SearchPrompt[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *Select {
	s.messages.searchPrompt = filament.NewProp[string](message)

	return s
}

// SearchingMessage sets the message shown while a server search loads.
func (s *Select) SearchingMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *Select {
	s.messages.searching = filament.NewProp[string](message)

	return s
}

// SearchFailedMessage sets the message shown when a server search fails.
func (s *Select) SearchFailedMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *Select {
	s.messages.searchFailed = filament.NewProp[string](message)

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
func (s *Select) SearchResultsMessage[V map[string]string | func(ctx *filament.Context) (map[string]string, error) | filament.Expression[map[string]string]](message V) *Select {
	s.messages.searchResults = filament.NewProp[map[string]string](message)

	return s
}

// SearchPlaceholder sets the placeholder of a single select's search field.
func (s *Select) SearchPlaceholder[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](placeholder V) *Select {
	s.messages.searchPlaceholder = filament.NewProp[string](placeholder)

	return s
}

// SearchInputLabel sets the accessible label of a single select's search field,
// in which `:label` is the field's label.
func (s *Select) SearchInputLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *Select {
	s.messages.searchInputLabel = filament.NewProp[string](label)

	return s
}

// RemoveOptionActionLabel sets the accessible label of the button that removes a
// chosen option from a multiple select, in which `:label` is the option's
// label.
func (s *Select) RemoveOptionActionLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *Select {
	s.messages.removeOptionActionLabel = filament.NewProp[string](label)

	return s
}

// ClearActionLabel sets the accessible label of the button that clears the
// select, in which `:label` is the field's label.
func (s *Select) ClearActionLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *Select {
	s.messages.clearActionLabel = filament.NewProp[string](label)

	return s
}

// MaxItemsMessage sets the message the list shows once a multiple select
// holds its [Select.MaxItems], in which `:count` is the maximum.
func (s *Select) MaxItemsMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *Select {
	s.messages.maxItems = filament.NewProp[string](message)

	return s
}

// Methods returns what the select's React component calls: search, for a
// select with [Select.SearchOptionsUsing], which takes `{ "search": "..." }`.
// They only read: its changes reach the server through its form's
// afterStateUpdated.
func (s *Select) Methods() map[string]filament.Method {
	methods := map[string]filament.Method{}

	if s.search != nil {
		methods["search"] = filament.NewMethod(func(ctx *filament.Context, arguments struct {
			Search *string `json:"search"`
		},
		) ([]SelectOption, error) {
			if arguments.Search == nil {
				return nil, wire.InvalidArguments("arguments.search", "The search field is required.")
			}

			options, err := s.search(ctx.Clone(), *arguments.Search)
			if err != nil {
				return nil, err
			}

			return s.applyOptionDisabling(ctx, options)
		})
	}

	return methods
}

// BrowserState converts filled numbers and bools to text, as option values
// are, and a value of the other shape to this one's: a list keeps its first
// value, and a value becomes a list of it, without repeats. A multiple
// select filled with nil starts with nothing chosen.
func (s *Select) BrowserState(ctx *filament.Context, value any) (any, error) {
	multiple, err := s.multiple.Resolve(ctx)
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
func (s *Select) SubmittedState(ctx *filament.Context, value any) (any, error) {
	if value != nil && value != "" {
		return value, nil
	}

	multiple, err := s.multiple.Resolve(ctx)
	if err != nil || !multiple {
		return nil, err
	}

	return []any{}, nil
}

// LocalItemSupport excludes server searches and option callbacks. The mode
// must be fixed to convert a new item's default to its browser representation.
func (s *Select) LocalItemSupport() filament.LocalItemSupport {
	messages := &s.messages
	if s.search != nil || s.resolveOptions != nil || s.disableOption != nil ||
		filament.HasCallbacks(s.options, s.placeholder, s.multiple, s.searchable, s.searchDebounce,
			s.optionsLimit, s.caseSensitive, s.clearable, s.itemCount.min, s.itemCount.max,
			messages.noOptions, messages.noSearchResults, messages.searchPrompt, messages.searching,
			messages.searchFailed, messages.searchResults, messages.searchPlaceholder, messages.searchInputLabel,
			messages.removeOptionActionLabel, messages.clearActionLabel, messages.maxItems) {
		return filament.LocalItemSupport{}
	}
	_, fixedMode := s.multiple.Value()

	return filament.LocalItemSupport{Component: s, FixedDefault: !s.dynamicDefault && fixedMode}
}

// DefaultState returns Default's value, or nothing chosen.
func (s *Select) DefaultState(ctx *filament.Context) (any, error) {
	if s.value != nil {
		value, err := s.value(ctx)
		if err != nil {
			return nil, err
		}

		value, err = wire.Normalize(value)
		if err != nil || s.HasFillUsing() {
			return value, err
		}
		if value != "" {
			return s.BrowserState(ctx, value)
		}
	}

	return s.BrowserState(ctx, nil)
}

// ValidateState checks each chosen value is one of the options, or one
// ResolveOptionsUsing resolves, excluding disabled options.
func (s *Select) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	invalid := field.ValidationMessage("in", "The selected :attribute is invalid.")

	shapeFits := false

	multiple, err := s.multiple.Resolve(ctx)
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
		if required := field.RequiredError(nil); required != "" || !multiple {
			return required, nil
		}

		return s.itemCount.error(ctx, field, 0)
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

	// Resolving options may query the database, so a select that searches the
	// server accepts at most as many values as it labels when it renders,
	// whatever MaxItems or its message says.
	if s.search != nil && len(values) > maxLabels {
		return fmt.Sprintf("The %s field must not have more than %d items.", field.ValidationLabel(), maxLabels), nil
	}

	if multiple {
		if message, err := s.itemCount.error(ctx, field, len(values)); err != nil || message != "" {
			return message, err
		}
	}

	options, err := s.selectedOptions(ctx, values)
	if err != nil {
		return "", err
	}

	labels := enabledLabels(options)

	for _, value := range values {
		if _, ok := labels[value]; !ok {
			return invalid, nil
		}
	}

	return "", nil
}

// Validate reports a select that searches the server without
// ResolveOptionsUsing, or the reverse.
func (s *Select) Validate() error {
	var problems []string

	switch {
	case s.search != nil && s.resolveOptions == nil:
		problems = append(problems, "it searches the server, so it needs ResolveOptionsUsing, which resolves and validates chosen values")
	case s.search == nil && s.resolveOptions != nil:
		problems = append(problems, "it has ResolveOptionsUsing without SearchOptionsUsing, which is the only kind of select that uses it")
	}

	if debounce, ok := s.searchDebounce.Value(); ok && debounce < 0 {
		problems = append(problems, "its SearchDebounce is negative")
	}

	if limit, ok := s.optionsLimit.Value(); ok && limit < 0 {
		problems = append(problems, "its OptionsLimit is negative; use 0 to show every match")
	}

	problems = append(problems, s.itemCount.problems()...)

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

	return joinProblems(problems)
}

// joinProblems joins each problem with a field's setup into one Validate error.
func joinProblems(problems []string) error {
	errs := make([]error, 0, len(problems))
	for _, problem := range problems {
		errs = append(errs, errors.New(problem))
	}

	return errors.Join(errs...)
}

// Props returns the select's settings and options for the form's state in
// ctx, and the labels of its chosen values.
func (s *Select) Props(ctx *filament.Context, field filament.ResolvedField) (any, error) {
	options, err := s.loadedOptions(ctx)
	if err != nil {
		return nil, err
	}

	labels := map[string]string{}

	// The browser decides which values the state holds, and each label may
	// query the database, so each value is looked up once, and only the
	// first ones.
	values := selectedValues(ctx.State.Get(field.StatePath()))
	seen := map[string]bool{}
	values = slices.DeleteFunc(values, func(value string) bool {
		repeated := seen[value]
		seen[value] = true

		return repeated
	})

	values = values[:min(len(values), maxLabels)]
	selectedOptions := options
	if s.search != nil {
		selectedOptions, err = s.selectedOptions(ctx, values)
		if err != nil {
			return nil, err
		}
	}
	available := enabledLabels(selectedOptions)
	for _, option := range selectedOptions {
		if _, exists := available[option.Value]; !exists {
			available[option.Value] = option.Label
		}
	}

	for _, value := range values {
		if label, ok := available[value]; ok {
			labels[value] = label
		} else if s.search != nil {
			// Override any label remembered from an earlier search.
			labels[value] = value
		}
	}

	debounce, err := s.searchDebounce.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	if debounce < 0 || debounce > 0 && debounce < time.Millisecond {
		return nil, errors.New("filament: search debounce must be zero or at least one millisecond")
	}

	props := map[string]any{
		"searchDebounce":      debounce.Milliseconds(),
		"optionsLimit":        filament.MapProp(s.optionsLimit, limitOrNull),
		"caseSensitiveSearch": s.caseSensitive,
		"placeholder":         filament.MapProp(s.placeholder, wire.TextOrNull),
		"multiple":            s.multiple,
		"searchable":          s.searchable,
		"searchesServer":      s.search != nil,
		"options":             filament.ResolvedProp(options, s.options),
		"optionLabels":        labels,

		"clearable":               s.clearable,
		"noOptionsMessage":        filament.MapProp(s.messages.noOptions, wire.TextOrNull),
		"noSearchResultsMessage":  filament.MapProp(s.messages.noSearchResults, wire.TextOrNull),
		"searchPrompt":            filament.MapProp(s.messages.searchPrompt, wire.TextOrNull),
		"searchingMessage":        filament.MapProp(s.messages.searching, wire.TextOrNull),
		"searchFailedMessage":     filament.MapProp(s.messages.searchFailed, wire.TextOrNull),
		"searchResultsMessage":    filament.MapProp(s.messages.searchResults, formsOrNull),
		"searchPlaceholder":       filament.MapProp(s.messages.searchPlaceholder, wire.TextOrNull),
		"searchInputLabel":        filament.MapProp(s.messages.searchInputLabel, wire.TextOrNull),
		"removeOptionActionLabel": filament.MapProp(s.messages.removeOptionActionLabel, wire.TextOrNull),
		"clearActionLabel":        filament.MapProp(s.messages.clearActionLabel, wire.TextOrNull),
		"maxItemsMessage":         filament.MapProp(s.messages.maxItems, wire.TextOrNull),
	}
	maps.Copy(props, s.itemCount.props())

	if s.search != nil {
		props["searchable"] = true
	}
	if s.disableOption != nil {
		props["options"] = options
	}

	return props, nil
}

// limitOrNull returns an options limit, or nil for every match.
func limitOrNull(limit int) any {
	if limit <= 0 {
		return nil
	}

	return limit
}

func (s *Select) loadedOptions(ctx *filament.Context) ([]SelectOption, error) {
	options, err := s.options.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return s.applyOptionDisabling(ctx, options)
}

func (s *Select) applyOptionDisabling(ctx *filament.Context, options []SelectOption) ([]SelectOption, error) {
	if options == nil {
		return []SelectOption{}, nil
	}
	if s.disableOption == nil {
		return options, nil
	}
	options = slices.Clone(options)
	for index := range options {
		option := &options[index]
		if option.Disabled {
			continue
		}
		disabled, err := s.disableOption(ctx.Clone(), option.Value, option.Label)
		if err != nil {
			return nil, err
		}
		option.Disabled = disabled
	}

	return options, nil
}

func (s *Select) selectedOptions(ctx *filament.Context, values []string) ([]SelectOption, error) {
	if s.resolveOptions == nil {
		return s.loadedOptions(ctx)
	}
	if len(values) == 0 {
		return []SelectOption{}, nil
	}
	options, err := s.resolveOptions(ctx.Clone(), slices.Clone(values))
	if err != nil {
		return nil, err
	}
	requested := make(map[string]bool, len(values))
	for _, value := range values {
		requested[value] = true
	}
	matched := make(map[string]SelectOption, len(options))
	for _, option := range options {
		if requested[option.Value] {
			if previous, exists := matched[option.Value]; exists && previous != option {
				return nil, errors.New("the select resolver returned conflicting options for the same value")
			}
			matched[option.Value] = option
		}
	}
	ordered := make([]SelectOption, 0, len(matched))
	for _, value := range values {
		if option, exists := matched[value]; exists {
			ordered = append(ordered, option)
		}
	}

	return s.applyOptionDisabling(ctx, ordered)
}

func defaultChoice[T string | []string](value any) (func(*filament.Context) (any, error), bool) {
	setting := filament.NewProp[T](value)
	_, fixed := setting.Value()

	return func(ctx *filament.Context) (any, error) { return setting.Resolve(ctx) }, !fixed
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
