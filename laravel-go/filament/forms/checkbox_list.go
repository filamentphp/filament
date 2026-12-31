package forms

import (
	"cmp"
	"errors"
	"fmt"
	"maps"
	"reflect"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

// CheckboxList lets the user check several options. Its value is a list of
// the checked options' values.
type CheckboxList struct {
	filament.FieldBase[*CheckboxList]
	optionList[*CheckboxList]
	relationshipField[*CheckboxList]

	stateName        string
	searchable       filament.Prop[bool]
	searchPrompt     filament.Prop[string]
	noSearchResults  filament.Prop[string]
	bulkToggleable   filament.Prop[bool]
	itemCount        itemCount
	invalidActions   invalidActions
	relationshipList func(*filament.Context) ([]SelectOption, error)
}

var _ filament.Field = (*CheckboxList)(nil)

// NewCheckboxList returns a checkbox list with nothing checked.
func NewCheckboxList(name string) *CheckboxList {
	field := &CheckboxList{stateName: name}
	field.FieldBase = filament.NewFieldBase(field, "checkbox-list", name)
	field.optionList.self = field
	field.relationshipField.self = field
	fields.DescribeInputUsing(field, field.jsonSchema, field.requiresValue, nil)

	return field
}

// NewCheckboxListFromAttribute returns a checkbox list named after the case,
// with its attribute's label, rules and options set by
// [filament.Attribute.Options], which mustn't hold groups. Without them, the
// options come from the field type of each request's subject, as
// [filament.Attribute.GetOptions] infers them.
func NewCheckboxListFromAttribute(attributeCase filament.HasAttribute) *CheckboxList {
	field := filament.FromAttribute(attributeCase, NewCheckboxList)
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

// NewCheckboxListFromPivotAttribute returns a checkbox list for a value on
// the link to the parent record, named pivot.{name}, with its attribute's
// label, rules and options, as [filament.FromPivotAttribute] describes. The
// attribute must set its options with [filament.Attribute.Options], without
// groups.
func NewCheckboxListFromPivotAttribute(attributeCase filament.HasAttribute) *CheckboxList {
	field := filament.FromPivotAttribute(attributeCase, NewCheckboxList)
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

// Options replaces any earlier options, including a relationship's. It
// accepts value and label pairs or the same options as [Select.Options],
// without groups or empty values.
func (c *CheckboxList) Options[V filament.SelectOptionSetting](options V) *CheckboxList {
	// The relationship still saves the checked links, but its limit is the select's, on links alone.
	if c.relationship.association != nil {
		c.relationship.association.CanListOptions = nil
	}
	c.setOptions(options, validateCheckboxListOptions)

	return c
}

// Searchable shows a search input that filters the options by label and
// description, ignoring case and accents.
func (c *CheckboxList) Searchable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](searchable V) *CheckboxList {
	c.searchable = filament.NewProp[bool](searchable)

	return c
}

// SearchPrompt sets the search input's placeholder and accessible name,
// "Start typing to search" until it's set. Like the other messages, an empty
// or blank text keeps the default.
func (c *CheckboxList) SearchPrompt[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *CheckboxList {
	c.searchPrompt = filament.NewProp[string](message)

	return c
}

// NoSearchResultsMessage sets the message shown when no option matches the
// search, "No options match your search." until it's set.
func (c *CheckboxList) NoSearchResultsMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) *CheckboxList {
	c.noSearchResults = filament.NewProp[string](message)

	return c
}

// BulkToggleable shows buttons that check or uncheck every enabled option
// the search shows.
func (c *CheckboxList) BulkToggleable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](bulkToggleable V) *CheckboxList {
	c.bulkToggleable = filament.NewProp[bool](bulkToggleable)

	return c
}

// SelectAllAction customizes the button that checks every option with a
// callback, or restores the default with true, as [Repeater.AddAction] does.
// It checks the options in the browser, so the action can't open a modal.
func (c *CheckboxList) SelectAllAction[V actionCustomizer](configure V) *CheckboxList {
	customizeItemAction(c, &c.invalidActions, "SelectAllAction", "selectAll", nil, configure)

	return c
}

// DeselectAllAction customizes the button that unchecks every option, as
// [CheckboxList.SelectAllAction] does.
func (c *CheckboxList) DeselectAllAction[V actionCustomizer](configure V) *CheckboxList {
	customizeItemAction(c, &c.invalidActions, "DeselectAllAction", "deselectAll", nil, configure)

	return c
}

// MinItems sets the fewest options the list accepts, none until it's set: an
// int, a callback, or an [filament.Expression] the browser follows. An empty
// list fails it even when the field isn't [filament.FieldBase.Required]. Its
// message is "min" in [filament.FieldBase.ValidationMessages].
func (c *CheckboxList) MinItems[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](count V) *CheckboxList {
	c.itemCount.min = filament.NewProp[int](count)

	return c
}

// MaxItems sets the most options the list accepts, none until it's set. At
// the maximum, the user can't check the other options, and the server
// rejects more whatever the browser sends. Its message is "max" in
// [filament.FieldBase.ValidationMessages].
func (c *CheckboxList) MaxItems[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](count V) *CheckboxList {
	c.itemCount.max = filament.NewProp[int](count)

	return c
}

// EnabledOptions returns the current labels keyed by the values the user can check.
func (c *CheckboxList) EnabledOptions(ctx *filament.Context) (map[string]any, error) {
	options, err := c.loadedOptions(ctx)
	if err != nil {
		return nil, err
	}

	return enabledLabels(options), nil
}

// DisableOptionsWhenSelectedInSiblingRepeaterItems disables other items'
// choices and enables distinct validation and live updates.
func (c *CheckboxList) DisableOptionsWhenSelectedInSiblingRepeaterItems() *CheckboxList {
	c.disabling.siblings = true

	return c.Distinct().Live(true)
}

// FixIndistinctState unchecks the same options in other repeater items.
func (c *CheckboxList) FixIndistinctState[V bool | func(ctx *filament.Context) (bool, error)](condition V) *CheckboxList {
	c.disabling.fixIndistinctChoices(&c.FieldBase, c.stateName, filament.NewProp[bool](condition))

	return c.Live(condition)
}

// DependsOnSiblingItems refreshes options disabled by other items' choices.
func (c *CheckboxList) DependsOnSiblingItems() bool { return c.disabling.siblings }

// Relationship lists the records of the parent's belongs_to_many
// relationship as options and saves the checked links. Set
// AuthorizeOptionUsing even when the relationship has a scope. The list shows
// up to 100 authorized options. With more, the field is disabled and saving
// leaves its links unchanged. The title column can vary by context.
func (c *CheckboxList) Relationship[Parent, Related any, V string | func(*filament.Context) (string, error)](name string, title V) *CheckboxList {
	name = db.ColumnName(cmp.Or(name, c.stateName))
	fields.DefaultLabelFrom(c, name)
	r := &c.relationship
	r.title = filament.NewProp[string](title)
	r.modify = nil
	metadata, setupError := describeRelationship[Parent, Related](name, nil)
	if setupError == nil && metadata.foreignKey != "" {
		setupError = fmt.Errorf("filament: a relationship checkbox list requires a belongs_to_many relationship, but %s.%s is belongs_to", reflect.TypeFor[Parent](), name)
	}
	r.validate = func() error {
		if setupError != nil {
			return setupError
		}
		if authorize, ok := r.authorize.(func(*filament.Context, *Related) error); !ok || authorize == nil {
			return fmt.Errorf("filament: a relationship checkbox list requires AuthorizeOptionUsing for %s", reflect.TypeFor[Related]())
		}
		if column, fixed := r.title.Value(); fixed && column == "" && r.label == nil {
			return errors.New("filament: a relationship checkbox list requires a title column or GetOptionLabelFromRecordUsing")
		}
		if r.modify != nil {
			if modify, ok := r.modify.(func(*filament.Context, *model.Builder[Related], *string) *model.Builder[Related]); !ok || modify == nil {
				return errors.New("filament: the relationship modifier must use the related model")
			}
		}
		return nil
	}
	load := func(ctx *filament.Context, lookup optionLookup) ([]SelectOption, error) {
		if err := r.validate(); err != nil {
			return nil, err
		}
		if ctx.SubjectType() != reflect.TypeFor[Parent]() {
			return nil, errors.New("filament: the checkbox list's subject must match the relationship")
		}

		return relationshipChoices[Parent, Related](ctx, r, metadata, lookup)
	}
	r.load = load
	// Every authorized option, listed at once and searched in the browser, or
	// nil when more match than the field can list.
	c.relationshipList = func(ctx *filament.Context) ([]SelectOption, error) {
		parent, _ := ctx.Subject[Parent]() // load reports a subject that doesn't match.
		key := struct {
			field          *CheckboxList
			parent         *Parent
			repeater, item string
		}{c, parent, ctx.ParentRepeaterStatePath(), ctx.ParentRepeaterItemKey()}
		options, err := fields.Remember(ctx, key, func() (any, error) {
			options, err := load(ctx, optionLookup{limit: maxLabels + 1})
			if err != nil || len(options) > maxLabels {
				return []SelectOption(nil), err
			}

			return options, nil
		})
		if err != nil {
			return nil, err
		}

		return options.([]SelectOption), nil
	}
	c.optionsError = nil
	c.optionList.options = filament.NewSelectOptionsProp(func(ctx *filament.Context) ([]SelectOption, error) {
		options, err := c.relationshipList(ctx)
		if options == nil {
			options = []SelectOption{}
		}

		return options, err
	})
	r.association = &filament.Association{
		Name: name,
		LinkedKeys: func(ctx *filament.Context) ([]any, error) {
			options, err := load(ctx, optionLookup{linked: true, limit: maxLabels + 1})
			if err != nil || len(options) > maxLabels {
				return nil, err
			}
			linked := make([]any, len(options))
			for index, option := range options {
				linked[index] = option.Key()
			}

			return linked, nil
		},
		AuthorizedKeys: func(ctx *filament.Context, value any) ([]any, error) {
			if value == nil {
				return nil, nil
			}

			return authorizedOptionKeys(ctx, value, true, func(ctx *filament.Context, values []string) ([]SelectOption, error) {
				options, err := load(ctx, optionLookup{values: values})
				if err != nil {
					return nil, err
				}

				return c.disabling.apply(ctx, options, c.disabling.siblingChoices(ctx, c, c.stateName))
			})
		},
		PivotData: r.pivotData(metadata),
		// Above the limit, the field can't show every option it would save, so it edits none of them.
		CanListOptions: func(ctx *filament.Context) (bool, error) {
			options, err := c.relationshipList(ctx)

			return options != nil, err
		},
	}

	return c
}

// RelationshipWithoutTitle uses GetOptionLabelFromRecordUsing for labels and
// the related key for ordering.
func (c *CheckboxList) RelationshipWithoutTitle[Parent, Related any](name string) *CheckboxList {
	return c.Relationship[Parent, Related](name, "")
}

// RelationshipModifyQueryUsing filters or orders the scoped related models.
// The browser searches the listed options, so the query never searches.
func (c *CheckboxList) RelationshipModifyQueryUsing[T any](modify func(ctx *filament.Context, query *model.Builder[T]) *model.Builder[T]) *CheckboxList {
	// A nil callback stays a startup problem, as for a select.
	var shared func(*filament.Context, *model.Builder[T], *string) *model.Builder[T]
	if modify != nil {
		shared = func(ctx *filament.Context, query *model.Builder[T], _ *string) *model.Builder[T] {
			return modify(ctx, query)
		}
	}

	return c.relationshipField.RelationshipModifyQueryUsing(shared)
}

// GetOptionDescriptionFromRecordUsing shows text below each related option.
// An empty text shows none.
func (c *CheckboxList) GetOptionDescriptionFromRecordUsing[T any, V string | filament.HTMLString](description func(ctx *filament.Context, record *T) (V, error)) *CheckboxList {
	c.relationship.description = func(ctx *filament.Context, value any) (any, error) {
		record, ok := value.(*T)
		if !ok {
			return nil, errors.New("filament: GetOptionDescriptionFromRecordUsing must use the related model")
		}

		return description(ctx, record)
	}

	return c
}

// WithoutGetOptionDescriptionFromRecordUsing removes the related options' descriptions.
func (c *CheckboxList) WithoutGetOptionDescriptionFromRecordUsing() *CheckboxList {
	c.relationship.description = nil

	return c
}

// LocalItemSupport lets the browser render options that need no callbacks.
func (c *CheckboxList) LocalItemSupport() filament.LocalItemSupport {
	if c.relationship.validate != nil || len(c.disabling.predicates) > 0 || filament.HasCallbacks(c.options, c.descriptions, c.gridDirection,
		c.searchable, c.searchPrompt, c.noSearchResults, c.bulkToggleable, c.itemCount.min, c.itemCount.max) {
		return filament.LocalItemSupport{}
	}

	return filament.LocalItemSupport{Component: c, FixedDefault: true}
}

// BrowserState converts filled numbers and bools to text, as option values
// are, and a single value to a list of it, without repeats. Nil starts with
// nothing checked.
func (c *CheckboxList) BrowserState(_ *filament.Context, value any) (any, error) {
	items, isList := value.([]any)
	if !isList {
		if value == nil || value == "" {
			return []any{}, nil
		}
		items = []any{value}
	}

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

// SubmittedState submits an empty list for a list the browser holds as nil.
func (c *CheckboxList) SubmittedState(_ *filament.Context, value any) (any, error) {
	if value == nil || value == "" {
		return []any{}, nil
	}

	return value, nil
}

// SubmitValue submits each checked option's [SelectOption.Key]. It converts
// after validation, so rules compare the text the browser holds.
func (c *CheckboxList) SubmitValue(ctx *filament.Context, value any) (any, error) {
	if items, ok := value.([]any); !ok || len(items) == 0 {
		return value, nil
	}
	options, err := c.loadedOptions(ctx)
	if err != nil {
		return nil, err
	}

	return submittedChoice(value, options, false), nil
}

// ValidateState checks that each value is a distinct enabled option and that
// the list holds as many as MinItems and MaxItems allow.
func (c *CheckboxList) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	invalid := field.ValidationMessage("in", localization.Get(ctx, "The selected :attribute is invalid."))
	items, isList := value.([]any)
	if value != nil && !isList {
		return invalid, nil
	}
	if len(items) == 0 {
		if required := field.RequiredError(nil); required != "" {
			return required, nil
		}

		return c.itemCount.error(ctx, field, 0)
	}

	enabled, err := c.EnabledOptions(ctx)
	if err != nil {
		return "", err
	}
	// More values than enabled options can't all be distinct choices.
	if len(items) > len(enabled) {
		return invalid, nil
	}
	seen := make(map[string]bool, len(items))
	for _, item := range items {
		text, isText := item.(string)
		if !isText || seen[text] {
			return invalid, nil
		}
		seen[text] = true
	}
	if message, err := c.itemCount.error(ctx, field, len(items)); err != nil || message != "" {
		return message, err
	}
	for text := range seen {
		if _, found := enabled[text]; !found {
			return invalid, nil
		}
	}

	return "", nil
}

// Validate reports invalid fixed options and settings that need a relationship.
func (c *CheckboxList) Validate() error {
	var problems []string
	if c.relationship.validate != nil {
		if err := c.relationship.validate(); err != nil {
			problems = append(problems, err.Error())
		}
	} else if setting := c.relationship.configuredSetting(); setting != "" {
		problems = append(problems, setting+" requires a Relationship")
	}
	if c.optionsError != nil {
		problems = append(problems, c.optionsError.Error())
	} else if options, fixed := c.options.Value(); fixed {
		if err := validateCheckboxListOptions(options); err != nil {
			problems = append(problems, err.Error())
		}
	}
	problems = append(problems, c.itemCount.problems()...)
	problems = append(problems, c.invalidActions.problems()...)

	return errors.Join(c.FieldBase.Validate(), joinProblems(problems))
}

// Props sends a flat list and preserves option expressions only when the
// server doesn't need to apply a predicate or compare other repeater items.
// A relationship with too many options sends none.
func (c *CheckboxList) Props(ctx *filament.Context, _ filament.ResolvedField) (any, error) {
	unavailable := fields.LinksUnavailable(ctx)
	options := []SelectOption{}
	if !unavailable {
		var err error
		options, err = c.loadedOptions(ctx)
		if err != nil {
			return nil, err
		}
	}
	props, err := c.listProps(ctx)
	if err != nil {
		return nil, err
	}

	props["options"] = options
	if !unavailable && !c.disabling.configured() {
		props["options"] = filament.ResolvedProp(options, c.options)
	}
	props["searchable"] = c.searchable
	props["searchPrompt"] = filament.OrIfBlank(c.searchPrompt, localization.Get(ctx, "filament-forms::components.select.search_prompt"))
	props["noSearchResultsMessage"] = filament.OrIfBlank(c.noSearchResults, localization.Get(ctx, "filament-forms::components.select.no_search_results_message"))
	props["bulkToggleable"] = c.bulkToggleable
	maps.Copy(props, c.itemCount.props())

	return props, nil
}

// requiresValue reports whether a fixed minimum number of items rejects a missing value.
func (c *CheckboxList) requiresValue() bool { return fixedCount(c.itemCount.min) > 0 }

// jsonSchema lists fixed options. A required checkbox list needs at least one.
func (c *CheckboxList) jsonSchema(required bool) map[string]any {
	value := map[string]any{"type": "string"}
	if values := fixedOptionValues(c.options, false); values != nil {
		value["enum"] = values
	}

	schema := map[string]any{"type": "array", "items": value, "uniqueItems": true}
	minimum := 0
	if required {
		minimum = 1
	}
	if minItems := max(fixedCount(c.itemCount.min), minimum); minItems > 0 {
		schema["minItems"] = minItems
	}
	if maxItems := fixedCount(c.itemCount.max); maxItems > 0 {
		schema["maxItems"] = maxItems
	}

	return schema
}

func (c *CheckboxList) loadedOptions(ctx *filament.Context) ([]SelectOption, error) {
	if c.optionsError != nil {
		return nil, c.optionsError
	}
	options, err := c.options.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if err := validateCheckboxListOptions(options); err != nil {
		return nil, err
	}

	return c.disabling.apply(ctx, options, c.disabling.siblingChoices(ctx, c, c.stateName))
}

func validateCheckboxListOptions(options []SelectOption) error {
	return validateFlatOptions("checkbox list", options)
}
