package filament

import (
	"cmp"
	"context"
	"fmt"
	"maps"
	"slices"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/validation"
)

// Field is a component whose value its form holds, validates and submits.
// Filament's own fields implement it, and so does a custom field, by
// embedding [FieldBase], which gives it every field's setters (Label,
// Required, Live, AfterStateUpdated, ...) and defaults for the rest:
//
//	import "github.com/filamentphp/filament-laravel-go"
//
//	type Rating struct {
//		filament.FieldBase[*Rating]
//
//		stars filament.Prop[int]
//	}
//
//	// The compiler checks it's a field: a method with the wrong signature
//	// would make it a plain component.
//	var _ filament.Field = (*Rating)(nil)
//
//	func NewRating(name string) *Rating {
//		rating := &Rating{stars: filament.NewProp[int](5)}
//		rating.FieldBase = filament.NewFieldBase(rating, "rating", name)
//
//		return rating
//	}
//
//	// The form resolves the Prop, and the browser follows its Expression.
//	func (r *Rating) Props(*filament.Context, filament.ResolvedField) (any, error) {
//		return map[string]any{"stars": r.stars}, nil
//	}
//
// The form handles what the shared setters set: hiding, disabling, hooks,
// live updates and partial renders. Its React component, registered under
// the type given to [NewFieldBase], receives the props every field has
// (name, label, helperText, required, disabled and live)
// and those Props returns. The other methods' defaults suit a field
// holding one value; a field overrides them to hold, convert, validate or
// call something else. Each one that takes a [Context] gets the request and a
// copy of the form's state, at the component around the field, so
// [Context.Get] reads its siblings.
type Field interface {
	MethodComponent
	// Props returns the props of the field's React component, besides
	// those every field has, as a JSON object, whose values may be a [Prop]
	// or [MapProp] or [ResolvedProp]'s result. It isn't called while the
	// field is hidden, unless an [Expression] hides it.
	Props(ctx *Context, field ResolvedField) (any, error)
	// DefaultState returns the value the field starts with when the form
	// fills none, which for a field with an ItemSchema is a list of its
	// items. nil, or no items, by default.
	DefaultState(ctx *Context) (any, error)
	// FilledState converts loaded values and defaults after FillUsing, decoded
	// with `json.Number` for numbers. It calls BrowserState by default.
	FilledState(ctx *Context, value any) (any, error)
	// BrowserState converts edits and hooks' old values to the type the
	// field's React component sends back. Unchanged by default.
	BrowserState(ctx *Context, value any) (any, error)
	// BrowserStateFormat identifies a specialized browser representation.
	// Fields sharing a state path must use the same format, even when hidden.
	BrowserStateFormat() string
	// ValidateBrowserState rejects malformed browser input before conversion
	// or update hooks. Server fills and writes aren't browser input.
	ValidateBrowserState(ctx context.Context, path string, value any) error
	// SubmittedState converts the cleaned value to the one additional
	// validation rules receive. Unchanged by default. Handle unvalidated
	// values too: Distinct also converts siblings when validating one item.
	SubmittedState(ctx *Context, value any) (any, error)
	// SubmitValue converts a scalar field's value after validation and before
	// SubmitUsing, such as an option value to a bool. Unchanged by default.
	SubmitValue(ctx *Context, value any) (any, error)
	// ValidateState returns the validation message for value, after
	// StripCharacters and Trim, or "" when it's valid. By default, a required field
	// needs a value that isn't blank, as [ResolvedField.RequiredError] says.
	ValidateState(ctx *Context, value any, field ResolvedField) (string, error)
	// NestedRecursiveValidationRules returns the rules each item of the
	// field's list must pass, such as each tag of a tags input, which the form
	// checks with the field's Rules, against the value SubmittedState
	// returns. The field shows their first failure, or each one with
	// [FieldBase.ShowAllValidationMessages], and their messages name it. None
	// by default.
	NestedRecursiveValidationRules(ctx *Context) ([]validation.Rule, error)
	// IsNumeric reports whether the field holds a number, so rules that
	// compare its size with another field's, such as [FieldBase.GT],
	// compare values that read as numbers as numbers, as Laravel does for a
	// field with its `numeric` rule. False by default.
	IsNumeric(ctx *Context) (bool, error)
	// IsLive reports whether changes need a server round trip.
	IsLive(ctx *Context) (bool, error)
	// ValidatesProtectedState opts into checking even a submitted value
	// restored from the server, for example a reference whose access can expire.
	ValidatesProtectedState() bool
	// Validate checks the field's setup, as [ValidatedComponent] does. It
	// returns nil by default.
	Validate() error
	// ItemSchema returns the presentation schema setting inside each item,
	// for a field whose value is a list of items, such as a repeater, or
	// nil, as by default. A non-nil empty schema still holds a collection.
	// Filament snapshots its configuration when resolving the tree, without
	// cloning its components. The form then holds its value as [Items], fills
	// them from a list or a map, sends the browser the item keys in order at
	// the field's state path and each item's values under
	// `<state path>.<item key>`, renders an item node for each, and
	// submits them as a list, or as a map with MapItem; BrowserState and SubmittedState aren't
	// called. A callback resolves inside each item with its subject and
	// current values, and is skipped during startup checks.
	ItemSchema() *Prop[*Schema]
	// SimpleItem returns the name of the one field each item holds, for a
	// field with an ItemSchema whose value is a flat list of that field's
	// values, such as a simple repeater, or "" for a list of maps, as by
	// default. The form fills each item from one value, holding it under this
	// name, and submits each item as its value.
	SimpleItem() string
	// ItemType selects the renderer for each item, `collection-item` by default.
	ItemType() string
	// ShouldRenderWithItem requests the whole field when a partial render
	// targets an item, for example to refresh shared headings with its cells.
	// An enclosing schema callback can replace the field, so in that case
	// Filament always renders it with the item.
	ShouldRenderWithItem() bool
	// FilledItems converts a value the form filled, after FillUsing and
	// decoded with `json.Number` for numbers, or a map or list a callback
	// set with an entry that isn't a map, to a list or map of items, for a field
	// with an ItemSchema whose stored value has another shape. Unchanged by
	// default.
	FilledItems(value any) (any, error)
	// CallbackState returns what [Context.Get] returns and the field's Rules
	// check, for a field with an ItemSchema, from its [Items] or what a
	// callback just set. Unchanged by default.
	CallbackState(value any) any
	// MapItem returns the names of the two fields each item holds, its key
	// and its value, for a field with an ItemSchema that submits a map, such
	// as a key-value field, or "" twice for a list, as by default. The form
	// leaves out items without a key, the last item with a key wins, and a
	// handler's error for a key belongs to that item's value.
	MapItem() (key, value string)
	// ShouldSubmitItem reports whether an item belongs in the submitted
	// value, for a field with an ItemSchema. item holds the values its fields
	// submit. The form leaves out the others and still maps a handler's
	// errors to the right items. True by default.
	ShouldSubmitItem(item map[string]any) bool
	// ItemProps returns the props of one item's node besides
	// its `item` key, for a field with an ItemSchema, as a map whose [Prop]
	// values the browser follows as Props' do. ctx is inside the item, so
	// ctx.Get("status") reads its fields. None by default.
	ItemProps(ctx *Context) (map[string]any, error)
	// ItemIdentity names an untrusted selector. "type" selects a schema and
	// may repeat. Record selectors must be resolved and authorized separately.
	ItemIdentity() string
	// ItemDataPath scopes the schema inside each item, leaving its selector,
	// props and actions at the item root.
	ItemDataPath() string
	// DependsOnSiblingItems reports whether adding, cloning or removing a
	// sibling item requires rendering this field again.
	DependsOnSiblingItems() bool
	// LocalDefaultItemCount returns how many empty items a new surrounding
	// item starts this field's items with in the browser, and false when only
	// the server can build them. 0 and true by default.
	LocalDefaultItemCount() (int, bool)

	base() *fieldSettings
}

// DefaultMaxItemsForProcessing is the most items a field with items holds from a request,
// unless [FieldBase.MaxItemsForProcessing] sets another.
const DefaultMaxItemsForProcessing = 100

// liveProps is how a live field sends its changes, as its React component
// receives it. A nil Debounce leaves it to the field.
type liveProps struct {
	OnBlur   bool   `json:"onBlur"`
	Debounce *int64 `json:"debounce"`
}

// ResolvedField is a field's shared settings, worked out for one request
// and the form's state, with its state path. A field inside a hidden or
// disabled component is hidden or disabled too.
type ResolvedField struct {
	ctx              context.Context
	path             string
	label            string
	helperText       string
	fixedInlineLabel bool
	required         bool
	disabled         bool
	locked           bool
	hidden           bool
	attribute        string
	messages         map[string]string
	showAll          bool
	rules            []validation.Rule
	nestedRules      []validation.Rule
	// viewDenied and updateDenied are whether the field's attribute refuses
	// viewing or changing the value, which hidden and disabled include.
	viewDenied, updateDenied bool

	// ResolveInitialValue loads this field's server fill, never an opening
	// argument. It is nil outside ValidateState and in dialogs that only
	// edit a parent draft, where the parent validates against its own fill.
	ResolveInitialValue func() (any, error) `json:"-"`
}

// StatePath returns the field's state path in its form, such as
// `address.city`, which the browser holds its value at.
func (r ResolvedField) StatePath() string { return r.path }

// Label returns the field's label.
func (r ResolvedField) Label() string { return r.label }

// Rules returns the field's [FieldBase.Rules] worked out for the submission,
// so its ValidateState can apply a rule it recognises to what the value
// refers to, such as a file upload's image dimensions.
func (r ResolvedField) Rules() []validation.Rule { return slices.Clone(r.rules) }

// IsRequired reports whether the field needs a value.
func (r ResolvedField) IsRequired() bool { return r.required }

// IsDisabled reports whether the user can't change the field.
func (r ResolvedField) IsDisabled() bool { return r.disabled }

// ValidationLabel returns how validation messages name the field: the
// field's [FieldBase.ValidationAttribute] when it has one, otherwise its label
// with the first letter lowercased, as in "The site name field is required.",
// unless the second is uppercase too, so an acronym such as "URL" or "VAT
// number" keeps its case.
func (r ResolvedField) ValidationLabel() string {
	return cmp.Or(r.attribute, lcfirstPreservingAcronyms(r.label))
}

// ValidationMessage returns the message for the built-in constraint named
// constraint, such as "required" or "max": the one
// [FieldBase.ValidationMessages] sets for it, or fallback, with each
// `:attribute` replaced by [ResolvedField.ValidationLabel]. An empty message,
// or one of only whitespace, keeps fallback, since "" means the value is
// valid. A custom field's ValidateState returns it for its own constraints,
// so apps can override their messages, such as
// field.ValidationMessage("between", "The :attribute field must be between 1 and 5 stars.").
func (r ResolvedField) ValidationMessage(constraint, fallback string) string {
	label := localization.Get(r.ctx, r.ValidationLabel())
	message := localization.Replace(r.messages[constraint], "attribute", label)
	if strings.TrimSpace(message) == "" {
		return localization.Replace(fallback, "attribute", label)
	}

	return message
}

// RequiredError returns "The … field is required.", or the message
// [FieldBase.ValidationMessages] sets for "required", when the field is
// required and value is blank: nil, a text of only whitespace, or an empty
// list or map, as Laravel's `required` rule says, and "" otherwise.
func (r ResolvedField) RequiredError(value any) string {
	if items, ok := value.(Items); ok {
		value = jsonValue(items)
	}

	if !r.required || !blank(value) {
		return ""
	}

	return r.ValidationMessage("required", localization.Get(r.ctx, "The :attribute field is required."))
}

// fieldSettings is what every field has, whatever its type, which
// [FieldBase]'s setters set.
type fieldSettings struct {
	fieldWrapper
	hints *hintSettings

	surfaces                 surfaceSet
	buttons                  collectionButtons
	kind                     string
	name                     string
	key                      string
	placement                gridPlacement
	itemLayout               ItemLayout
	label                    Prop[string]
	hasLabel                 bool
	helperText               Prop[string]
	required                 Prop[bool]
	disabled                 Prop[bool]
	hidden                   Prop[bool]
	grow                     *Prop[bool]
	submitted                Prop[bool]
	submittedHidden          Prop[bool]
	submittedDisabled        Prop[bool]
	typeRule                 validation.Rule
	rules                    []Prop[[]validation.Rule]
	in                       Prop[[]string]
	regex                    validation.Rule
	database                 databaseRules
	extraInput               []Prop[map[string]string]
	attributeName            Prop[string]
	messages                 Prop[map[string]string]
	showAllMessages          Prop[bool]
	allowHtmlMessages        Prop[bool]
	validated                Prop[bool]
	fieldDefault             Prop[any]
	hasDefault               bool
	hasFixedItemDefaults     bool
	fillUsing                func(ctx *Context, value any) (any, error)
	deriveUsing              func(ctx *Context) (any, error)
	stripCharacters          Prop[[]string]
	trim                     Prop[bool]
	submitUsing              func(ctx *Context, value any) (any, error)
	afterUpdated             func(ctx *Context) error
	live                     Prop[bool]
	liveOnBlur               Prop[bool]
	liveDebounce             Prop[time.Duration]
	partialItself            Prop[bool]
	partialKeys              Prop[[]string]
	maxItemsForProcessing    Prop[int]
	maxItemsForProcessingSet bool
	subject                  subjectSetting
	attribute                string
	relationship             *relationshipSetting
	relationshipBinding      relationshipBinding
	orderColumn              string
	input                    inputHooks
	inspectedSettings        func() map[string]any
	attributeCase            HasAttribute
}

// FieldBase holds what every field has, whatever its type, and the setters
// for it. Each field embeds it with itself as Self, so the setters return the
// field and chain with its own: forms.NewTextInput("title").Label("Title").Email().
// It gives the field the defaults of [Field]'s methods.
type FieldBase[Self any] struct {
	fieldSettings
	hintBase[Self]

	self Self
}

// NewFieldBase returns the base of the field self, whose React component's
// type is kind, such as "rating", for the form value name. Until Label
// sets one, its label comes from the name: `owner_id` is labelled "Owner id".
func NewFieldBase[Self any](self Self, kind, name string) FieldBase[Self] {
	hints := newHintBase(self)

	return FieldBase[Self]{self: self, hintBase: hints, fieldSettings: fieldSettings{hints: hints.hintSettings, kind: kind, name: name, label: fixed(defaultLabel(name)), submitted: fixed(true), validated: fixed(true), database: databaseRules{uniqueIgnoresDefault: fixed(true)}, maxItemsForProcessing: fixed(DefaultMaxItemsForProcessing)}}
}

// Surface registers separately mounted content.
func (f *FieldBase[Self]) Surface(name string, modal Surface) Self {
	f.surfaces.set(name, modal)
	return f.self
}

// WithoutSurface removes a named surface from the field.
func (f *FieldBase[Self]) WithoutSurface(name string) Self {
	f.surfaces.remove(name)
	return f.self
}

// Subject replaces the inherited subject for this field and its item schema.
func (f *FieldBase[Self]) Subject(subject *Subject) Self {
	f.subject = subjectSetting{set: true, value: requireSubject(subject)}

	return f.self
}

// WithoutSubject clears the inherited subject for this field and its item
// schema.
func (f *FieldBase[Self]) WithoutSubject() Self {
	f.subject = subjectSetting{set: true}

	return f.self
}

// Attribute overrides the column inferred from the field's name.
func (f *FieldBase[Self]) Attribute(column string) Self {
	f.attribute = column

	return f.self
}

// Relationship loads and saves an owned collection through the parent model.
// Parent is explicit because the native model APIs require its static type.
// [FieldBase.RelationshipPersistence] customizes it.
func (f *FieldBase[Self]) Relationship[Parent, Related any](name string) Self {
	f.relationship = bindRelationship[Parent, Related](&f.relationshipBinding, name, true)
	f.relationship.orderColumn = f.orderColumn

	return f.self
}

// RelationshipPersistence adds checks or custom persistence to the
// [FieldBase.Relationship], within the form's authorization, before or after
// it's set. Its model must be the relationship's related model.
func (f *FieldBase[Self]) RelationshipPersistence[Related any](persistence *ModelPersistence[Related]) Self {
	f.relationshipBinding.persistence, f.relationshipBinding.hasPersistence = persistence, true
	if f.relationship = f.relationshipBinding.setting(); f.relationship != nil {
		f.relationship.orderColumn = f.orderColumn
	}

	return f.self
}

// Key sets the key that addresses the field on its page, instead of its
// name. Like a [ComponentBase]'s key, it follows the keys of the components
// around it, such as `settings.billing_city`. Two fields with the same state
// path, such as one shown at a time, need different keys.
func (f *FieldBase[Self]) Key(key string) Self {
	f.key = key

	return f.self
}

// ColumnSpan updates the field's span in its parent schema, as
// [ComponentBase.ColumnSpan] does for other components.
func (f *FieldBase[Self]) ColumnSpan[V spanSetting](span V) Self {
	f.placement.span = f.placement.span.add("columnSpan", span)

	return f.self
}

// ColumnSpanFull spans every column by default, retaining larger breakpoints.
func (f *FieldBase[Self]) ColumnSpanFull() Self {
	return f.ColumnSpan(ColumnSpans{"default": {Full: true}})
}

// ColumnStart sets the first grid column, counting from one.
func (f *FieldBase[Self]) ColumnStart[V columnSetting](start V) Self {
	f.placement.start = f.placement.start.add("columnStart", start)

	return f.self
}

// ColumnOrder changes visual order without changing keyboard or reading order.
func (f *FieldBase[Self]) ColumnOrder[V columnSetting](order V) Self {
	f.placement.order = f.placement.order.add("columnOrder", order)

	return f.self
}

// GridContainer makes the field a container for responsive grid queries.
func (f *FieldBase[Self]) GridContainer[V bool | func(*Context) (bool, error)](condition V) Self {
	f.placement.container = NewProp[bool](condition)

	return f.self
}

// Label sets the label shown above the field: a string, a callback
// that works it out from ctx each time the form renders, or an [Expression] that
// the browser follows as the user types, such as
// When(State("is_company").IsTrue(), "Company name", "Full name").
func (f *FieldBase[Self]) Label[V string | func(ctx *Context) (string, error) | Expression[string]](label V) Self {
	f.label = NewProp[string](label)
	f.hasLabel = true

	return f.self
}

// AttributeCase returns the case the field was built from, such as by
// forms.NewTextInputFromAttribute, or nil for a field made with a name.
func (f *FieldBase[Self]) AttributeCase() HasAttribute { return publicAttributeCase(f.attributeCase) }

// fromAttribute copies the label and rules as Label and Rules would, so later
// calls replace the label and add rules.
func (f *fieldSettings) fromAttribute(attributeCase HasAttribute, attribute *Attribute) {
	f.attributeCase = attributeCase
	if attribute.label != nil {
		f.label, f.hasLabel = *attribute.label, true
	}

	for _, setting := range attribute.rules {
		switch applies, fixedCondition := setting.condition.Value(); {
		case !fixedCondition:
			f.rules = append(f.rules, Prop[[]validation.Rule]{using: func(ctx *Context) ([]validation.Rule, error) {
				if applies, err := setting.condition.Resolve(ctx); err != nil || !applies {
					return nil, err
				}

				return setting.rules.Resolve(ctx)
			}})
		case applies:
			f.rules = append(f.rules, setting.rules)
		}
	}
}

func init() {
	fields.DefaultLabel = defaultLabel
	fields.IsLocked = func(field any) bool { return field.(ResolvedField).locked }
	fields.LinksUnavailable = func(ctx context.Context) bool {
		where := whereOf(ctx)
		if where.tree == nil {
			return false
		}
		index := where.tree.indexOf(where.key)

		return index >= 0 && where.tree.entries[index].field != nil && where.tree.entries[index].field.linksUnavailable
	}
	fields.DefaultLabelFrom = func(field any, name string) {
		settings := field.(Field).base()
		if !settings.hasLabel {
			settings.label = fixed(defaultLabel(name))
		}
	}
	fields.FixedItemDefaults = func(field any, fixed bool) {
		field.(Field).base().hasFixedItemDefaults = fixed
	}
	fields.DescribeInputUsing = func(field any, schema func(bool) map[string]any, requiresValue, fills func() bool) {
		field.(Field).base().input = inputHooks{schema: schema, requiresValue: requiresValue, fills: fills}
	}
	fields.InspectSettingsUsing = func(field any, settings func() map[string]any) {
		field.(Field).base().inspectedSettings = settings
	}
	fields.TableHeadings = func(schema any) ([]fields.TableHeading, string) {
		components := schema.(*Schema).children()
		if len(components) == 0 {
			return nil, "an empty schema"
		}
		headings := make([]fields.TableHeading, len(components))
		for index, component := range components {
			field, ok := component.(Field)
			if !ok {
				return nil, fmt.Sprintf("a %q component", component.Node().Type)
			}
			settings := field.base()
			marked := settings.required
			if settings.markedAsRequired != nil {
				marked = *settings.markedAsRequired
			}
			label, fixedLabel := settings.label.Value()
			required, fixedRequired := marked.Value()
			if !fixedLabel || strings.TrimSpace(label) == "" || !fixedRequired {
				return nil, fmt.Sprintf("field %q, whose label or required mark is a callback or expression", settings.name)
			}
			headings[index] = fields.TableHeading{Label: label, Required: required}
		}

		return headings, ""
	}
}

// HasLabelExpression reports whether the browser can change the field's label.
func (f *FieldBase[Self]) HasLabelExpression() bool { return f.label.expr != nil }

// GetLabel resolves the field's label for the current request.
func (f *FieldBase[Self]) GetLabel(ctx *Context) (string, error) { return f.label.Resolve(ctx) }

// HelperText sets the text shown under the field, as Label takes
// it. An empty text shows none.
func (f *FieldBase[Self]) HelperText[V string | func(ctx *Context) (string, error) | Expression[string]](text V) Self {
	f.helperText = NewProp[string](text)

	return f.self
}

// Required sets whether the field needs a value: a bool, a callback, or an
// [Expression], such as State("contact_by").Is("email") on an email field.
func (f *FieldBase[Self]) Required[V bool | func(ctx *Context) (bool, error) | Expression[bool]](required V) Self {
	f.required = NewProp[bool](required)

	return f.self
}

// Disabled sets whether the user can't change the value, as Required takes
// it. The form doesn't submit a disabled field, and a method can't change
// it. ctx.State comes from the browser, so decide from the request, such as
// the user's permissions, when a disabled field protects a value.
func (f *FieldBase[Self]) Disabled[V bool | func(ctx *Context) (bool, error) | Expression[bool]](disabled V) Self {
	f.disabled = NewProp[bool](disabled)

	return f.self
}

// Hidden sets whether the field is hidden, as Required takes it. The form
// doesn't validate or submit a hidden field. A field hidden by an [Expression]
// shows and hides in the browser as the user types, so its props are still
// sent, and it keeps the browser's value. One hidden by a fixed value or a
// callback, which the user can't change, keeps its initial value, its filled
// value or its default, as a disabled field does, for callbacks and
// expressions too.
func (f *FieldBase[Self]) Hidden[V bool | func(ctx *Context) (bool, error) | Expression[bool]](hidden V) Self {
	f.hidden = NewProp[bool](hidden)

	return f.self
}

// Grow controls whether this child fills the available space in a Flex layout.
func (f *FieldBase[Self]) Grow[V bool | func(ctx *Context) (bool, error) | Expression[bool]](condition V) Self {
	f.grow = new(NewProp[bool](condition))

	return f.self
}

// WithoutGrow restores the parent layout's default growth.
func (f *FieldBase[Self]) WithoutGrow() Self {
	f.grow = nil

	return f.self
}

// Visible sets whether the field shows, the opposite of Hidden.
func (f *FieldBase[Self]) Visible[V bool | func(ctx *Context) (bool, error) | Expression[bool]](visible V) Self {
	f.hidden = not(NewProp[bool](visible))

	return f.self
}

// FillUsing transforms a loaded or default value before FilledState converts
// it to the working field value. Its context has an isolated copy of the form's
// state scoped to the field. It doesn't run on browser or hook-written values.
// Calling it again replaces the callback.
func (f *FieldBase[Self]) FillUsing[T any](fillUsing func(ctx *Context, value any) (T, error)) Self {
	f.fillUsing = nil
	if fillUsing != nil {
		f.fillUsing = func(ctx *Context, value any) (any, error) { return fillUsing(ctx, value) }
	}

	return f.self
}

// HasFillUsing reports whether the application transforms the default before browser conversion.
func (f *FieldBase[Self]) HasFillUsing() bool { return f.fillUsing != nil }

// StripCharacters removes each literal string in order before Trim and
// validation, without changing the browser value. A callback may return a
// single string or a list. Calling it again replaces the previous setting.
func (f *FieldBase[Self]) StripCharacters[V string | []string | func(ctx *Context) (string, error) | func(ctx *Context) ([]string, error)](characters V) Self {
	switch characters := any(characters).(type) {
	case string:
		f.stripCharacters = fixed([]string{characters})
	case []string:
		f.stripCharacters = fixed(append([]string{}, characters...))
	case func(*Context) (string, error):
		setting := NewProp[string](characters)
		f.stripCharacters = NewProp[[]string](func(ctx *Context) ([]string, error) {
			text, err := setting.Resolve(ctx)

			return []string{text}, err
		})
	default:
		f.stripCharacters = NewProp[[]string](characters)
	}

	return f.self
}

// WithoutStripCharacters removes a previous StripCharacters setting.
func (f *FieldBase[Self]) WithoutStripCharacters() Self {
	f.stripCharacters = Prop[[]string]{}

	return f.self
}

// Trim removes whitespace around a string before validation and submission:
// a bool or a callback that works it out from ctx when the form submits.
func (f *FieldBase[Self]) Trim[V bool | func(ctx *Context) (bool, error)](trim V) Self {
	f.trim = NewProp[bool](trim)

	return f.self
}

// HasStateCleanup reports whether StripCharacters or Trim is configured,
// without running callbacks while rendering the field.
func (f *FieldBase[Self]) HasStateCleanup() bool {
	return f.stripCharacters.value != nil || f.trim.value || HasCallbacks(f.stripCharacters, f.trim)
}

// CleanState strips characters from text, then trims it, as StripCharacters
// and Trim configure. The form cleans a field's value when it's a string, so a
// field holding a list, such as a tags input, calls it for each string item in
// its SubmittedState.
func (f *FieldBase[Self]) CleanState(ctx *Context, text string) (string, error) {
	return f.cleanState(ctx, text)
}

// SubmitUsing transforms the field's value before the submit
// handler receives it, such as to hash a password. submitUsing receives
// the valid value and can read the raw value with ctx.Get. It also runs when an
// action validates the parent without saving, so avoid side effects.
// Calling it again replaces the callback.
func (f *FieldBase[Self]) SubmitUsing(submitUsing func(ctx *Context, value any) (any, error)) Self {
	f.submitUsing = submitUsing

	return f.self
}

// Submitted sets whether the submit handler receives the field's value, as
// Required takes it, such as false to keep an empty password from replacing
// the current one. A field that isn't submitted still validates, unless
// Validated(false) skips it.
func (f *FieldBase[Self]) Submitted[V bool | func(ctx *Context) (bool, error) | Expression[bool]](submitted V) Self {
	f.submitted = NewProp[bool](submitted)

	return f.self
}

// SubmittedWhenHidden sets whether the field submits while it's hidden, by
// itself or with a component around it, which leaves it out otherwise, as
// Required takes it. Hidden by an [Expression], which the browser may show it
// for, its value comes from the browser, so it's validated; the user can't
// see its error, so keep it valid with hooks. Hidden by a fixed value or a
// callback, by itself or with a component around it, the browser never
// shows it, so it submits its initial value, its filled value or its
// default. Only fields that opt into [Field.ValidatesProtectedState] check
// that value. Inside a field with items, such as a repeater, that opts in,
// every field opts in.
func (f *FieldBase[Self]) SubmittedWhenHidden[V bool | func(ctx *Context) (bool, error) | Expression[bool]](submitted V) Self {
	f.submittedHidden = NewProp[bool](submitted)

	return f.self
}

// SubmittedWhenDisabled sets whether the field submits while it's disabled,
// by itself or with a component around it, which leaves it out otherwise,
// as Required takes it. The user can't change it, so it submits the value
// the server holds for it, its filled value or its default. Derived values
// and fields that opt into [Field.ValidatesProtectedState] are validated. Inside
// a field with items, such as a repeater, that opts in, every field opts in.
func (f *FieldBase[Self]) SubmittedWhenDisabled[V bool | func(ctx *Context) (bool, error) | Expression[bool]](submitted V) Self {
	f.submittedDisabled = NewProp[bool](submitted)

	return f.self
}

// DeriveUsing calculates a disabled field's value on fill and before validation
// when SubmittedWhenDisabled is enabled. The callback reads an isolated copy
// of the form state and may run more than once. Calling it again replaces it.
func (f *FieldBase[Self]) DeriveUsing[T any](deriveUsing func(ctx *Context) (T, error)) Self {
	if deriveUsing == nil {
		panic("filament: use WithoutDeriveUsing to remove the calculation")
	}
	f.deriveUsing = func(ctx *Context) (any, error) { return deriveUsing(ctx) }

	return f.self
}

// WithoutDeriveUsing restores the field's ordinary filled value or default.
func (f *FieldBase[Self]) WithoutDeriveUsing() Self {
	f.deriveUsing = nil

	return f.self
}

// Rules adds Laravel Go validation rules, such as rule.AlphaDash or
// rule.Unique("users", "email"), which the form checks on the server when it
// submits, once the field's built-in checks, such as Required and a text
// input's MaxLength, pass. It takes the rules, or a callback that works them
// out from ctx each time the form submits, such as to require the field only
// while another one has a value. Calling it again adds to the earlier rules.
//
// The rules check the field's value, after its SubmittedState conversion,
// within its container: the repeater item, the component with a state path,
// or the form around it, keyed by the field's name. So
// [validation.Field.Other] reads a sibling by its name, as [Context.Get]
// does. Validation stops at the field's first failing rule, and messages name
// the field as [ResolvedField.ValidationLabel] does. A rule that returns an
// error other than a [validation.Failure] fails the request with it.
//
// The container holds only the values of the form, not Go fields, so rules
// that point at another field of a struct, such as rule.Same(&form.Email),
// can't be used; use a shortcut such as [FieldBase.Same], or compare with
// Other in a rule.Func instead.
func (f *FieldBase[Self]) Rules[V []validation.Rule | func(ctx *Context) ([]validation.Rule, error)](rules V) Self {
	setting := NewProp[[]validation.Rule](rules)
	if fixedRules, ok := any(rules).([]validation.Rule); ok {
		setting = fixed(slices.Clone(fixedRules))
	}
	f.rules = append(f.rules, setting)

	return f.self
}

// Rule adds one rule to the field's [FieldBase.Rules].
func (f *FieldBase[Self]) Rule(fieldRule validation.Rule) Self {
	return f.Rules([]validation.Rule{fieldRule})
}

// ExtraInputAttributes sets HTML attributes for the field's input element,
// such as {"data-kind": "title"}, replacing those set before: a map, or a
// callback that works them out from ctx. The input's own attributes win,
// except class, which joins them, and the browser ignores event handler
// attributes. An empty value adds an attribute without a value.
func (f *FieldBase[Self]) ExtraInputAttributes[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) Self {
	f.extraInput = []Prop[map[string]string]{attributeSetting(attributes)}

	return f.self
}

// MergeExtraInputAttributes adds HTML attributes for the field's input element
// to those set before, as [FieldBase.ExtraInputAttributes] takes them. A later
// class joins an earlier one, and other names replace earlier values.
func (f *FieldBase[Self]) MergeExtraInputAttributes[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) Self {
	f.extraInput = append(f.extraInput, attributeSetting(attributes))

	return f.self
}

// ValidationAttribute sets how validation messages name the field, such as
// "login name", instead of its lowercased label, in Filament's built-in
// messages and those of its [FieldBase.Rules] alike, without changing the
// label shown. It takes a string, a callback that works it out from ctx, or
// an [Expression], which the server works out from the submitted state, such
// as When(State("is_company").IsTrue(), "company name", "full name"). An
// empty one names the field by its label.
func (f *FieldBase[Self]) ValidationAttribute[V string | func(ctx *Context) (string, error) | Expression[string]](attribute V) Self {
	f.attributeName = NewProp[string](attribute)

	return f.self
}

// ValidationMessages replaces the messages of the field's built-in checks and
// rules, by the name of the Laravel rule each mirrors: "required", a text
// input's "string", "max", "email", "url" and "regex", a select's "in", a
// select's or repeater's item-count "min" and "max", "list" for a field with
// items, such as a repeater, whose value isn't a list, and the name of each
// rule, such as "starts_with", "same" or "unique". A custom field names its own with
// [ResolvedField.ValidationMessage]. Each `:attribute` becomes the field's
// name, as [ResolvedField.ValidationLabel] gives it. An empty message, or one
// of only whitespace, keeps the built-in one. It takes the messages, a
// callback that works them out from ctx, or an [Expression], which the server
// works out from the submitted state. Calling it again replaces them.
//
// A rule given its own message keeps it, such as
// rule.Message(rule.AlphaDash, "Use letters, numbers, dashes or underscores.").
func (f *FieldBase[Self]) ValidationMessages[V map[string]string | func(ctx *Context) (map[string]string, error) | Expression[map[string]string]](messages V) Self {
	f.messages = NewProp[map[string]string](messages)
	if fixedMessages, ok := any(messages).(map[string]string); ok {
		f.messages = fixed(maps.Clone(fixedMessages))
	}

	return f.self
}

// ShowAllValidationMessages sets whether the field shows the message of each
// of its [FieldBase.Rules] that fails, instead of only the first, as Required
// takes it. Its built-in checks, such as Required, run first, and when one
// fails, its message is the only one.
func (f *FieldBase[Self]) ShowAllValidationMessages[V bool | func(ctx *Context) (bool, error) | Expression[bool]](show V) Self {
	f.showAllMessages = NewProp[bool](show)

	return f.self
}

// AllowHtmlValidationMessages sets whether the field's validation messages
// render as HTML, as Required takes it. The browser sanitizes the HTML, but
// never put the user's input in a message that renders as HTML.
func (f *FieldBase[Self]) AllowHtmlValidationMessages[V bool | func(ctx *Context) (bool, error) | Expression[bool]](allow V) Self {
	f.allowHtmlMessages = NewProp[bool](allow)

	return f.self
}

// Validated sets whether a field that Submitted leaves out of the submission,
// by itself or with a field around it, such as a repeater, is validated, as
// Required takes it. It is by default, so a confirmation field can check its
// value. False skips its built-in checks and its [FieldBase.Rules], and those
// of the fields inside it. A submitted field is always validated, and one
// hidden or disabled without opting in to submitting never is.
func (f *FieldBase[Self]) Validated[V bool | func(ctx *Context) (bool, error) | Expression[bool]](validated V) Self {
	f.validated = NewProp[bool](validated)

	return f.self
}

// AfterStateUpdated runs hook on the server after the user changes the
// field, such as to fill a slug from a title: at once when the field is Live,
// otherwise when a live field sends its change or in the same request as the
// submit, before validation. Hooks of several changed fields run in the
// order of their last change, and a change the user undid before it was sent
// runs none. It reads and sets the form's state in ctx.State by state path,
// such as ctx.State.Set("slug", slug), and the field's value before the
// change in ctx.Old. The browser receives the enabled fields whose values
// changed, sets each one the user hasn't changed again while the hook ran,
// and renders the form again.
//
// The browser decides which changes it sends, so a hook may run again with
// the same values: keep it to reading and setting values, and leave side
// effects, such as sending email, to the submit. ctx.State comes from the
// browser without validation, so authorize the user with ctx before querying
// with it.
//
// Calling it again adds a hook that runs after the earlier ones. It panics for
// a nil hook.
func (f *FieldBase[Self]) AfterStateUpdated(hook func(ctx *Context) error) Self {
	f.afterUpdated = chainHooks(f.afterUpdated, hook)

	return f.self
}

// ClearAfterStateUpdatedHooks removes all hooks added to this field with AfterStateUpdated.
func (f *FieldBase[Self]) ClearAfterStateUpdatedHooks() Self {
	f.afterUpdated = nil

	return f.self
}

// Live sends the field's changes to the server at once, through its form's
// afterStateUpdated method, runs its AfterStateUpdated hook and those of
// other changed fields, and renders the form again, so every setting whose
// callback reads the form's state, such as a Label callback or a
// select's Options callback, follows it. Settings given an [Expression] follow
// it in the browser without it.
//
// It takes true, which sends text once the user stops typing for 300
// milliseconds and chosen values at once, false for a field that isn't live,
// or a callback that works it out from ctx each time the form renders. It
// resets [FieldBase.LiveOnBlur] and [FieldBase.LiveDebounce], and replaces an
// earlier callback without running it.
func (f *FieldBase[Self]) Live[V bool | func(ctx *Context) (bool, error)](condition V) Self {
	f.live = NewProp[bool](condition)
	f.liveOnBlur = Prop[bool]{}
	f.liveDebounce = Prop[time.Duration]{}

	return f.self
}

// LiveOnBlur sets whether the [FieldBase.Live] field sends its text when the
// user leaves it instead of as they type: a bool, or a callback that works it
// out from ctx. A field that isn't live becomes live. A select sends its
// change when the user chooses a value either way.
func (f *FieldBase[Self]) LiveOnBlur[V bool | func(ctx *Context) (bool, error)](condition V) Self {
	f.liveOnBlur = NewProp[bool](condition)
	f.makeLive()

	return f.self
}

// LiveDebounce sets how long the [FieldBase.Live] field waits after the user
// stops typing before it sends its changes, which also delays chosen values:
// a duration, or a callback that works it out from ctx. Zero uses the field's
// default, other delays must be at least a millisecond, and a field that isn't
// live becomes live. Text sends on blur without waiting when
// [FieldBase.LiveOnBlur] is set too.
func (f *FieldBase[Self]) LiveDebounce[V time.Duration | func(ctx *Context) (time.Duration, error)](debounce V) Self {
	f.liveDebounce = NewProp[time.Duration](debounce)
	f.makeLive()

	return f.self
}

// makeLive makes a field that isn't live live, keeping a callback that Live set.
func (f *FieldBase[Self]) makeLive() {
	if live, isFixed := f.live.Value(); isFixed && !live {
		f.live = fixed(true)
	}
}

// PartiallyRenderAfterStateUpdated sets whether only this field renders again when its
// change reaches the server, instead of the whole form, such as when only its
// own settings read its value: a bool, or a callback or an [Expression] that works
// it out after the fields' hooks ran. The form renders only the keys that
// every field changed in the request asks for, or all of it when one of them
// doesn't render partially. It combines with
// PartiallyRenderComponentsAfterStateUpdated.
func (f *FieldBase[Self]) PartiallyRenderAfterStateUpdated[V bool | func(ctx *Context) (bool, error) | Expression[bool]](condition V) Self {
	f.partialItself = NewProp[bool](condition)

	return f.self
}

// PartiallyRenderComponentsAfterStateUpdated renders only the components with
// these keys again when the field's change reaches the server, instead of the
// whole form, as with PartiallyRenderAfterStateUpdated. Keys are relative to the components around the field, as
// its own key is, such as "city" for a sibling, or "address.city" for a field
// inside a sibling section with Key("address"). Each leading `../` leaves
// one keyed component, such as a repeater item.
//
// It takes the keys, or a callback or an [Expression] that works them out after the
// fields' hooks ran. No keys render the whole form. The startup check can't
// check keys that a callback or an Expression returns, so one that isn't a
// component in the form renders the whole form.
func (f *FieldBase[Self]) PartiallyRenderComponentsAfterStateUpdated[V []string | func(ctx *Context) ([]string, error) | Expression[[]string]](keys V) Self {
	f.partialKeys = NewProp[[]string](keys)
	if fixedKeys, ok := any(keys).([]string); ok {
		f.partialKeys = fixed(slices.Clone(fixedKeys))
	}

	return f.self
}

// Methods returns the methods the field's React component calls, by name,
// made with [NewMethod] or [NewWriteMethod], such as a select's search. None
// by default.
func (f *FieldBase[Self]) Methods() map[string]Method { return nil }

// Node returns the field's type. Its page renders its props with Props.
func (f *FieldBase[Self]) Node() Node {
	return Node{Type: f.kind}
}

// Default sets the value the field starts with when the form has none: a
// fixed value, a func(ctx *Context) (any, error), or an [Expression] the
// server evaluates. The form converts it with FilledState, as it does a
// filled value, instead of using DefaultState. A custom field with items
// doesn't support it yet; a repeater has its own Default.
func (f *FieldBase[Self]) Default(value any) Self {
	switch value := value.(type) {
	case func(*Context) (any, error):
		f.fieldDefault = Prop[any]{using: value}
	case anyExpression:
		f.fieldDefault = Prop[any]{expr: value.binding()}
	default:
		f.fieldDefault = fixed(value)
	}
	f.hasDefault = true

	return f.self
}

// DefaultState returns nil, the value a field starts with by default.
func (f *FieldBase[Self]) DefaultState(*Context) (any, error) { return nil, nil }

// FilledState uses the field's usual browser conversion unless storage and edits differ.
func (f *FieldBase[Self]) FilledState(ctx *Context, value any) (any, error) {
	return any(f.self).(Field).BrowserState(ctx, value)
}

// BrowserState returns value unchanged, as fields do by default.
func (f *FieldBase[Self]) BrowserState(_ *Context, value any) (any, error) { return value, nil }

// BrowserStateFormat returns an empty string for the default format.
func (f *FieldBase[Self]) BrowserStateFormat() string { return "" }

// ValidateBrowserState accepts all browser values by default.
func (f *FieldBase[Self]) ValidateBrowserState(context.Context, string, any) error { return nil }

// SubmittedState returns value unchanged, as fields do by default.
func (f *FieldBase[Self]) SubmittedState(_ *Context, value any) (any, error) { return value, nil }

// SubmitValue leaves the validated value unchanged.
func (f *FieldBase[Self]) SubmitValue(_ *Context, value any) (any, error) { return value, nil }

// ValidateState requires a value that isn't blank when the field is
// required, as fields do by default.
func (f *FieldBase[Self]) ValidateState(_ *Context, value any, field ResolvedField) (string, error) {
	return field.RequiredError(value), nil
}

// NestedRecursiveValidationRules returns no rules: by default a field's
// value has no items to check.
func (f *FieldBase[Self]) NestedRecursiveValidationRules(*Context) ([]validation.Rule, error) {
	return nil, nil
}

// IsNumeric returns false: by default a field's rules compare its size.
func (f *FieldBase[Self]) IsNumeric(*Context) (bool, error) { return false, nil }

// IsLive resolves the configured Live condition.
func (f *FieldBase[Self]) IsLive(ctx *Context) (bool, error) { return f.live.Resolve(ctx) }

// ValidatesProtectedState skips validation of restored server values by default.
func (f *FieldBase[Self]) ValidatesProtectedState() bool { return false }

// Validate reports a [FieldBase.RelationshipPersistence] that doesn't fit its
// [FieldBase.Relationship].
func (f *FieldBase[Self]) Validate() error { return f.relationshipBinding.validate() }

// ItemSchema returns nil: by default a field holds one value, not items.
func (f *FieldBase[Self]) ItemSchema() *Prop[*Schema] { return nil }

// SimpleItem returns "": by default a field's items are maps of their values.
func (f *FieldBase[Self]) SimpleItem() string { return "" }

// ItemType selects the default collection item renderer.
func (f *FieldBase[Self]) ItemType() string { return "collection-item" }

// ShouldRenderWithItem allows partial renders of individual items by default.
func (f *FieldBase[Self]) ShouldRenderWithItem() bool { return false }

// FilledItems returns value unchanged, as fields do by default.
func (f *FieldBase[Self]) FilledItems(value any) (any, error) { return value, nil }

// CallbackState returns value unchanged, as fields do by default.
func (f *FieldBase[Self]) CallbackState(value any) any { return value }

// MapItem returns no names, as fields submit a list of their items by default.
func (f *FieldBase[Self]) MapItem() (key, value string) { return "", "" }

// ShouldSubmitItem submits every item by default.
func (f *FieldBase[Self]) ShouldSubmitItem(map[string]any) bool { return true }

// ItemProps returns no props for a field's items, as fields do by default.
func (f *FieldBase[Self]) ItemProps(*Context) (map[string]any, error) { return nil, nil }

// DependsOnSiblingItems lets the browser keep existing items by default.
func (f *FieldBase[Self]) DependsOnSiblingItems() bool { return false }

// CheckDefaultItems checks the field and remaining form limits before
// DefaultState allocates items. Outside a form only the field limit applies.
func (f *FieldBase[Self]) CheckDefaultItems(ctx *Context, count int) error {
	if count < 0 {
		return fmt.Errorf("filament: the field %q needs a non-negative DefaultItems count", f.name)
	}
	if check := ctx.where.checkDefaultItems; check != nil {
		return check(count)
	}
	limit, err := f.maxItemsForProcessing.resolve(ctx, nil)
	if err != nil {
		return err
	}
	if count > limit {
		return fmt.Errorf("filament: the field %q holds %d items, more than its MaxItemsForProcessing of %d", f.name, count, limit)
	}

	return nil
}

// LocalDefaultItemCount returns 0 and true: a new surrounding item starts
// with no items by default.
func (f *FieldBase[Self]) LocalDefaultItemCount() (int, bool) { return 0, true }

// ItemDataPath places fields directly in the item by default.
func (f *FieldBase[Self]) ItemDataPath() string { return "" }

// ItemIdentity returns no selector by default, leaving item values data-only.
func (f *FieldBase[Self]) ItemIdentity() string {
	if f.relationship != nil {
		return "_record"
	}

	return ""
}

// MaxItemsForProcessing sets the most items a field with an ItemSchema, such as a
// repeater, holds, [DefaultMaxItemsForProcessing] until it's set: an int, or a callback
// that works it out from ctx each time it's needed. The callback gets the
// request but no form state, since the limit applies while the browser's
// values are read. The user can't add or duplicate items past it, and a
// request with more fails with a 422, since the browser decides how many it
// sends and each item's components resolve for every request. Keep it as
// low as the form needs. The panel's startup check reports it on a field
// without items.
func (f *FieldBase[Self]) MaxItemsForProcessing[V int | func(ctx *Context) (int, error)](count V) Self {
	f.maxItemsForProcessing = NewProp[int](count)
	f.maxItemsForProcessingSet = true

	return f.self
}

func (f *FieldBase[Self]) base() *fieldSettings { return &f.fieldSettings }

// inputHooks describe a built-in field's input from its fixed settings. A nil
// hook describes nothing, requires nothing beyond Required, or fills only
// with [FieldBase.Default].
type inputHooks struct {
	schema        func(required bool) map[string]any
	requiresValue func() bool
	fills         func() bool
}

// inputDescription is how the API describes a field's input. A required field
// must be present; a nullable one accepts null because it doesn't reject a
// missing value.
type inputDescription struct {
	schema             map[string]any
	required, nullable bool
}

// describeInput describes the value an API or agent sends for the field from
// its fixed settings, so a setting from a callback or expression leaves the
// value unrestricted. It returns false when the API ignores the field's value.
// A field that rejects a missing value is required unless a default fills it,
// and never accepts null.
func (f *fieldSettings) describeInput() (inputDescription, bool) {
	submitted, submittedFixed := f.submitted.Value()
	hidden, hiddenFixed := f.hidden.Value()
	disabled, disabledFixed := f.disabled.Value()
	if (submittedFixed && !submitted) ||
		(hiddenFixed && hidden && isFixed(f.submittedHidden, false)) ||
		(disabledFixed && disabled && isFixed(f.submittedDisabled, false)) {
		return inputDescription{}, false
	}

	rejectsMissing := isFixed(f.submitted, true) && isFixed(f.hidden, false) && isFixed(f.disabled, false) &&
		(isFixed(f.required, true) || (f.input.requiresValue != nil && f.input.requiresValue()))
	schema := map[string]any{}
	if f.input.schema != nil {
		schema = f.input.schema(rejectsMissing)
	}

	return inputDescription{schema: schema, required: rejectsMissing && !f.fillsMissing(), nullable: !rejectsMissing}, true
}

// fillsMissing reports whether a fill callback or a default that isn't blank,
// or that a callback or expression supplies, fills a missing value.
func (f *fieldSettings) fillsMissing() bool {
	if f.fillUsing != nil {
		return true
	}
	if f.input.fills != nil {
		return f.input.fills()
	}
	value, fixed := f.fieldDefault.Value()

	return f.hasDefault && (!fixed || fields.Fills(value))
}

func isFixed(setting Prop[bool], want bool) bool {
	value, fixed := setting.Value()

	return fixed && value == want
}

func (f *fieldSettings) fieldKey() string { return cmp.Or(f.key, f.name) }

func (f *fieldSettings) isDisabled(ctx context.Context, state *FormState) (bool, error) {
	if whereOf(ctx).disabled {
		return true, nil
	}

	return f.disabled.resolve(ctx, state)
}

func (f *fieldSettings) isHidden(ctx context.Context, state *FormState) (bool, error) {
	if whereOf(ctx).hidden {
		return true, nil
	}

	return f.ownHidden(ctx, state)
}

func (f *fieldSettings) ownHidden(ctx context.Context, state *FormState) (bool, error) {
	// Visibility determines which fields a state preview can read. Match the
	// initial tree walk even when rendering or submitting a resolved field.
	if f.hidden.using != nil {
		here := newContext(ctx, state)
		here.where.tree = nil

		return f.hidden.using(here)
	}

	return f.hidden.resolve(ctx, state)
}

func (f *fieldSettings) maySubmitWhenHidden() bool {
	submit, fixed := f.submittedHidden.Value()

	return !fixed || submit
}

func (f *fieldSettings) normalizeState(ctx *Context, value any) (any, error) {
	text, ok := value.(string)
	if !ok {
		return value, nil
	}

	return f.cleanState(ctx, text)
}

func (f *fieldSettings) cleanState(ctx *Context, text string) (string, error) {
	characters, err := f.stripCharacters.Resolve(ctx)
	if err != nil {
		return "", err
	}
	for _, literal := range characters {
		text = strings.ReplaceAll(text, literal, "")
	}

	trim, err := f.trim.Resolve(ctx)
	if err != nil {
		return "", err
	}
	if trim {
		text = strings.TrimSpace(text)
	}

	return text, nil
}

func (f *fieldSettings) applySubmitUsing(ctx *Context, value any) (any, error) {
	if f.submitUsing == nil {
		return value, nil
	}

	return f.submitUsing(ctx, value)
}

func (f *fieldSettings) resolve(ctx context.Context, state *FormState) (ResolvedField, error) {
	var err error

	where := whereOf(ctx)
	resolved := ResolvedField{ctx: ctx, path: cmp.Or(where.path, f.name)}

	if resolved.label, err = f.label.resolve(ctx, state); err != nil {
		return resolved, err
	}

	if resolved.helperText, err = f.helperText.resolve(ctx, state); err != nil {
		return resolved, err
	}

	if resolved.required, err = f.required.resolve(ctx, state); err != nil {
		return resolved, err
	}

	if resolved.viewDenied, resolved.updateDenied, err = f.attributeAccess(ctx); err != nil {
		return resolved, err
	}

	if resolved.disabled, err = f.isDisabled(ctx, state); err != nil {
		return resolved, err
	}

	resolved.hidden, err = f.isHidden(ctx, state)
	resolved.hidden = resolved.hidden || resolved.viewDenied
	resolved.disabled = resolved.disabled || resolved.updateDenied

	return resolved, err
}

// attributeAccess reports whether the field's attribute refuses viewing, and
// whether it refuses changing, the value of the record ctx is for.
func (f *fieldSettings) attributeAccess(ctx context.Context) (viewDenied, updateDenied bool, err error) {
	if f.attributeCase == nil {
		return false, false, nil
	}
	view, err := componentAttributeDenial(ctx, f.attributeCase, false)
	if err != nil {
		return false, false, err
	}
	update, err := componentAttributeDenial(ctx, f.attributeCase, true)

	return view != nil, update != nil, err
}

// partiallyRendered returns the keys, relative to the components around the
// field, of the components that a live field renders again after a change,
// for the state in ctx, or nil for the whole form.
func (f *fieldSettings) partiallyRendered(ctx *Context) ([]string, error) {
	keys, err := f.partialKeys.resolve(ctx, ctx.State)
	if err != nil {
		return nil, err
	}

	itself, err := f.partialItself.resolve(ctx, ctx.State)
	if err != nil {
		return nil, err
	}

	if !itself && len(keys) == 0 {
		return nil, nil
	}

	keys = slices.Clone(keys)
	if itself && !slices.Contains(keys, f.fieldKey()) {
		keys = slices.Insert(keys, 0, f.fieldKey())
	}

	return keys, nil
}

// formField is how a form uses a [Field]: through its methods, and the
// settings every field shares.
type formField struct {
	Field
	*fieldSettings
	itemSchema       *Prop[*Schema]
	itemsResolved    bool
	linkedKeys       []any
	linksUnavailable bool
}

func (f *formField) ItemSchema() *Prop[*Schema] {
	if f.itemsResolved {
		return f.itemSchema
	}

	return f.Field.ItemSchema()
}

func (f *formField) ItemIdentity() string {
	if f.relationship != nil {
		return "_record"
	}

	return f.Field.ItemIdentity()
}

// toBrowser converts a filled value to the type the frontend sends, for the
// field's place in ctx and state. A field with items gets the skeleton of
// their keys, which their fields fill.
func (f *formField) toBrowser(ctx context.Context, state *FormState, value any) (any, error) {
	if f.linksUnavailable {
		return nil, nil
	}
	if value == nil && f.linkedKeys != nil && state.Get(whereOf(ctx).path) == nil {
		var err error
		value, err = normalize(f.linkedKeys)
		if err != nil {
			return nil, err
		}
	}
	if f.ItemSchema() != nil {
		return f.itemSkeleton(value), nil
	}

	return f.BrowserState(newContext(ctx, state), cloneValue(value))
}

func (f *formField) itemSkeleton(value any) Items {
	items, _ := browserItems(value).(Items)
	if path := f.ItemDataPath(); path != "" {
		segments := strings.Split(path, ".")
		for index := range items {
			items[index].Values = setIn(items[index].Values, segments, map[string]any{}).(map[string]any)
		}
	}
	identity := f.ItemIdentity()
	if source, ok := value.(Items); ok && identity != "" {
		selectors := source.selectors(identity)
		for index := range items {
			items[index].Values[identity] = cloneValue(selectors[items[index].Key])
		}
	}

	return items
}

// defaultValue fills the default, including values introduced after initial filling.
func (f *formField) defaultValue(ctx context.Context, state *FormState) (any, error) {
	value, err := f.defaultState(f.Field, newContext(ctx, state))
	if err != nil {
		return nil, err
	}
	if f.ItemSchema() != nil && value == nil {
		value = []any{}
	}

	return f.fillValue(ctx, state, value)
}

// defaultState returns Default's value, if set, or else field's DefaultState.
func (f *fieldSettings) defaultState(field Field, ctx *Context) (any, error) {
	if f.hasDefault {
		return f.fieldDefault.resolve(ctx, ctx.State)
	}

	return field.DefaultState(ctx)
}

func (f *formField) fillValue(ctx context.Context, state *FormState, value any) (any, error) {
	if f.fillUsing != nil {
		var err error
		value, err = f.fillUsing(newContext(ctx, state), cloneValue(value))
		if err != nil {
			return nil, err
		}
	}
	// An empty list would clear the links if the selection becomes editable again.
	if f.linksUnavailable {
		return nil, nil
	}

	var err error
	value, err = normalize(value)
	if err != nil {
		return nil, err
	}

	if f.ItemSchema() == nil {
		return f.FilledState(newContext(ctx, state), cloneValue(value))
	}

	if _, isItems := value.(Items); !isItems {
		value, err = f.FilledItems(value)
		if err != nil {
			return nil, err
		}
		value = keyedItems(value, f.SimpleItem())
	}
	if path := f.ItemDataPath(); path != "" {
		for _, item := range value.(Items) {
			data, present := getPath(item.Values, path)
			if _, object := data.(map[string]any); present && !object {
				return nil, fmt.Errorf("filament: item data at %q must be an object", join(item.Key, path))
			}
		}
	}

	return value, nil
}

// toSubmitted returns the cleaned value additional validation rules receive.
func (f *formField) toSubmitted(ctx context.Context, state *FormState, value any) (any, error) {
	if f.ItemSchema() != nil {
		return value, nil
	}

	return f.SubmittedState(newContext(ctx, state), value)
}

// flat returns the value the browser holds for the field: a field with
// items holds its item keys in order.
func (f *formField) flat(value any) any {
	if f.ItemSchema() == nil {
		return value
	}

	keys := []any{}
	for _, key := range itemKeys(value) {
		keys = append(keys, key)
	}

	return keys
}

// validate returns the validation message for value, or "" when it's valid.
// A field with items needs them keyed, which the form does with whatever the
// browser sends.
func (f *formField) validate(ctx context.Context, value any, state *FormState, resolved ResolvedField) (string, error) {
	if f.ItemSchema() != nil {
		if _, ok := value.(Items); !ok {
			return resolved.ValidationMessage("list", localization.Get(ctx, "The :attribute field must be a list.")), nil
		}
	}

	here := newContext(ctx, state)
	here.where.validatingHidden = resolved.hidden

	return f.ValidateState(here, value, resolved)
}

// chainHooks returns a hook that runs first and then next, or nil when next
// is nil, which removes the earlier hooks.
func chainHooks(first, next func(ctx *Context) error) func(ctx *Context) error {
	if next == nil {
		panic("filament: AfterStateUpdated takes a hook, not nil")
	}

	if first == nil {
		return next
	}

	return func(ctx *Context) error {
		if err := first(ctx); err != nil {
			return err
		}

		return next(ctx)
	}
}
