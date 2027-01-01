// Package fields shares field behaviour that isn't part of the public API.
package fields

import (
	"context"
	"reflect"
)

// TranslatedSetting carries a request-time default through NewProp without
// requiring the feature packages to import private Prop implementation details.
type TranslatedSetting struct {
	Setting any
	Key     string
}

// TableHeading is the label and required mark of a table column that a
// repeater builds from one field of its item schema.
type TableHeading struct {
	Label    string
	Required bool
}

// TableHeadings returns a heading for each component of schema, a
// *filament.Schema, from its fixed label and required mark, or a problem
// naming the first component that isn't a field or whose label or required
// mark is a callback or expression. Package filament sets it.
var TableHeadings func(schema any) ([]TableHeading, string)

// SetOptionKey preserves the native type of a relationship key read from model metadata.
var SetOptionKey func(option any, value string, key any)

// SetOptionDescription sets the description of option, a
// *filament.SelectOption, from a string or a filament.HTMLString, or clears it
// when the text is blank.
var SetOptionDescription func(option any, description any)

// NewEnumOption marks constants passed to SelectOptions even if they have no methods.
var NewEnumOption func(key any) any

// IsEnumOption excludes named keys used as record IDs in NewSelectOption.
var IsEnumOption func(option any) bool

// DefaultLabel turns a field or block name into its default label.
var DefaultLabel func(name string) string

// DefaultLabelFrom changes the name used for a field's generated label.
var DefaultLabelFrom func(field any, name string)

// FixedItemDefaults identifies collections whose DefaultState supplies literal rows.
var FixedItemDefaults func(field any, fixed bool)

// AttributeOptions returns the options set on attribute, a
// *filament.Attribute: a []filament.SelectOption, a
// func(*filament.Context) ([]filament.SelectOption, error), or a
// filament.Expression[[]filament.SelectOption]. Without them, it returns a
// callback inferring them from the request subject's field type. Package
// filament sets it.
var AttributeOptions func(attribute any) any

// PivotOptions returns the options set on a pivot attribute, as
// AttributeOptions does, or nil when it sets none, since a related record's
// form can't infer them from the join model.
var PivotOptions func(attribute any) any

// DisplayOptions provides fixed attribute options or the subject field type's
// choices to read-only entries without resolving form settings.
var DisplayOptions func(attribute any, subject reflect.Type) any

// BindOption supplies an action's default fill and save handlers from the
// related ModelPersistence. Resolve and selected use that model's pointer type.
var BindOption func(action, persistence, resolve, selected any)

// FilterOptions identifies the request's option provider for the readable
// model field being filtered, never a field selected by browser input.
type FilterOptions struct{}

// SelectFilterValues returns enabled keys and a context that reuses those
// choices during comparisons. Package filters sets it when imported.
var SelectFilterValues = func(ctx context.Context, filter any) (context.Context, []string, error) { return ctx, nil, nil }

// ShareSelectFilterOptions resolves a loader shared by a list and its API
// override only once. Package filters sets it when imported.
var ShareSelectFilterOptions = func(ctx context.Context, source, override any) context.Context { return ctx }

// EmptyRelationshipOption is the key of a relationship select filter's option
// for records without a related record.
const EmptyRelationshipOption = "__empty"

// FilterRelationship makes field, a *forms.Select with a relationship, list
// the options of a table's relationship select filter: those of a blank
// record of the filtered model, whichever kind its relationship is and
// whether or not the select is multiple. A non-nil emptyOptionLabel adds the
// EmptyRelationshipOption option, which leads the first page when its label
// matches the search. It returns the relationship's name and the related key
// column that the filter matches. Package forms sets it.
var FilterRelationship func(field any, emptyOptionLabel *string) (name, key string)

// RelationshipFilterQuery returns how filter, a *filters.SelectFilter with a
// relationship, matches records: a func(context.Context, *model.Builder[T],
// any) *model.Builder[T] for the filtered model T that takes the value its
// ResolveValue returned. It returns nil for other filters. Package filters
// sets it when imported.
var RelationshipFilterQuery = func(filter any) any { return nil }

// SelectFilterMultiple reports whether filter, a *filters.SelectFilter, takes
// a list of options. Package filters sets it when imported.
var SelectFilterMultiple = func(ctx context.Context, filter any) (bool, error) { return false, nil }

// Ternary holds the settings of a filters.TernaryFilter that package filament
// applies. True, False, Blank and Base are its query callbacks, and True is nil
// unless Queries replaced the attribute's condition.
type Ternary struct {
	Nullable                 bool
	True, False, Blank, Base any
}

// NeedsModelQuery reports whether custom or base queries need a model query,
// so the filter keeps the resource list's definition and a data source can't use it.
func (t Ternary) NeedsModelQuery() bool { return t.True != nil || t.Base != nil }

// TernaryFilter returns the settings of a filters.TernaryFilter, or false for
// another filter. Package filters sets it when imported.
var TernaryFilter = func(filter any) (Ternary, bool) { return Ternary{}, false }

// AttributeLabel returns the fixed label of attribute, a *filament.Attribute,
// or false when it has none or it's a callback or expression. Package
// filament sets it.
var AttributeLabel func(attribute any) (string, bool)

// IsLocked reports whether the server prevents editing a rendered ResolvedField,
// as opposed to a disabled expression the browser can reevaluate.
var IsLocked func(field any) bool

// PropExpression returns a copy of a setting's Expression[T], or nil for
// callbacks and fixed values, so a component can map its results per request.
var PropExpression func(setting any) any

// MapExpressionResults replaces every result of a *filament.Expression[T],
// including inactive branches, after decoding each result as T.
var MapExpressionResults func(expression any, convert func(any) (any, error)) error

// Remember returns what load returns, loading it once per request for key
// while the form values in ctx, a *filament.Context, stay the same. Package
// filament sets it.
var Remember = func(_ context.Context, _ any, load func() (any, error)) (any, error) { return load() }

// RememberInRequest returns what load returns, loading it once per request
// for key whatever the form values, until a submit succeeds. Package
// filament sets it.
var RememberInRequest = func(_ context.Context, _ any, load func() (any, error)) (any, error) { return load() }

// RecallInRequest returns what RememberInRequest kept for key in this
// request, if anything. Package filament sets it.
var RecallInRequest = func(_ context.Context, _ any) (any, bool) { return nil, false }

// PageCells keys, in a request, the chosen values of a table page's cells of
// Column whose attribute's dependencies have the values Dependencies encodes
// as JSON, so the column can label them with one lookup.
type PageCells struct {
	Column       any
	Dependencies string
}

// WrapLabelLookup replaces a select's label lookup, if it has one, with what
// wrap returns for it, keeping how a relationship treats its labels. Package
// forms sets it.
var WrapLabelLookup func(field, wrap any)

// EditableCellField makes each cell of column, which embeds
// filament.EditableColumnBase, send the props of its field named in props,
// and lets searchTableColumnOptions run the first of the field's methods
// named in methods. Package filament sets it.
var EditableCellField func(column any, props, methods []string)

// SiblingRepeaterItemStates returns field's value in each other item of the
// repeater around it, keyed by the field's state path in that item, which
// Context.Set takes with a leading "/". Hooks skip later edits in the batch.
var SiblingRepeaterItemStates func(ctx context.Context, field any, skipLaterUpdates bool) map[string]any

// DescribeInputUsing sets how field, a field embedding filament.FieldBase,
// describes the value an API or agent sends, from fixed settings only. schema
// returns its JSON Schema without its presence or null, for a field that
// rejects a missing value or not. requiresValue reports whether a fixed
// setting other than Required rejects a missing value, and fills whether the
// field's default fills a missing value. A nil hook keeps the default.
// Package filament sets it.
var DescribeInputUsing func(field any, schema func(required bool) map[string]any, requiresValue, fills func() bool)

// InspectSettingsUsing adds settings of field, a field embedding
// filament.FieldBase, that inspection reports when a callback or expression
// decides them. settings returns each filament.Prop[bool] by its fact name,
// the setter's name in camel case, such as multiple. Package filament sets it.
var InspectSettingsUsing func(field any, settings func() map[string]any)

// Fills reports whether a fixed default fills a missing value, unlike nil,
// empty text or an empty list.
func Fills(value any) bool {
	switch value := value.(type) {
	case nil:
		return false
	case string:
		return value != ""
	}
	list := reflect.ValueOf(value)

	return list.Kind() != reflect.Slice || list.Len() > 0
}

// DistinctWhen adds field's distinct rule, which applies while condition, a
// filament.Prop[bool], holds. Package filament sets it.
var DistinctWhen func(field any, condition any)

// CollectionActionUsing binds configure to the built-in button of operation on
// collection, a field embedding filament.FieldBase, whose operations other
// than those that run in the browser need filament.ItemsBase, or restores the
// default with a nil configure. label is a *filament.Prop[string], or nil for
// the default label, newAction makes the button's action, and configure returns a
// replacement component, or nil to keep the action. Package filament sets it.
var CollectionActionUsing func(collection any, operation string, label any, newAction func() any, configure func(ctx context.Context, action any) (any, error))

// DraftAction edits an existing form draft without converting its items to JSON.
var DraftAction func(action any, operation string, schema func(context.Context) (any, error), save func(context.Context, map[string]any) (any, error))

// KeyValueSettings are the settings of a key-value field's inputs, each a
// filament.Prop[string], or a filament.Prop[bool] for the editable ones.
type KeyValueSettings struct {
	KeyLabel, ValueLabel             any
	KeyPlaceholder, ValuePlaceholder any
	EditableKeys, EditableValues     any
}

// KeyValueSchema returns the *filament.Prop[*filament.Schema] of each row of
// a key-value field. Package filament sets it.
var KeyValueSchema func(settings KeyValueSettings) any

// CollectionGuards gives collection, a field embedding
// filament.ItemsBase, the checks its own methods make before deleting an
// item, in the item's *filament.Context, and reordering items, in the
// collection's, so saving its relationship applies them to the submitted
// items. Package filament sets it.
var CollectionGuards func(collection any, canDeleteItem func(itemContext context.Context) (bool, error), canReorderItems func(ctx context.Context) (bool, error))
