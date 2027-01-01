package forms

import (
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"math"
	"slices"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// SelectOption is one option of a [Select] or [Radio]: the value the form
// submits and the label the user sees. For selects, [NewSelectOptionGroup]
// makes a group of options shown under Label, with no value of its own.
type SelectOption = filament.SelectOption

// SelectOptionPage holds one page of matching options and whether another page follows.
type SelectOptionPage struct {
	Options []SelectOption `json:"options"`
	HasMore bool           `json:"hasMore"`
}

// NewSelectOption keeps the original key, which a [Select] or [Radio] submits
// database comparisons use. The browser and DisableOptionWhen see its string
// representation and plain text.
func NewSelectOption[K filament.SelectOptionKey, V string | filament.HTMLString](value K, label V) SelectOption {
	return filament.NewSelectOption(value, label)
}

// SelectOptions keeps each typed key and resolves its label and description
// when the field renders, in the current request's locale.
func SelectOptions[T filament.SelectOptionKey](values ...T) []SelectOption {
	options := make([]SelectOption, len(values))
	for index, value := range values {
		options[index] = fields.NewEnumOption(value).(SelectOption)
	}

	return options
}

// NewSelectOptionGroup returns a group of options shown together under
// label. Its options are disabled, searched, labelled and validated like
// any other, and its label is never a value. Groups cannot contain groups.
func NewSelectOptionGroup(label string, options ...SelectOption) SelectOption {
	return SelectOption{Label: label, Options: append([]SelectOption{}, options...)}
}

// optionLabelsFunc looks up the options that label chosen values.
type optionLabelsFunc = func(ctx *filament.Context, values []string) ([]SelectOption, error)

func init() {
	fields.WrapLabelLookup = func(field, wrap any) {
		if s := field.(*Select); s.optionLabels != nil {
			s.optionLabels = wrap.(func(optionLabelsFunc) optionLabelsFunc)(s.optionLabels)
		}
	}
}

// Select is a field for choosing one option, or several with
// [Select.Multiple]. Options can be fixed, depend on other fields' values, or
// come from a server search as the user types. Options that depend on another
// field follow it when that field is [Select.Live].
type Select struct {
	selectField[*Select]
	Affixes[*Select]

	loadingPlaceholder filament.Prop[string]
	native             filament.Prop[bool]
	management         optionManagement
	searchDebounce     filament.Prop[time.Duration]
	optionsLimit       filament.Prop[int]
	searchLabels       filament.Prop[bool]
	searchValues       filament.Prop[bool]
	wrapLabels         filament.Prop[bool]
	selectable         filament.Prop[bool]
	messages           selectMessages
}

type selectField[Self filament.Field] struct {
	filament.FieldBase[Self]
	relationshipField[Self]
	self Self

	// stateName is the name NewSelect took, which reads the select's value
	// beside its sibling items'.
	stateName      string
	value          func(*filament.Context) (any, error)
	dynamicDefault bool
	defaultFills   bool
	placeholder    filament.Prop[string]
	hasPlaceholder bool
	multiple       filament.Prop[bool]
	hasMultiple    bool
	searchable     filament.Prop[bool]
	hasSearchable  bool
	options        filament.Prop[[]SelectOption]
	search         func(ctx *filament.Context, search *string) ([]SelectOption, error)
	optionsPage    func(ctx *filament.Context, search *string, page, perPage int) (SelectOptionPage, error)
	optionLabels   func(ctx *filament.Context, values []string) ([]SelectOption, error)
	disabling      optionDisabling
	itemCount      itemCount
	boolean        bool
	trueLabel      *string
	falseLabel     *string
}

// selectMessages holds the select's own text, each sent as Classic's English
// until it's set to text that isn't blank.
type selectMessages struct {
	noOptions       filament.Prop[string]
	noSearchResults filament.Prop[string]
	searchPrompt    filament.Prop[string]
	searching       filament.Prop[string]
	maxItems        filament.Prop[string]
}

var _ filament.Field = (*Select)(nil)

// NewSelect returns a select for the form value name. Until
// [Select.Label] sets one, its label comes from the name: `owner_id` is
// labelled "Owner id".
func NewSelect(name string) *Select {
	field := &Select{
		native:         filament.NewProp[bool](true),
		management:     optionManagement{createHeading: filament.NewProp[string](translated("filament-forms::components.select.actions.create_option.modal.heading")), editHeading: filament.NewProp[string](translated("filament-forms::components.select.actions.edit_option.modal.heading"))},
		searchDebounce: filament.NewProp[time.Duration](time.Second),
		optionsLimit:   filament.NewProp[int](50),
		searchLabels:   filament.NewProp[bool](true),
		wrapLabels:     filament.NewProp[bool](true),
		selectable:     filament.NewProp[bool](true),
	}
	field.init(field, name, "select")
	field.Affixes = NewAffixes(field)

	return field
}

func (s *selectField[Self]) init(self Self, name, kind string) {
	*s = selectField[Self]{FieldBase: filament.NewFieldBase(self, kind, name), relationshipField: relationshipField[Self]{self: self}, self: self, stateName: name}
	fields.DescribeInputUsing(self, s.jsonSchema, s.requiresValue, func() bool { return s.defaultFills })
	fields.InspectSettingsUsing(self, func() map[string]any { return map[string]any{"multiple": s.multiple} })
}

// NewSelectFromAttribute returns a select named after the case, with its
// attribute's label, rules and options set by [filament.Attribute.Options].
// Without them, the options come from the field type of each request's
// subject, as [filament.Attribute.GetOptions] infers them.
func NewSelectFromAttribute(attributeCase filament.HasAttribute) *Select {
	field := filament.FromAttribute(attributeCase, NewSelect)
	switch options := fields.AttributeOptions(attributeCase.Attribute()).(type) {
	case []SelectOption:
		field.Options(options)
	case func(*filament.Context) ([]SelectOption, error):
		field.Options(options)
	case filament.Expression[[]SelectOption]:
		field.Options(options)
	}

	return field
}

// NewSelectFromPivotAttribute returns a select for a value on the link to the
// parent record, named pivot.{name}, with its attribute's label, rules and
// options, as [filament.FromPivotAttribute] describes. The attribute must set
// its options with [filament.Attribute.Options].
func NewSelectFromPivotAttribute(attributeCase filament.HasAttribute) *Select {
	field := filament.FromPivotAttribute(attributeCase, NewSelect)
	switch options := pivotOptions(attributeCase).(type) {
	case []SelectOption:
		field.Options(options)
	case func(*filament.Context) ([]SelectOption, error):
		field.Options(options)
	case filament.Expression[[]SelectOption]:
		field.Options(options)
	}

	return field
}

// The form's subject is the related record, so a pivot field can't infer
// options from a field of the join model.
func pivotOptions(attributeCase filament.HasAttribute) any {
	attribute := attributeCase.Attribute()
	options := fields.PivotOptions(attribute)
	if options == nil {
		panic(fmt.Sprintf("filament: define the options of pivot attribute %q on the attribute", attribute.Name()))
	}

	return options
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
// Fixed options may also be value and label pairs:
//
//	import "github.com/filamentphp/filament-laravel-go/forms"
//
//	forms.NewSelect("status").
//		Options([][2]string{{"draft", "Draft"}, {"published", "Published"}})
//
// Put options under a label with [NewSelectOptionGroup]. A submitted value
// must be one of the enabled options, in a group or not.
//
// Remote callbacks take a *string search after ctx. It is nil for initial
// options and holds the user's text when [Select.Searchable] is enabled.
// To load pages on demand instead of at render, also accept page (starting
// at 1) and perPage and return a [SelectOptionPage]. Both remote forms
// require [Select.GetOptionLabelsUsing] to label and validate choices.
//
// Make each field a callback reads live with [filament.FieldBase.Live] to refresh its
// options when that field changes. Read values
// with [filament.Context.Get]. They come from the browser without validation, so
// authorize the user with ctx before querying with them.
//
// Options replaces [Select.Boolean].
func (s *selectField[Self]) Options[V filament.SelectOptionSetting | func(ctx *filament.Context, search *string) ([]SelectOption, error) | func(ctx *filament.Context, search *string, page, perPage int) (SelectOptionPage, error)](options V) Self {
	s.boolean = false
	s.search = nil
	s.optionsPage = nil
	s.options = filament.Prop[[]SelectOption]{}
	switch options := any(options).(type) {
	case []SelectOption:
		s.options = filament.NewSelectOptionsProp(options)
	case [][2]string:
		s.options = filament.NewSelectOptionsProp(options)
	case filament.Expression[[]SelectOption]:
		s.options = filament.NewSelectOptionsProp(options)
	case func(*filament.Context) ([]SelectOption, error):
		s.options = filament.NewSelectOptionsProp(options)
	case func(*filament.Context, *string) ([]SelectOption, error):
		s.search = options
	case func(*filament.Context, *string, int, int) (SelectOptionPage, error):
		s.optionsPage = options
	}
	if s.relationship.association != nil && !s.searchesServer() && !s.relationship.customLabels {
		// A local list labels and validates its own options; saving still authorizes each related record.
		s.optionLabels = nil
	}

	return s.self
}

// Boolean replaces the options with Yes and No and submits a bool or nil.
// The browser holds "1" and "0".
func (s *selectField[Self]) Boolean() Self {
	s.Options([]SelectOption{})
	s.boolean, s.trueLabel, s.falseLabel = true, nil, nil

	return s.self
}

// BooleanTrueLabel replaces the Yes label set by [Select.Boolean].
func (s *selectField[Self]) BooleanTrueLabel(label string) Self {
	s.trueLabel = new(label)

	return s.self
}

// BooleanFalseLabel replaces the No label set by [Select.Boolean].
func (s *selectField[Self]) BooleanFalseLabel(label string) Self {
	s.falseLabel = new(label)

	return s.self
}

// Native uses the browser's own select by default. Searchable and multiple
// selects always use the enhanced control.
func (s *Select) Native[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](native V) *Select {
	s.native = filament.NewProp[bool](native)

	return s
}

// LoadingPlaceholder sets the plain text shown while the enhanced control loads.
func (s *Select) LoadingPlaceholder[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](placeholder V) *Select {
	s.loadingPlaceholder = filament.NewProp[string](placeholder)

	return s
}

// WithoutLoadingPlaceholder restores the default loading placeholder.
func (s *Select) WithoutLoadingPlaceholder() *Select { return s.LoadingPlaceholder("") }

// Searchable sets whether the user can filter the options by typing: a
// bool, a callback, or an [filament.Expression] the browser follows. Until
// it's set, a select with local options or a relationship follows
// [Select.Multiple], and remote options don't search. A list of columns
// enables search across those columns of a relationship.
func (s *Select) Searchable[V bool | []string | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](searchable V) *Select {
	s.hasSearchable = true
	s.relationship.columns = nil
	if columns, ok := any(searchable).([]string); ok {
		s.relationship.columns = slices.Clone(columns)
		s.searchable = filament.NewProp[bool](true)
	} else {
		s.searchable = filament.NewProp[bool](searchable)
	}

	return s
}

// SearchDebounce sets how long typing must pause before a server search
// runs, one second until you set it: a duration or a callback. The
// browser reads it when the select first renders.
func (s *Select) SearchDebounce[V time.Duration | func(ctx *filament.Context) (time.Duration, error)](debounce V) *Select {
	s.searchDebounce = filament.NewProp[time.Duration](debounce)

	return s
}

// OptionsLimit sets the most matching options the list shows while the
// user can filter it, 50 until you set it: a positive int, a callback, or
// an [filament.Expression] the browser follows. For paginated searches this
// sets the page size. Otherwise it only limits what the browser shows.
func (s *Select) OptionsLimit[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](limit V) *Select {
	s.optionsLimit = filament.NewProp[int](limit)

	return s
}

// SearchLabels sets whether filtering loaded options matches their labels,
// ignoring case and accents, which it does unless this is false: a bool, a
// callback, or an [filament.Expression] the browser follows. A server search
// matches in its own callback.
func (s *Select) SearchLabels[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](searchLabels V) *Select {
	s.searchLabels = filament.NewProp[bool](searchLabels)

	return s
}

// SearchValues sets whether filtering loaded options matches their values,
// ignoring case and accents, which it doesn't until this is true: a bool, a
// callback, or an [filament.Expression] the browser follows.
func (s *Select) SearchValues[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](searchValues V) *Select {
	s.searchValues = filament.NewProp[bool](searchValues)

	return s
}

// WrapOptionLabels sets whether long option labels wrap onto more lines,
// which they do unless this is false and they're truncated instead: a bool,
// a callback, or an [filament.Expression] the browser follows.
func (s *Select) WrapOptionLabels[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](wrap V) *Select {
	s.wrapLabels = filament.NewProp[bool](wrap)

	return s
}

// GetOptionLabelsUsing labels up to 100 exact chosen IDs in one batch,
// including for a single select. Return canonical options in any order,
// in groups or not, omitting unknown or unauthorized IDs. Missing and
// disabled options fail validation. Use the same access scope as the
// search.
func (s *selectField[Self]) GetOptionLabelsUsing(optionLabels func(ctx *filament.Context, values []string) ([]SelectOption, error)) Self {
	s.optionLabels = optionLabels
	s.relationship.customLabels = true

	return s.self
}

// WithoutOptionLabelsUsing removes the label callback when switching to local options.
func (s *selectField[Self]) WithoutOptionLabelsUsing() Self {
	s.optionLabels = nil

	return s.self
}

// DisableOptionWhen disables each option when the callback returns true,
// in addition to its explicit flag. It receives isolated field context and
// the exact option value and label. It replaces the previous predicate.
// Options expressions resolve only on the server while this is configured.
func (s *selectField[Self]) DisableOptionWhen(disable func(ctx *filament.Context, value, label string) (bool, error)) Self {
	s.disabling.predicates = nil
	if disable != nil {
		s.disabling.predicates = []optionPredicate{disable}
	}

	return s.self
}

// FixIndistinctState sets whether choosing an option in a repeater item
// removes it from the same select in the repeater's other items: a single
// select there loses its value, and a multiple select loses the chosen
// options. It takes a bool, or a callback that works it out from ctx. While it
// holds, it also makes the select [filament.FieldBase.Distinct] and
// [filament.FieldBase.Live].
func (s *selectField[Self]) FixIndistinctState[V bool | func(ctx *filament.Context) (bool, error)](condition V) Self {
	s.disabling.fixIndistinctChoices(&s.FieldBase, s.stateName, filament.NewProp[bool](condition))

	return s.Live(condition)
}

// DisableOptionsWhenSelectedInSiblingRepeaterItems disables the options
// chosen in the same select in the repeater's other items, except the item's
// own choices, alongside [Select.DisableOptionWhen]. It also makes the select
// [filament.FieldBase.Distinct] and [filament.FieldBase.Live]. The browser
// asks the server to add or duplicate an item, so every item renders again.
func (s *selectField[Self]) DisableOptionsWhenSelectedInSiblingRepeaterItems() Self {
	s.disabling.siblings = true
	s.Distinct()

	return s.Live(true)
}

// Multiple sets whether the user can choose several options, which makes
// the value a list: a bool, a callback that works it out from ctx each time
// the form renders, validates and fills, such as for some users only, or an
// [filament.Expression] the browser follows. A value of the other shape becomes this one: a
// list keeps its first value, and a value becomes a list of it. Until it's
// set, a relationship select is multiple for a belongs_to_many relationship.
func (s *selectField[Self]) Multiple[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](multiple V) Self {
	s.multiple = filament.NewProp[bool](multiple)
	s.hasMultiple = true

	return s.self
}

// MinItems sets the fewest options a multiple select accepts, none until it's
// set: an int, a callback, or an [filament.Expression] the browser follows. An empty
// selection fails it even when the field isn't [filament.FieldBase.Required]. A
// single select ignores it. Its message is "min" in
// [filament.FieldBase.ValidationMessages], in which `:min` is the minimum.
func (s *selectField[Self]) MinItems[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](count V) Self {
	s.itemCount.min = filament.NewProp[int](count)

	return s.self
}

// MaxItems sets the most options a multiple select accepts, none until it's
// set: an int, a callback, or an [filament.Expression] the browser follows. At the
// maximum, the user can't choose the other options, and the server rejects
// more whatever the browser sends. A single select ignores it. Its message
// is "max" in [filament.FieldBase.ValidationMessages], in which `:max` is the
// maximum. It doesn't raise the 100 values a select that searches the server
// accepts.
func (s *selectField[Self]) MaxItems[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](count V) Self {
	s.itemCount.max = filament.NewProp[int](count)

	return s.self
}

// Default sets the initial choice or ordered choices: text, a list of text,
// a callback, or an expression. Only a missing value uses the default; explicit
// nil and empty lists don't. The current mode converts a list to its first
// choice or text to a one-item list.
func (s *selectField[Self]) Default[V string | []string | func(ctx *filament.Context) (string, error) | func(ctx *filament.Context) ([]string, error) | filament.Expression[string] | filament.Expression[[]string]](value V) Self {
	switch value := any(value).(type) {
	case []string:
		s.value, s.dynamicDefault, s.defaultFills = defaultChoice[[]string](slices.Clone(value))
	case func(*filament.Context) ([]string, error), filament.Expression[[]string]:
		s.value, s.dynamicDefault, s.defaultFills = defaultChoice[[]string](value)
	default:
		s.value, s.dynamicDefault, s.defaultFills = defaultChoice[string](value)
	}

	return s.self
}

// Placeholder sets the text shown when nothing is chosen: a string, a
// callback, or an [filament.Expression] the browser follows. Until it's set,
// the placeholder is "Select an option", or none while the select is
// disabled. An empty text shows none.
func (s *selectField[Self]) Placeholder[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](placeholder V) Self {
	s.placeholder = filament.NewProp[string](placeholder)
	s.hasPlaceholder = true

	return s.self
}

// SelectablePlaceholder sets whether the user can return a single select to
// its placeholder, with nothing chosen, which it can unless this is false: a
// bool, a callback, or an [filament.Expression] the browser follows. It is
// separate from [Select.Required]: a required select that the user clears
// fails validation on submit. A multiple select ignores it, since each
// chosen option has its own remove button.
func (s *Select) SelectablePlaceholder[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](selectable V) *Select {
	s.selectable = filament.NewProp[bool](selectable)

	return s
}

// NoOptionsMessage sets the message shown when the select has no options,
// "No options available." until it's set. Like every message of the select,
// it takes a string, a callback or an [filament.Expression], and an empty or
// blank text keeps the English one.
func (s *Select) NoOptionsMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *Select {
	s.messages.noOptions = filament.NewProp[string](message)

	return s
}

// NoSearchResultsMessage sets the message shown when no option matches the
// user's search, "No options match your search." until it's set.
func (s *Select) NoSearchResultsMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *Select {
	s.messages.noSearchResults = filament.NewProp[string](message)

	return s
}

// SearchPrompt sets the message a select that searches the server shows
// when the search is empty and there are no initial options, "Start typing
// to search" until it's set.
func (s *Select) SearchPrompt[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *Select {
	s.messages.searchPrompt = filament.NewProp[string](message)

	return s
}

// SearchingMessage sets the message shown while a server search loads,
// "Searching..." until it's set.
func (s *Select) SearchingMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *Select {
	s.messages.searching = filament.NewProp[string](message)

	return s
}

// MaxItemsMessage sets the message the list shows once a multiple select
// holds its [Select.MaxItems], in which `:count` is the maximum, "Only :count
// can be selected." until it's set.
func (s *Select) MaxItemsMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *Select {
	s.messages.maxItems = filament.NewProp[string](message)

	return s
}

// Methods exposes the configured read-only search, either search or optionsPage.
func (s *Select) Methods() map[string]filament.Method {
	methods := map[string]filament.Method{}

	if s.search != nil {
		methods["search"] = filament.NewMethod(func(ctx *filament.Context, arguments struct {
			Search *string `json:"search"`
		},
		) ([]SelectOption, error) {
			if arguments.Search == nil {
				return nil, wire.InvalidArguments("arguments.search", localization.Get(ctx, "filament-forms::validation.select.search_required"))
			}

			if err := s.checkSearchable(ctx); err != nil {
				return nil, err
			}
			if fields.LinksUnavailable(ctx) {
				return []SelectOption{}, nil
			}

			options, err := s.search(ctx.Clone(), arguments.Search)
			if err != nil {
				return nil, err
			}

			return s.checkedOptions(ctx, options)
		})
	}
	if s.optionsPage != nil {
		methods["optionsPage"] = filament.NewMethod(func(ctx *filament.Context, arguments struct {
			Search json.RawMessage `json:"search"`
			Page   int             `json:"page"`
		},
		) (SelectOptionPage, error) {
			var search *string
			if err := json.Unmarshal(arguments.Search, &search); err != nil {
				return SelectOptionPage{}, wire.InvalidArguments("arguments.search", localization.Get(ctx, "filament-forms::validation.select.search_required"))
			}
			if search != nil {
				if err := s.checkSearchable(ctx); err != nil {
					return SelectOptionPage{}, err
				}
			}

			if arguments.Page < 1 || arguments.Page > math.MaxUint32 {
				return SelectOptionPage{}, wire.InvalidArguments("arguments.page", localization.Get(ctx, "filament-forms::validation.select.invalid_page"))
			}
			if fields.LinksUnavailable(ctx) {
				return SelectOptionPage{Options: []SelectOption{}}, nil
			}

			perPage, err := s.resolveOptionsLimit(ctx)
			if err != nil {
				return SelectOptionPage{}, err
			}

			results, err := s.optionsPage(ctx.Clone(), search, arguments.Page, perPage)
			if err != nil {
				return SelectOptionPage{}, err
			}

			count := len(results.Options)
			for _, option := range results.Options {
				if isOptionGroup(option) {
					count += len(option.Options) - 1
				}
			}
			if count > perPage {
				return SelectOptionPage{}, errors.New("filament: a search page cannot exceed OptionsLimit")
			}

			results.Options, err = s.checkedOptions(ctx, results.Options)

			return results, err
		})
	}

	return methods
}

func (s *Select) checkSearchable(ctx *filament.Context) error {
	searchable, err := s.searchableSetting().Resolve(ctx)
	if s.relationship.validate != nil {
		searchable, err = s.relationshipSearchable(ctx)
	}
	if err != nil {
		return err
	}
	if !searchable {
		return wire.InvalidArguments("arguments.search", localization.Get(ctx, "filament-forms::validation.select.not_searchable"))
	}

	return nil
}

// BrowserState converts filled numbers and bools to text, as option values
// are, with bools as "1" and "0" for [Select.Boolean], and a value of the
// other shape to this one's: a list keeps its first value, and a value
// becomes a list of it, without repeats. A multiple select filled with nil
// starts with nothing chosen.
func (s *selectField[Self]) BrowserState(ctx *filament.Context, value any) (any, error) {
	if s.boolean {
		value = booleanText(value)
	}

	multiple, err := s.multiple.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	items, isList := value.([]any)

	switch {
	case !isList && multiple && (value == nil || value == ""):
		return []any{}, nil
	case !isList && multiple:
		return []any{wire.TextOf(value)}, nil
	case !isList:
		return wire.TextOf(value), nil
	case !multiple && len(items) == 0:
		return nil, nil
	case !multiple:
		return wire.TextOf(items[0]), nil
	}

	// A value chosen twice counts once, as the browser can't choose it
	// twice.
	converted := make([]any, 0, len(items))
	seen := map[string]bool{}

	for _, item := range items {
		item = wire.TextOf(item)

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
func (s *selectField[Self]) SubmittedState(ctx *filament.Context, value any) (any, error) {
	if value != nil && value != "" {
		return value, nil
	}

	multiple, err := s.multiple.Resolve(ctx)
	if err != nil || !multiple {
		return nil, err
	}

	return []any{}, nil
}

// SubmitValue submits each chosen option's [SelectOption.Key], or a bool for
// [Select.Boolean]. It converts after validation, so rules compare the text
// the browser holds. A value that isn't an option's stays as it is.
func (s *selectField[Self]) SubmitValue(ctx *filament.Context, value any) (any, error) {
	values := selectedValues(value)
	if len(values) == 0 {
		return value, nil
	}

	var options []SelectOption
	if !s.boolean {
		// Validation bounds the values, but a repeater item's snapshot submits
		// without it.
		if s.searchesServer() {
			values = firstUniqueValues(values)
		}

		var err error
		options, err = s.validOptions(ctx, values)
		if err != nil {
			return nil, err
		}
	}

	return submittedChoice(value, options, s.boolean), nil
}

func submittedChoice(value any, options []SelectOption, boolean bool) any {
	keys := map[string]any{"1": true, "0": false}
	if !boolean {
		// An enabled option wins a shared value, but a field submitted while
		// disabled or hidden can hold a disabled option's value without
		// validation.
		keys = make(map[string]any, len(options))
		for _, disabled := range []bool{false, true} {
			for _, option := range options {
				if _, seen := keys[option.Value]; !seen && option.Disabled == disabled {
					keys[option.Value] = option.Key()
				}
			}
		}
	}

	key := func(item any) any {
		if text, isText := item.(string); isText {
			if key, found := keys[text]; found {
				return key
			}
		}

		return item
	}

	if items, isList := value.([]any); isList {
		converted := make([]any, len(items))
		for index, item := range items {
			converted[index] = key(item)
		}

		return converted
	}

	return key(value)
}

// LocalItemSupport excludes server searches and option callbacks. The mode
// must be fixed to convert a new item's default to its browser representation.
func (s *Select) LocalItemSupport() filament.LocalItemSupport {
	messages := &s.messages
	if s.searchesServer() || s.optionLabels != nil || len(s.disabling.predicates) > 0 || s.managesOptions() ||
		filament.HasCallbacks(s.options, s.placeholder, s.native, s.loadingPlaceholder, s.multiple, s.searchable, s.searchDebounce,
			s.optionsLimit, s.searchLabels, s.searchValues, s.wrapLabels, s.selectable, s.itemCount.min, s.itemCount.max,
			messages.noOptions, messages.noSearchResults, messages.searchPrompt, messages.searching,
			messages.maxItems) || s.HasAffixCallbacks() {
		return filament.LocalItemSupport{}
	}
	_, fixedMode := s.multiple.Value()

	return filament.LocalItemSupport{Component: s, FixedDefault: !s.dynamicDefault && fixedMode}
}

// DependsOnSiblingItems refreshes options disabled by other items' choices.
func (s *selectField[Self]) DependsOnSiblingItems() bool { return s.disabling.siblings }

// DefaultState returns Default's value, or nothing chosen.
func (s *selectField[Self]) DefaultState(ctx *filament.Context) (any, error) {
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
// GetOptionLabelsUsing labels, excluding disabled options.
func (s *selectField[Self]) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	message := "The selected :attribute is invalid."
	if picker := s.relationship.picker; picker != nil {
		message = picker.InvalidOptionKey()
	}
	invalid := field.ValidationMessage("in", localization.Get(ctx, message))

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

	if s.limitsLabels() && len(values) > maxLabels {
		return localization.Get(ctx, "The :attribute field must not have more than :max items.", "attribute", field.ValidationLabel(), "max", maxLabels), nil
	}

	if multiple {
		if message, err := s.itemCount.error(ctx, field, len(values)); err != nil || message != "" {
			return message, err
		}
	}

	options, err := s.validOptions(ctx, values)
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

func (s *selectField[Self]) optionProblems() []string {
	var problems []string

	if s.relationship.validate != nil {
		if err := s.relationship.validate(); err != nil {
			problems = append(problems, err.Error())
		}
	} else if setting := s.relationship.configuredSetting(); setting != "" {
		problems = append(problems, setting+" requires a Relationship")
	}

	if s.searchesServer() != (s.optionLabels != nil) {
		problems = append(problems, "it must configure remote Options and GetOptionLabelsUsing together; the label callback validates chosen values")
	}

	if options, ok := s.options.Value(); ok && hasNestedGroup(options) {
		problems = append(problems, "its Options put a group inside a group; groups cannot contain groups")
	}

	return append(problems, s.itemCount.problems()...)
}

// Validate reports unpaired search and label callbacks and invalid fixed settings.
func (s *Select) Validate() error {
	problems := s.optionProblems()

	if debounce, ok := s.searchDebounce.Value(); ok && !validSearchDebounce(debounce) {
		problems = append(problems, "its SearchDebounce must be zero or at least one millisecond")
	}

	if limit, ok := s.optionsLimit.Value(); ok && limit < 1 {
		problems = append(problems, "its OptionsLimit must be a positive integer")
	}

	return joinProblems(problems)
}

func validSearchDebounce(debounce time.Duration) bool {
	return debounce == 0 || debounce >= time.Millisecond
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
	unavailable := fields.LinksUnavailable(ctx)
	options := []SelectOption{}
	var values []string
	var err error
	if !unavailable {
		options, err = s.loadedOptions(ctx)
		if err != nil {
			return nil, err
		}
		values = firstUniqueValues(selectedValues(ctx.State.Get(field.StatePath())))
	}

	labels := map[string]any{}
	selectedOptions := flattenOptions(options)
	if s.searchesServer() {
		selectedOptions, err = s.selectedOptions(ctx, values)
		if err != nil {
			return nil, err
		}
	}
	available := enabledLabels(selectedOptions)
	for _, option := range selectedOptions {
		if _, exists := available[option.Value]; !exists {
			available[option.Value] = option.WireLabel()
		}
	}

	for _, value := range values {
		if label, ok := available[value]; ok {
			labels[value] = label
		} else if s.searchesServer() {
			// Override any label remembered from an earlier search.
			labels[value] = value
		}
	}

	debounce, err := s.searchDebounce.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	if !validSearchDebounce(debounce) {
		return nil, errors.New("filament: search debounce must be zero or at least one millisecond")
	}

	limit, err := s.resolveOptionsLimit(ctx)
	if err != nil {
		return nil, err
	}

	props := map[string]any{
		"searchDebounce":     debounce.Milliseconds(),
		"optionsLimit":       filament.ResolvedProp(limit, s.optionsLimit),
		"searchLabels":       s.searchLabels,
		"searchValues":       s.searchValues,
		"wrapOptionLabels":   s.wrapLabels,
		"placeholder":        s.placeholderProp(ctx, field),
		"native":             s.native,
		"loadingPlaceholder": filament.MapProp(s.loadingPlaceholder, wire.TextOrNull),
		"multiple":           s.multiple,
		"searchable":         s.searchableSetting(),
		"searchesServer":     s.searchesServer(),
		"options":            filament.ResolvedProp(options, s.options),
		"optionLabels":       labels,

		"selectablePlaceholder":  s.selectable,
		"noOptionsMessage":       filament.OrIfBlank(s.messages.noOptions, localization.Get(ctx, "filament-forms::components.select.no_options_message")),
		"noSearchResultsMessage": filament.OrIfBlank(s.messages.noSearchResults, localization.Get(ctx, "filament-forms::components.select.no_search_results_message")),
		"searchPrompt":           filament.OrIfBlank(s.messages.searchPrompt, localization.Get(ctx, "filament-forms::components.select.search_prompt")),
		"searchingMessage":       filament.OrIfBlank(s.messages.searching, localization.Get(ctx, "filament-forms::components.select.searching_message")),
		"maxItemsMessage":        filament.OrIfBlank(s.messages.maxItems, localization.Get(ctx, "filament-forms::components.select.max_items_message")),
	}
	maps.Copy(props, s.itemCount.props())
	maps.Copy(props, s.AffixProps())

	if s.managesOptions() {
		props["managesOptions"] = true
	}
	if s.optionsPage != nil {
		props["searchesPages"] = true
	}
	if s.relationship.validate != nil {
		enabled, err := s.relationshipSearchable(ctx)
		if err != nil {
			return nil, err
		}
		props["searchable"] = enabled
	}
	if unavailable || s.disabling.configured() {
		props["options"] = options
	}

	return props, nil
}

// requiresValue reports whether a fixed multiple select with a fixed minimum
// number of items rejects a missing value.
func (s *selectField[Self]) requiresValue() bool {
	multiple, fixed := s.multiple.Value()

	return fixed && multiple && fixedCount(s.itemCount.min) > 0
}

// jsonSchema lists fixed options unless the server searches or labels them. A
// required multiple select needs at least one.
func (s *selectField[Self]) jsonSchema(required bool) map[string]any {
	multiple, fixed := s.multiple.Value()
	if !fixed {
		return map[string]any{}
	}

	value := map[string]any{"type": "string"}
	if !s.searchesServer() && s.optionLabels == nil {
		if values := fixedOptionValues(s.options, s.boolean); values != nil {
			value["enum"] = values
		}
	}
	if !multiple {
		return value
	}

	schema := map[string]any{"type": "array", "items": value, "uniqueItems": true}
	minimum := 0
	if required {
		minimum = 1
	}
	if minItems := max(fixedCount(s.itemCount.min), minimum); minItems > 0 {
		schema["minItems"] = minItems
	}
	if maxItems := fixedCount(s.itemCount.max); maxItems > 0 {
		schema["maxItems"] = maxItems
	}

	return schema
}

// fixedOptionValues returns the values of fixed options that aren't disabled,
// or nil when a callback or expression supplies them. It ignores
// DisableOptionWhen, whose conditions may depend on the form.
func fixedOptionValues(setting filament.Prop[[]SelectOption], boolean bool) []any {
	if boolean {
		return []any{"1", "0"}
	}
	options, fixed := setting.Value()
	if !fixed {
		return nil
	}

	return enabledValues(flattenOptions(options))
}

// fixedCount returns a fixed, positive item count, or 0.
func fixedCount(setting filament.Prop[int]) int {
	if count, fixed := setting.Value(); fixed && count > 0 {
		return count
	}

	return 0
}

// searchableSetting follows Multiple, as in Classic, until Searchable is set.
// Remote options search only when Searchable says so.
func (s *Select) searchableSetting() filament.Prop[bool] {
	if s.hasSearchable || s.searchesServer() {
		return s.searchable
	}

	return s.multiple
}

func (s *selectField[Self]) searchesServer() bool {
	return s.search != nil || s.optionsPage != nil
}

// Local options can replace a relationship's labels, but saving still looks up its keys.
func (s *selectField[Self]) limitsLabels() bool {
	return s.searchesServer() || s.relationship.load != nil
}

func (s *Select) resolveOptionsLimit(ctx *filament.Context) (int, error) {
	limit, err := s.optionsLimit.Resolve(ctx)
	if err != nil {
		return 0, err
	}
	if limit < 1 {
		return 0, errors.New("filament: a select's options limit must be a positive integer")
	}

	return limit, nil
}

// placeholderProp returns the placeholder as set, or, as in Classic,
// "Select an option" until it's set, and none while the select is disabled.
func (s *Select) placeholderProp(ctx *filament.Context, field filament.ResolvedField) any {
	switch {
	case s.hasPlaceholder:
		return filament.MapProp(s.placeholder, wire.TextOrNull)
	case field.IsDisabled():
		return nil
	}

	return localization.Get(ctx, "filament-forms::components.select.placeholder")
}

func (s *selectField[Self]) loadedOptions(ctx *filament.Context) ([]SelectOption, error) {
	if s.optionsPage != nil {
		return []SelectOption{}, nil
	}

	var options []SelectOption
	var err error
	if s.search != nil {
		options, err = s.search(ctx.Clone(), nil)
	} else {
		options, err = s.options.Resolve(ctx)
	}
	if err != nil {
		return nil, err
	}

	if s.boolean {
		trueLabel, falseLabel := localization.Get(ctx, "filament-forms::components.select.boolean.true"), localization.Get(ctx, "filament-forms::components.select.boolean.false")
		if s.trueLabel != nil {
			trueLabel = *s.trueLabel
		}
		if s.falseLabel != nil {
			falseLabel = *s.falseLabel
		}
		options = []SelectOption{NewSelectOption("1", trueLabel), NewSelectOption("0", falseLabel)}
	}

	return s.checkedOptions(ctx, options)
}

// checkedOptions rejects groups inside groups, and applies
// DisableOptionWhen to every option, including those in groups.
func (s *selectField[Self]) checkedOptions(ctx *filament.Context, options []SelectOption) ([]SelectOption, error) {
	if hasNestedGroup(options) {
		return nil, errNestedGroup
	}

	return s.disabling.apply(ctx, options, s.disabling.siblingChoices(ctx, s.self, s.stateName))
}

type optionPredicate func(ctx *filament.Context, value, label string) (bool, error)

type optionDisabling struct {
	predicates []optionPredicate
	all        bool
	siblings   bool
	fix        *filament.Prop[bool]
}

func (d *optionDisabling) fixIndistinctChoices[Self any](field *filament.FieldBase[Self], name string, fix filament.Prop[bool]) {
	registered := d.fix != nil
	d.fix = &fix
	if registered {
		return
	}

	fields.DistinctWhen(field, filament.NewProp[bool](func(ctx *filament.Context) (bool, error) {
		return d.fix.Resolve(ctx)
	}))
	field.AfterStateUpdated(func(ctx *filament.Context) error {
		if applies, err := d.fix.Resolve(ctx); err != nil || !applies {
			return err
		}

		chosen := stateTexts(ctx.Get(name))
		if len(chosen) == 0 {
			return nil
		}

		// The last selection wins when several edits arrive together.
		for path, sibling := range fields.SiblingRepeaterItemStates(ctx, field, true) {
			if list, ok := sibling.([]any); ok {
				remaining := slices.DeleteFunc(slices.Clone(list), func(item any) bool { return slices.Contains(chosen, stateText(item)) })
				if len(remaining) != len(list) {
					ctx.Set("/"+path, remaining)
				}
			} else if slices.Contains(chosen, stateText(sibling)) {
				ctx.Set("/"+path, nil)
			}
		}

		return nil
	})
}

func (d *optionDisabling) configured() bool {
	return d.all || d.siblings || len(d.predicates) > 0
}

func (d *optionDisabling) apply(ctx *filament.Context, options []SelectOption, siblingChoices []string) ([]SelectOption, error) {
	if options == nil {
		return []SelectOption{}, nil
	}
	options = slices.Clone(options)
	for index := range options {
		option := &options[index]
		*option = option.Resolve(ctx)
		if isOptionGroup(*option) {
			grouped, err := d.apply(ctx, option.Options, siblingChoices)
			if err != nil {
				return nil, err
			}
			option.Options = grouped

			continue
		}
		if option.Disabled {
			continue
		}
		if slices.Contains(siblingChoices, option.Value) {
			option.Disabled = true

			continue
		}
		option.Disabled = d.all
		for _, disable := range d.predicates {
			disabled, err := disable(ctx.Clone(), option.Value, option.Label)
			if err != nil {
				return nil, err
			}
			if disabled {
				option.Disabled = true

				break
			}
		}
	}

	return options, nil
}

// selectedOptions returns the options that label and validate values,
// without groups.
func (s *selectField[Self]) selectedOptions(ctx *filament.Context, values []string) ([]SelectOption, error) {
	if s.optionLabels == nil {
		options, err := s.loadedOptions(ctx)

		return flattenOptions(options), err
	}
	if len(values) == 0 {
		return []SelectOption{}, nil
	}
	options, err := s.optionLabels(ctx.Clone(), slices.Clone(values))
	if err != nil {
		return nil, err
	}
	if hasNestedGroup(options) {
		return nil, errNestedGroup
	}
	options = flattenOptions(options)
	requested := make(map[string]bool, len(values))
	for _, value := range values {
		requested[value] = true
	}
	matched := make(map[string]SelectOption, len(options))
	for _, option := range options {
		if requested[option.Value] {
			option = option.Resolve(ctx)
			if previous, exists := matched[option.Value]; exists && (previous.WireLabel() != option.WireLabel() || previous.Disabled != option.Disabled) {
				return nil, errors.New("the select label callback returned conflicting options for the same value")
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

	return s.checkedOptions(ctx, ordered)
}

// validOptions returns selectedOptions for validating values and then
// submitting them, which runs its callbacks once while the form values stay
// the same.
func (s *selectField[Self]) validOptions(ctx *filament.Context, values []string) ([]SelectOption, error) {
	if s.optionLabels == nil && len(s.disabling.predicates) == 0 && !s.disabling.siblings && !filament.HasCallbacks(s.options) {
		return s.selectedOptions(ctx, values)
	}

	key := validOptionsKey{field: s.self, repeater: ctx.ParentRepeaterStatePath(), item: ctx.ParentRepeaterItemKey(), values: strings.Join(values, "\x00")}
	options, err := fields.Remember(ctx, key, func() (any, error) { return s.selectedOptions(ctx, values) })
	if err != nil {
		return nil, err
	}

	return options.([]SelectOption), nil
}

type validOptionsKey struct {
	field          filament.Field
	repeater, item string
	values         string
}

var errNestedGroup = errors.New("filament: select option groups cannot contain groups")

func isOptionGroup(option SelectOption) bool { return option.Options != nil }

func hasNestedGroup(options []SelectOption) bool {
	return slices.ContainsFunc(options, func(option SelectOption) bool {
		return slices.ContainsFunc(option.Options, isOptionGroup)
	})
}

// flattenOptions returns the options with each group replaced by its
// options, as values are chosen from them.
func flattenOptions(options []SelectOption) []SelectOption {
	flat := make([]SelectOption, 0, len(options))
	for _, option := range options {
		if isOptionGroup(option) {
			flat = append(flat, option.Options...)
		} else {
			flat = append(flat, option)
		}
	}

	return flat
}

// defaultChoice returns the default's callback, whether it's dynamic, and
// whether it fills a missing value: a dynamic one or a fixed one that isn't
// blank.
func defaultChoice[T string | []string | bool](value any) (func(*filament.Context) (any, error), bool, bool) {
	setting := filament.NewProp[T](value)
	fixedValue, fixed := setting.Value()

	return func(ctx *filament.Context) (any, error) { return setting.Resolve(ctx) }, !fixed, !fixed || fields.Fills(fixedValue)
}

// maxLabels is the most chosen values a select looks up labels for when it
// renders, and the most a select that searches the server accepts.
const maxLabels = fields.MaxSelectLabels

// siblingChoices omits the item's own choices so they stay enabled.
func (d *optionDisabling) siblingChoices(ctx *filament.Context, field filament.Field, name string) []string {
	if !d.siblings {
		return nil
	}

	own := stateTexts(ctx.Get(name))
	var choices []string
	for _, sibling := range fields.SiblingRepeaterItemStates(ctx, field, false) {
		for _, choice := range stateTexts(sibling) {
			if !slices.Contains(own, choice) {
				choices = append(choices, choice)
			}
		}
	}

	return choices
}

// stateTexts returns the non-blank texts a select's value holds: its one
// value, or each value in its list, with numbers as text.
func stateTexts(value any) []string {
	values, ok := value.([]any)
	if !ok {
		values = []any{value}
	}

	texts := make([]string, 0, len(values))
	for _, item := range values {
		if text := stateText(item); strings.TrimSpace(text) != "" {
			texts = append(texts, text)
		}
	}

	return texts
}

// stateText returns a text or number in a select's value as text, or "" for
// anything else.
func stateText(value any) string {
	switch value := value.(type) {
	case string:
		return value
	case json.Number:
		return value.String()
	case int, int64, float64:
		return fmt.Sprint(value)
	}

	return ""
}

// booleanText returns a bool, or each bool in a list, as "1" or "0".
func booleanText(value any) any {
	switch value := value.(type) {
	case bool:
		if value {
			return "1"
		}

		return "0"
	case []any:
		converted := make([]any, len(value))
		for index, item := range value {
			converted[index] = booleanText(item)
		}

		return converted
	}

	return value
}

// firstUniqueValues returns the first maxLabels distinct values, in order.
// The browser decides which values the state holds, and each label lookup
// may query the database.
func firstUniqueValues(values []string) []string {
	seen := map[string]bool{}
	values = slices.DeleteFunc(values, func(value string) bool {
		repeated := seen[value]
		seen[value] = true

		return repeated
	})

	return values[:min(len(values), maxLabels)]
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

// enabledValues returns the distinct values of the enabled options, in order.
func enabledValues(options []SelectOption) []any {
	values := []any{}
	for _, option := range options {
		if !option.Disabled && !slices.Contains(values, any(option.Value)) {
			values = append(values, option.Value)
		}
	}

	return values
}

// enabledLabels returns the label of each enabled option by value, the first
// one's where options share a value, so each chosen value's label is one
// lookup.
func enabledLabels(options []SelectOption) map[string]any {
	labels := make(map[string]any, len(options))

	for _, option := range options {
		if _, seen := labels[option.Value]; !seen && !option.Disabled {
			labels[option.Value] = option.WireLabel()
		}
	}

	return labels
}
