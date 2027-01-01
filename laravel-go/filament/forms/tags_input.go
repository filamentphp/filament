package forms

import (
	"encoding/json"
	"maps"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

// TagsInput holds a list of tags the user types, and submits them as a
// []any of strings, or joined into one string with [TagsInput.Separator].
//
// It fills from a list, with numbers as text, or from a string that
// Separator splits. Other values start it empty.
type TagsInput struct {
	filament.FieldBase[*TagsInput]
	Affixes[*TagsInput]

	placeholder        *filament.Prop[string]
	readOnly           filament.Prop[bool]
	separator          filament.Prop[string]
	suggestions        filament.Prop[[]string]
	splitKeys          filament.Prop[[]string]
	tagPrefix          filament.Prop[string]
	tagSuffix          filament.Prop[string]
	color              filament.Prop[filament.Color]
	reorderable        filament.Prop[bool]
	loadingPlaceholder filament.Prop[filament.HTMLString]
	nestedRules        []conditionalRules
}

var _ filament.Field = (*TagsInput)(nil)

// conditionalRules are rules that apply while their condition holds.
type conditionalRules struct {
	rules     filament.Prop[[]validation.Rule]
	condition filament.Prop[bool]
}

// NewTagsInput returns a tags input for the form value name, which starts
// with no tags.
func NewTagsInput(name string) *TagsInput {
	field := &TagsInput{color: filament.NewProp[filament.Color](filament.ColorPrimary)}
	field.FieldBase = filament.NewFieldBase(field, "tags-input", name)
	field.Affixes = NewAffixes(field)
	fields.DescribeInputUsing(field, func(required bool) map[string]any {
		schema := map[string]any{"type": "array", "items": map[string]any{"type": "string"}}
		if required {
			schema["minItems"] = 1
		}

		return schema
	}, nil, nil)

	return field
}

// NewTagsInputFromAttribute returns a tags input named after the case, with
// its attribute's label and rules.
func NewTagsInputFromAttribute(attributeCase filament.HasAttribute) *TagsInput {
	return filament.FromAttribute(attributeCase, NewTagsInput)
}

// Placeholder sets the text shown where the user types a new tag: a string, a
// callback, or an [filament.Expression] the browser follows. It's "New tag"
// until it's set, or none while the field is disabled or read-only. An empty
// text shows none.
func (t *TagsInput) Placeholder[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](placeholder V) *TagsInput {
	t.placeholder = new(filament.NewProp[string](placeholder))

	return t
}

// ReadOnly shows the tags without letting the user add, remove or reorder
// them: a bool, a callback, or an [filament.Expression] the browser follows.
// The field is still focusable, and its tags still validate and submit.
func (t *TagsInput) ReadOnly[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](condition V) *TagsInput {
	t.readOnly = filament.NewProp[bool](condition)

	return t
}

// Separator submits the tags as one string joined by separator, such as ",",
// after validation, and splits a string the form fills into its tags,
// leaving out blank ones: a string, or a callback that works it out from ctx.
// An empty separator submits the list.
func (t *TagsInput) Separator[V string | func(ctx *filament.Context) (string, error)](separator V) *TagsInput {
	t.separator = filament.NewProp[string](separator)

	return t
}

// Suggestions sets the tags offered while the user types, leaving out those
// already added: a list, a callback, or an [filament.Expression] the browser
// follows. The user can still add tags that aren't suggested.
func (t *TagsInput) Suggestions[V []string | func(ctx *filament.Context) ([]string, error) | filament.Expression[[]string]](suggestions V) *TagsInput {
	t.suggestions = filament.NewProp[[]string](suggestions)
	if fixedSuggestions, ok := any(suggestions).([]string); ok {
		t.suggestions = filament.NewProp[[]string](slices.Clone(fixedSuggestions))
	}

	return t
}

// SplitKeys sets the keys that add the typed tag besides Enter, named as
// `KeyboardEvent.key` names them, such as "," or "Tab", as Suggestions takes
// them.
func (t *TagsInput) SplitKeys[V []string | func(ctx *filament.Context) ([]string, error) | filament.Expression[[]string]](keys V) *TagsInput {
	t.splitKeys = filament.NewProp[[]string](keys)
	if fixedKeys, ok := any(keys).([]string); ok {
		t.splitKeys = filament.NewProp[[]string](slices.Clone(fixedKeys))
	}

	return t
}

// TagPrefix shows text before each tag without adding it to the value: a
// string, a callback, or an [filament.Expression] the browser follows. An
// empty text shows none.
func (t *TagsInput) TagPrefix[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](prefix V) *TagsInput {
	t.tagPrefix = filament.NewProp[string](prefix)

	return t
}

// TagSuffix shows text after each tag, as TagPrefix takes it.
func (t *TagsInput) TagSuffix[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](suffix V) *TagsInput {
	t.tagSuffix = filament.NewProp[string](suffix)

	return t
}

// Color sets the tags' color, [filament.ColorPrimary] until it's set: a
// color, a callback, or an [filament.Expression] the browser follows.
func (t *TagsInput) Color[V filament.Color | func(ctx *filament.Context) (filament.Color, error) | filament.Expression[filament.Color]](color V) *TagsInput {
	t.color = filament.NewProp[filament.Color](color)

	return t
}

// Reorderable sets whether the user can drag the tags into a new order, or
// move them with the keyboard, false until it's set: a bool, a callback, or an
// [filament.Expression] the browser follows.
func (t *TagsInput) Reorderable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](reorderable V) *TagsInput {
	t.reorderable = filament.NewProp[bool](reorderable)

	return t
}

// LoadingPlaceholder shows trusted decorative HTML while the tags input
// loads, instead of its tags and placeholder.
func (t *TagsInput) LoadingPlaceholder[V filament.HTMLString | func(*filament.Context) (filament.HTMLString, error)](html V) *TagsInput {
	t.loadingPlaceholder = filament.NewProp[filament.HTMLString](html)

	return t
}

// NestedRecursiveRules adds Laravel Go validation rules that each tag must
// pass, such as rule.Min(3), after StripCharacters and Trim, as
// [filament.FieldBase.Rules] takes them. The field shows the first failing
// tag's message, which names the field. Calling it again adds to the earlier
// rules.
func (t *TagsInput) NestedRecursiveRules[V []validation.Rule | func(ctx *filament.Context) ([]validation.Rule, error)](rules V) *TagsInput {
	return t.NestedRecursiveRulesWhen(rules, true)
}

// NestedRecursiveRule adds one rule to the field's
// [TagsInput.NestedRecursiveRules].
func (t *TagsInput) NestedRecursiveRule(tagRule validation.Rule) *TagsInput {
	return t.NestedRecursiveRules([]validation.Rule{tagRule})
}

// NestedRecursiveRulesWhen adds rules each tag must pass while condition
// holds: a bool, a callback, or an [filament.Expression], which the server
// works out from the submitted state.
func (t *TagsInput) NestedRecursiveRulesWhen[V []validation.Rule | func(ctx *filament.Context) ([]validation.Rule, error), C bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](rules V, condition C) *TagsInput {
	setting := filament.NewProp[[]validation.Rule](rules)
	if fixedRules, ok := any(rules).([]validation.Rule); ok {
		setting = filament.NewProp[[]validation.Rule](slices.Clone(fixedRules))
	}
	t.nestedRules = append(t.nestedRules, conditionalRules{rules: setting, condition: filament.NewProp[bool](condition)})

	return t
}

// NestedRecursiveValidationRules requires each tag to be a string, then
// applies the rules whose condition holds.
func (t *TagsInput) NestedRecursiveValidationRules(ctx *filament.Context) ([]validation.Rule, error) {
	rules := []validation.Rule{rule.String}
	for _, setting := range t.nestedRules {
		applies, err := setting.condition.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if !applies {
			continue
		}

		resolved, err := setting.rules.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		rules = append(rules, resolved...)
	}

	return rules, nil
}

// LocalItemSupport lets the browser add rows when the field's settings need
// no callbacks.
func (t *TagsInput) LocalItemSupport() filament.LocalItemSupport {
	if (t.placeholder != nil && filament.HasCallbacks(*t.placeholder)) || t.HasAffixCallbacks() ||
		filament.HasCallbacks(t.readOnly, t.separator, t.suggestions, t.splitKeys, t.tagPrefix, t.tagSuffix, t.color, t.reorderable, t.loadingPlaceholder) {
		return filament.LocalItemSupport{}
	}

	return filament.LocalItemSupport{Component: t, FixedDefault: true}
}

// DefaultState starts with no tags.
func (t *TagsInput) DefaultState(*filament.Context) (any, error) { return []any{}, nil }

// BrowserState splits a string by the separator, leaving out blank tags, or
// starts empty without one. A list keeps its text and numbers, with numbers as
// text, and leaves out other items. Other values start empty.
func (t *TagsInput) BrowserState(ctx *filament.Context, value any) (any, error) {
	if text, ok := value.(string); ok {
		separator, err := t.separator.Resolve(ctx)
		if err != nil || separator == "" {
			return []any{}, err
		}

		tags := []any{}
		for tag := range strings.SplitSeq(text, separator) {
			if strings.TrimSpace(tag) != "" {
				tags = append(tags, tag)
			}
		}

		return tags, nil
	}

	value, err := wire.Normalize(value)
	if err != nil {
		return nil, err
	}
	items, ok := value.([]any)
	if !ok {
		return []any{}, nil
	}

	tags := make([]any, 0, len(items))
	for _, item := range items {
		switch item := item.(type) {
		case string:
			tags = append(tags, item)
		case json.Number:
			tags = append(tags, item.String())
		}
	}

	return tags, nil
}

// ValidateState requires a list, with a tag left after cleanup when the field
// is required.
func (t *TagsInput) ValidateState(ctx *filament.Context, value any, field filament.ResolvedField) (string, error) {
	if _, ok := value.([]any); !ok && value != nil {
		return field.ValidationMessage("list", localization.Get(ctx, "The :attribute field must be a list.")), nil
	}
	cleaned, err := t.SubmittedState(ctx, value)
	if err != nil {
		return "", err
	}

	return field.RequiredError(cleaned), nil
}

// SubmittedState cleans each tag as StripCharacters and Trim configure,
// leaving out tags that clean to nothing, and submits no tags for nil.
func (t *TagsInput) SubmittedState(ctx *filament.Context, value any) (any, error) {
	if value == nil {
		return []any{}, nil
	}
	items, ok := value.([]any)
	if !ok {
		return value, nil
	}

	tags := make([]any, 0, len(items))
	for _, item := range items {
		if text, isText := item.(string); isText {
			cleaned, err := t.CleanState(ctx, text)
			if err != nil {
				return nil, err
			}
			if cleaned == "" {
				continue
			}
			item = cleaned
		}
		tags = append(tags, item)
	}

	return tags, nil
}

// SubmitValue joins the tags with the separator, after validation checks each
// one.
func (t *TagsInput) SubmitValue(ctx *filament.Context, value any) (any, error) {
	items, ok := value.([]any)
	if !ok {
		return value, nil
	}
	separator, err := t.separator.Resolve(ctx)
	if err != nil || separator == "" {
		return value, err
	}

	tags := make([]string, 0, len(items))
	for _, item := range items {
		if tag, isText := item.(string); isText {
			tags = append(tags, tag)
		}
	}

	return strings.Join(tags, separator), nil
}

// Props returns the tags input settings for the current form state.
func (t *TagsInput) Props(ctx *filament.Context, field filament.ResolvedField) (any, error) {
	color, err := filament.ColorProp(ctx, t.color, "tags input")
	if err != nil {
		return nil, err
	}

	props := map[string]any{
		"readOnly":           t.readOnly,
		"suggestions":        filament.MapProp(t.suggestions, listOrEmpty),
		"splitKeys":          filament.MapProp(t.splitKeys, listOrEmpty),
		"tagPrefix":          filament.MapProp(t.tagPrefix, wire.TextOrNull),
		"tagSuffix":          filament.MapProp(t.tagSuffix, wire.TextOrNull),
		"color":              color,
		"reorderable":        t.reorderable,
		"loadingPlaceholder": filament.MapProp(t.loadingPlaceholder, func(html filament.HTMLString) any { return wire.TextOrNull(string(html)) }),
	}

	// A tags input that can't take new tags has no default placeholder.
	switch readOnly, err := t.readOnly.Resolve(ctx); {
	case err != nil:
		return nil, err
	case t.placeholder != nil:
		props["placeholder"] = filament.MapProp(*t.placeholder, wire.TextOrNull)
	case field.IsDisabled() || readOnly:
		props["placeholder"] = nil
	default:
		props["placeholder"] = localization.Get(ctx, "filament-forms::components.tags_input.placeholder")
	}
	maps.Copy(props, t.AffixProps())

	return props, nil
}

// listOrEmpty sends an unset list as an empty one.
func listOrEmpty(values []string) any {
	if values == nil {
		return []string{}
	}

	return values
}
