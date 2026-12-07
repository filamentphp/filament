package filament

import (
	"cmp"
	"context"
	"encoding/json"
	"fmt"
	"maps"
	"slices"
	"strconv"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"
)

// Field is a component whose value its form holds, validates and submits.
// Filament's own fields implement it, and so does a custom field, by
// embedding [FieldBase], which gives it every field's setters (Label,
// Required, Live, AfterStateUpdated, ...) and defaults for the rest:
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
//	// The form resolves the Prop, and the browser follows its Expr.
//	func (r *Rating) Props(*filament.Context, filament.ResolvedField) (any, error) {
//		return map[string]any{"stars": r.stars}, nil
//	}
//
// The form handles what the shared setters set: hiding, disabling, hooks,
// live updates and partial renders. Its React component, registered under
// the type given to [NewFieldBase], receives the props every field has
// (name, label, helperText, required, disabled, runsHooks and live)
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
	// field is hidden, unless an [Expr] hides it.
	Props(ctx *Context, field ResolvedField) (any, error)
	// DefaultState returns the value the field starts with when the form
	// fills none. nil by default.
	DefaultState(ctx *Context) (any, error)
	// BrowserState converts a value the form filled, decoded with
	// `json.Number` for numbers, or a hook's old value, to the type the
	// field's React component sends back. Unchanged by default.
	BrowserState(ctx *Context, value any) (any, error)
	// SubmittedState converts the valid value to the one the submit handler
	// receives, before SubmittedStateUsing. Unchanged by default.
	SubmittedState(ctx *Context, value any) (any, error)
	// ValidateState returns the validation message for value, which comes
	// from the browser, or "" when it's valid. By default, a required field
	// needs a value that isn't blank, as [ResolvedField.RequiredError] says.
	ValidateState(ctx *Context, value any, field ResolvedField) (string, error)
	// Problems returns what's wrong with the field's setup, each as a
	// sentence about it, which the panel's startup check reports. None by
	// default.
	Problems() []string
	// ItemSchema returns the components inside each of the field's items,
	// for a field whose value is a list of items, such as a [Repeater], or
	// nil, as by default. The form then holds its value as [Items], fills
	// them from a list or a map, sends the browser the item keys in order at
	// the field's state path and each item's values under
	// `<state path>.<item key>`, renders a `repeater-item` node for each, and
	// submits them as a list; BrowserState, DefaultState and SubmittedState
	// aren't called.
	ItemSchema() []Component

	base() *fieldSettings
}

// DefaultMaxItems is the most items a field with items holds from a request,
// unless [FieldBase.MaxItems] sets another.
const DefaultMaxItems = 100

// prop is a setting of a component: a fixed value, a callback that works it
// out from the [Context], or an [Expr] that both the server and the browser
// work out from the form's state.
type prop[T any] struct {
	value T
	using func(ctx *Context) (T, error)
	expr  *exprNode
}

// Prop is a setting of a custom field or component, made with [NewProp], so
// its setters take a fixed value, a callback or an [Expr] as Filament's own
// do. Put it in the map that a field's Props or a component's Render
// returns, and the form sends its value, and an Expr for the browser to
// follow, as the prop of that name.
type Prop[T any] struct{ prop prop[T] }

// NewProp returns the setting value: a T, a func(*Context) (T, error), or an
// [Expr][T]. A setter checks which it takes with a type constraint:
//
//	func (r *Rating) Stars[V int | func(*filament.Context) (int, error) | filament.Expr[int]](stars V) *Rating {
//		r.stars = filament.NewProp[int](stars)
//
//		return r
//	}
//
// It panics for any other value.
func NewProp[T any](value any) Prop[T] { return Prop[T]{setting[T](value)} }

// Value returns the fixed value, and whether the setting has one rather than
// a callback or an Expr, such as for a field's Problems, which run without a
// request.
func (p Prop[T]) Value() (T, bool) { return p.prop.value, p.prop.using == nil && p.prop.expr == nil }

// Resolve returns the setting for the request and the form's state in
// ctx. A callback gets its own copy of the values.
func (p Prop[T]) Resolve(ctx *Context) (T, error) {
	return p.prop.resolve(ctx, ctx.State)
}

func (p Prop[T]) resolveProp(ctx *Context) (any, *exprNode, error) { return p.prop.resolveProp(ctx) }

func fixed[T any](value T) prop[T] { return prop[T]{value: value} }

func using[T any](callback func(ctx *Context) (T, error)) prop[T] {
	return prop[T]{using: callback}
}

// setting returns value as a setting of T, as [NewProp] takes it.
func setting[T any](value any) prop[T] {
	switch value := value.(type) {
	case T:
		return fixed(value)
	case func(ctx *Context) (T, error):
		return using(value)
	case Expr[T]:
		return prop[T]{expr: value.node}
	}

	var zero T

	panic(fmt.Sprintf("filament: a %T setting takes a %T, a func(*filament.Context) (%T, error) or a filament.Expr[%T], not a %T", zero, zero, zero, zero, value))
}

// not returns the opposite setting, for Visible.
func not(setting prop[bool]) prop[bool] {
	switch {
	case setting.expr != nil:
		return prop[bool]{expr: Expr[bool]{setting.expr}.Not().node}
	case setting.using != nil:
		return using(func(ctx *Context) (bool, error) {
			shown, err := setting.using(ctx)

			return !shown, err
		})
	}

	return fixed(!setting.value)
}

// resolve returns the value for state. A callback gets its own copy of it.
func (p prop[T]) resolve(ctx context.Context, state FormState) (T, error) {
	switch {
	case p.using != nil:
		return p.using(newContext(ctx, state))
	case p.expr != nil:
		return result[T](p.expr.evaluate(at(ctx, whereOf(ctx), state)))
	}

	return p.value, nil
}

// dynamic reports whether the setting depends on the request or the form's
// state, rather than being fixed.
func (p prop[T]) dynamic() bool { return p.using != nil || p.expr != nil }

// exprAt returns the setting's Expr with absolute state paths, for a
// component in the container with the state path levels container, or nil.
func (p prop[T]) exprAt(container []string) *exprNode {
	if p.expr == nil {
		return nil
	}

	return p.expr.absolute(container)
}

// MapProp returns setting as a prop whose value mapValue converts, such as
// an empty text to nil, to put in the map of props a field's Props or a
// component's Render returns. The browser receives an [Expr]'s result
// without mapValue, so keep to conversions its React component makes
// itself, such as reading an empty text as none, and change the setting
// itself for others, as [OrIfBlank] does.
func MapProp[T any](setting Prop[T], mapValue func(T) any) any {
	return mappedProp[T]{setting.prop, mapValue}
}

// ResolvedProp returns value, which a field or component already worked out
// from setting, such as a select's options, to put in the map of props its
// Props or Render returns, so the browser follows setting's [Expr].
func ResolvedProp[T any](value any, setting Prop[T]) any {
	return resolvedSetting{value, setting.prop.exprAt}
}

// OrIfBlank returns setting with fallback when its text is blank (empty or
// only whitespace), on the server and in the browser alike, such as a
// repeater's add label that falls back to one made from the field's label.
func OrIfBlank(setting Prop[string], fallback string) Prop[string] {
	or := func(text string) string {
		if strings.TrimSpace(text) == "" {
			return fallback
		}

		return text
	}

	switch inner := setting.prop; {
	case inner.expr != nil:
		return Prop[string]{prop[string]{expr: &exprNode{op: "if", args: []*exprNode{
			{op: "filled", args: []*exprNode{inner.expr}}, inner.expr, literal(fallback),
		}}}}
	case inner.using != nil:
		return Prop[string]{using(func(ctx *Context) (string, error) {
			text, err := inner.using(ctx)

			return or(text), err
		})}
	}

	return Prop[string]{fixed(or(setting.prop.value))}
}

type mappedProp[T any] struct {
	prop     prop[T]
	mapValue func(T) any
}

func (m mappedProp[T]) resolveProp(ctx *Context) (any, *exprNode, error) {
	value, err := m.prop.resolve(ctx, ctx.State)

	return m.mapValue(value), m.prop.exprAt(ctx.where.container), err
}

// resolveProp returns the value for the state in ctx, and the Expr that the
// browser follows, with absolute state paths, or nil.
func (p prop[T]) resolveProp(ctx *Context) (any, *exprNode, error) {
	value, err := p.resolve(ctx, ctx.State)

	return value, p.exprAt(ctx.where.container), err
}

// resolvedSetting is a prop whose value a component already worked out, with
// the Expr the browser follows, if any, for the component's container.
type resolvedSetting struct {
	value  any
	exprAt func(container []string) *exprNode
}

func (r resolvedSetting) resolveProp(ctx *Context) (any, *exprNode, error) {
	return r.value, r.exprAt(ctx.where.container), nil
}

// propSetting is a [Prop] or a prop in the props a component returns, which
// the form resolves.
type propSetting interface {
	resolveProp(ctx *Context) (any, *exprNode, error)
}

// resolveProps returns a copy of props with each setting replaced by its
// value for the state in ctx, leaving props as the component keeps it, and
// the Exprs of those the browser follows, by prop name.
func resolveProps(ctx *Context, props map[string]any) (map[string]any, map[string]*exprNode, error) {
	var exprs map[string]*exprNode

	props = maps.Clone(props)

	for name, value := range props {
		setting, ok := value.(propSetting)
		if !ok {
			continue
		}

		resolved, expr, err := setting.resolveProp(ctx)
		if err != nil {
			return nil, nil, err
		}

		props[name] = resolved

		if expr != nil {
			if exprs == nil {
				exprs = map[string]*exprNode{}
			}

			exprs[name] = expr
		}
	}

	return props, exprs, nil
}

// Live is how a live field sends its changes, which Live takes:
// as the user types, debounced by the field, as Live does; when the user
// leaves the field, with OnBlur, as LiveOnBlur does; or once the user stops
// typing for Debounce, as LiveDebounce does. The two combine, and a zero
// Debounce leaves it to the field.
type Live struct {
	OnBlur   bool
	Debounce time.Duration
}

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
	path       string
	hooks      bool
	label      string
	helperText string
	required   bool
	disabled   bool
	hidden     bool
}

// StatePath returns the field's state path in its form, such as
// `address.city`, which the browser holds its value at.
func (r ResolvedField) StatePath() string { return r.path }

// Label returns the field's label.
func (r ResolvedField) Label() string { return r.label }

// IsRequired reports whether the field needs a value.
func (r ResolvedField) IsRequired() bool { return r.required }

// IsDisabled reports whether the user can't change the field.
func (r ResolvedField) IsDisabled() bool { return r.disabled }

// ValidationLabel returns how validation messages name the field: its label with
// the first letter lowercased, as in "The site name field is required."
func (r ResolvedField) ValidationLabel() string { return validationLabel(r.label) }

// RequiredError returns "The … field is required." when the field is
// required and value is blank: nil, a text of only whitespace, or an empty
// list or map, as Laravel's `required` rule says, and "" otherwise.
func (r ResolvedField) RequiredError(value any) string {
	if items, ok := value.(Items); ok {
		value = jsonValue(items)
	}

	if !r.required || !blank(value) {
		return ""
	}

	return fmt.Sprintf("The %s field is required.", r.ValidationLabel())
}

// fieldSettings is what every field has, whatever its type, which
// [FieldBase]'s setters set.
type fieldSettings struct {
	kind              string
	name              string
	key               string
	label             prop[string]
	helperText        prop[string]
	required          prop[bool]
	disabled          prop[bool]
	hidden            prop[bool]
	submitted         prop[bool]
	submittedHidden   prop[bool]
	submittedDisabled prop[bool]
	submittedState    func(ctx *Context, value any) (any, error)
	afterUpdated      func(ctx *Context) error
	live              prop[*Live]
	rendersOnlyItself bool
	rendersOnlyKeys   prop[[]string]
	maxItems          prop[int]
	maxItemsSet       bool
}

// FieldBase holds what every field has, whatever its type, and the setters
// for it. Each field embeds it with itself as Self, so the setters return the
// field and chain with its own: NewTextInput("title").Label("Title").Email().
// It gives the field the defaults of [Field]'s methods.
type FieldBase[Self any] struct {
	fieldSettings

	self Self
}

// NewFieldBase returns the base of the field self, whose React component's
// type is kind, such as "rating", for the form value name. Until Label
// sets one, its label comes from the name: `owner_id` is labelled "Owner id".
func NewFieldBase[Self any](self Self, kind, name string) FieldBase[Self] {
	return FieldBase[Self]{self: self, fieldSettings: fieldSettings{kind: kind, name: name, label: fixed(defaultLabel(name)), submitted: fixed(true), maxItems: fixed(DefaultMaxItems)}}
}

// Key sets the key that addresses the field on its page, instead of its
// name. Like a [ComponentBase]'s key, it follows the keys of the components
// around it, such as `settings.billing_city`. Two fields with the same state
// path, such as one shown at a time, need different keys.
func (f *FieldBase[Self]) Key(key string) Self {
	f.key = key

	return f.self
}

// Label sets the label shown above the field: a string, a callback
// that works it out from ctx each time the form renders, or an [Expr] that
// the browser follows as the user types, such as
// When(State("is_company").IsTrue(), "Company name", "Full name").
func (f *FieldBase[Self]) Label[V string | func(ctx *Context) (string, error) | Expr[string]](label V) Self {
	f.label = setting[string](label)

	return f.self
}

// HelperText sets the text shown under the field, as Label takes
// it. An empty text shows none.
func (f *FieldBase[Self]) HelperText[V string | func(ctx *Context) (string, error) | Expr[string]](text V) Self {
	f.helperText = setting[string](text)

	return f.self
}

// Required sets whether the field needs a value: a bool, a callback, or an
// [Expr], such as State("contact_by").Eq("email") on an email field.
func (f *FieldBase[Self]) Required[V bool | func(ctx *Context) (bool, error) | Expr[bool]](required V) Self {
	f.required = setting[bool](required)

	return f.self
}

// Disabled sets whether the user can't change the value, as Required takes
// it. The form doesn't submit a disabled field, and a method can't change
// it. ctx.State comes from the browser, so decide from the request, such as
// the user's permissions, when a disabled field protects a value.
func (f *FieldBase[Self]) Disabled[V bool | func(ctx *Context) (bool, error) | Expr[bool]](disabled V) Self {
	f.disabled = setting[bool](disabled)

	return f.self
}

// Hidden sets whether the field is hidden, as Required takes it. The form
// doesn't validate or submit a hidden field. A field hidden by an [Expr]
// shows and hides in the browser as the user types, so its props are still
// sent.
func (f *FieldBase[Self]) Hidden[V bool | func(ctx *Context) (bool, error) | Expr[bool]](hidden V) Self {
	f.hidden = setting[bool](hidden)

	return f.self
}

// Visible sets whether the field shows, the opposite of Hidden.
func (f *FieldBase[Self]) Visible[V bool | func(ctx *Context) (bool, error) | Expr[bool]](visible V) Self {
	f.hidden = not(setting[bool](visible))

	return f.self
}

// SubmittedStateUsing transforms the field's value before the submit
// handler receives it, such as to hash a password. submittedState receives
// the valid value and returns the value to submit. It runs only when the form
// saves, after validation.
func (f *FieldBase[Self]) SubmittedStateUsing(submittedState func(ctx *Context, value any) (any, error)) Self {
	f.submittedState = submittedState

	return f.self
}

// Submitted sets whether the submit handler receives the field's value, as
// Required takes it, such as false to keep an empty password from replacing
// the current one. A field that isn't submitted still validates.
func (f *FieldBase[Self]) Submitted[V bool | func(ctx *Context) (bool, error) | Expr[bool]](submitted V) Self {
	f.submitted = setting[bool](submitted)

	return f.self
}

// SubmittedWhenHidden sets whether the field submits while it's hidden, by
// itself or with a component around it, which leaves it out otherwise, as
// Required takes it. Its value comes from the browser, so it's validated;
// the user can't see its error, so keep it valid with hooks. Inside a field
// with items, such as a repeater, that opts in, every field opts in.
func (f *FieldBase[Self]) SubmittedWhenHidden[V bool | func(ctx *Context) (bool, error) | Expr[bool]](submitted V) Self {
	f.submittedHidden = setting[bool](submitted)

	return f.self
}

// SubmittedWhenDisabled sets whether the field submits while it's disabled,
// by itself or with a component around it, which leaves it out otherwise,
// as Required takes it. The user can't change it, so it submits the value
// the server holds for it, its filled value or its default, whatever the
// browser sends, without validation. Inside a field with items, such as a
// repeater, that opts in, every field opts in.
func (f *FieldBase[Self]) SubmittedWhenDisabled[V bool | func(ctx *Context) (bool, error) | Expr[bool]](submitted V) Self {
	f.submittedDisabled = setting[bool](submitted)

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
func (f *FieldBase[Self]) AfterStateUpdated(hook func(ctx *Context) error) Self {
	f.afterUpdated = hook

	return f.self
}

// Live sends the field's changes to the server at once, through its form's
// afterStateUpdated method, runs its AfterStateUpdated hook and those of
// other changed fields, and renders the form again, so every setting whose
// callback reads the form's state, such as a Label callback or a
// select's Options callback, follows it. Settings given an [Expr] follow
// it in the browser without it.
//
// It takes true, which sends text once the user stops typing for 300
// milliseconds, false for a field that isn't live, a [Live] to choose how it
// sends its changes, or a callback that works it out from ctx each time the
// form renders, returning nil for a field that isn't live. LiveOnBlur and
// LiveDebounce are shortcuts that combine.
func (f *FieldBase[Self]) Live[V bool | Live | func(ctx *Context) (*Live, error)](live V) Self {
	switch live := any(live).(type) {
	case bool:
		f.live = fixed[*Live](nil)
		if live {
			f.live = fixed(&Live{})
		}
	case Live:
		f.live = fixed(&live)
	case func(ctx *Context) (*Live, error):
		f.live = using(live)
	}

	return f.self
}

// LiveOnBlur makes the field Live, sending its changes when the user leaves
// it instead of as they type. A select sends its change when the user
// chooses a value.
func (f *FieldBase[Self]) LiveOnBlur() Self {
	f.fixedLive().OnBlur = true

	return f.self
}

// LiveDebounce makes the field Live, sending its changes once the user stops
// typing for debounce.
func (f *FieldBase[Self]) LiveDebounce(debounce time.Duration) Self {
	f.fixedLive().Debounce = debounce

	return f.self
}

// RendersOnlyItself renders only this field again when its change reaches the
// server, instead of the whole form, such as when only its own settings read
// its value. The form renders only the keys that every field changed in the
// request asks for, or all of it when one of them doesn't render partially.
// It combines with RendersOnly.
func (f *FieldBase[Self]) RendersOnlyItself() Self {
	f.rendersOnlyItself = true

	return f.self
}

// RendersOnly renders only the components with these keys again when the
// field's change reaches the server, instead of the whole form, as with
// RendersOnlyItself. Keys are relative to the components around the field, as
// its own key is, such as "city" for a sibling, or "address.city" for a field
// inside a sibling section with Key("address"). Each leading `../` leaves
// one keyed component, such as a repeater item.
//
// It takes the keys, or a callback or an [Expr] that works them out after the
// fields' hooks ran. No keys render the whole form. The startup check can't
// check keys that a callback or an Expr returns, so one that isn't a
// component in the form renders the whole form.
func (f *FieldBase[Self]) RendersOnly[V []string | func(ctx *Context) ([]string, error) | Expr[[]string]](keys V) Self {
	f.rendersOnlyKeys = setting[[]string](keys)
	if fixedKeys, ok := any(keys).([]string); ok {
		f.rendersOnlyKeys = fixed(slices.Clone(fixedKeys))
	}

	return f.self
}

// Methods returns the methods the field's React component calls, by name,
// made with [NewMethod] or [NewWriteMethod], such as a select's search. None
// by default.
func (f *FieldBase[Self]) Methods() map[string]Method { return nil }

// Node returns the field with its fixed shared settings, without those that
// callbacks work out or its own props, which its page renders.
func (f *FieldBase[Self]) Node() Node {
	return Node{Type: f.kind, Props: map[string]any{"name": f.name, "label": f.label.value}}
}

// DefaultState returns nil, the value a field starts with by default.
func (f *FieldBase[Self]) DefaultState(*Context) (any, error) { return nil, nil }

// BrowserState returns value unchanged, as fields do by default.
func (f *FieldBase[Self]) BrowserState(_ *Context, value any) (any, error) { return value, nil }

// SubmittedState returns value unchanged, as fields do by default.
func (f *FieldBase[Self]) SubmittedState(_ *Context, value any) (any, error) { return value, nil }

// ValidateState requires a value that isn't blank when the field is
// required, as fields do by default.
func (f *FieldBase[Self]) ValidateState(_ *Context, value any, field ResolvedField) (string, error) {
	return field.RequiredError(value), nil
}

// Problems returns none, as fields do by default.
func (f *FieldBase[Self]) Problems() []string { return nil }

// ItemSchema returns nil: by default a field holds one value, not items.
func (f *FieldBase[Self]) ItemSchema() []Component { return nil }

// MaxItems sets the most items a field with an ItemSchema, such as a
// [Repeater], holds, [DefaultMaxItems] until it's set: an int, or a callback
// that works it out from ctx each time it's needed. The user can't add or
// duplicate items past it, and a request with more fails with a 422, since
// the browser decides how many it sends and each item's components resolve
// for every request. Keep it as low as the form needs. The panel's startup
// check reports it on a field without items.
func (f *FieldBase[Self]) MaxItems[V int | func(ctx *Context) (int, error) | Expr[int]](maxItems V) Self {
	f.maxItems = setting[int](maxItems)
	f.maxItemsSet = true

	return f.self
}

func (f *FieldBase[Self]) base() *fieldSettings { return &f.fieldSettings }

func (f *fieldSettings) fieldKey() string { return cmp.Or(f.key, f.name) }

// fixedLive makes the field live, if it wasn't, and returns how it is.
func (f *fieldSettings) fixedLive() *Live {
	if f.live.using != nil || f.live.value == nil {
		f.live = fixed(&Live{})
	}

	return f.live.value
}

func (f *fieldSettings) isDisabled(ctx context.Context, state FormState) (bool, error) {
	if whereOf(ctx).disabled {
		return true, nil
	}

	return f.disabled.resolve(ctx, state)
}

func (f *fieldSettings) isHidden(ctx context.Context, state FormState) (bool, error) {
	if whereOf(ctx).hidden {
		return true, nil
	}

	return f.hidden.resolve(ctx, state)
}

func (f *fieldSettings) applySubmittedState(ctx *Context, value any) (any, error) {
	if f.submittedState == nil {
		return value, nil
	}

	return f.submittedState(ctx, value)
}

func (f *fieldSettings) resolve(ctx context.Context, state FormState) (ResolvedField, error) {
	var err error

	where := whereOf(ctx)
	resolved := ResolvedField{path: cmp.Or(where.path, f.name), hooks: where.hooks || f.afterUpdated != nil}

	if resolved.label, err = f.label.resolve(ctx, state); err != nil {
		return resolved, err
	}

	if resolved.helperText, err = f.helperText.resolve(ctx, state); err != nil {
		return resolved, err
	}

	if resolved.required, err = f.required.resolve(ctx, state); err != nil {
		return resolved, err
	}

	if resolved.disabled, err = f.isDisabled(ctx, state); err != nil {
		return resolved, err
	}

	resolved.hidden, err = f.isHidden(ctx, state)

	return resolved, err
}

// rendersOnly returns the keys, relative to the components around the
// field, of the components that a live field renders again after a change,
// for the state in ctx, or nil for the whole form.
func (f *fieldSettings) rendersOnly(ctx *Context) ([]string, error) {
	keys, err := f.rendersOnlyKeys.resolve(ctx, ctx.State)
	if err != nil {
		return nil, err
	}

	if !f.rendersOnlyItself && len(keys) == 0 {
		return nil, nil
	}

	keys = slices.Clone(keys)
	if f.rendersOnlyItself && !slices.Contains(keys, f.fieldKey()) {
		keys = slices.Insert(keys, 0, f.fieldKey())
	}

	return keys, nil
}

// formField is how a form uses a [Field]: through its methods, and the
// settings every field shares.
type formField struct {
	Field
	*fieldSettings
}

func asField(component Component) *formField {
	if component, ok := component.(Field); ok {
		return &formField{Field: component, fieldSettings: component.base()}
	}

	return nil
}

// toBrowser converts a filled value to the type the frontend sends, for the
// field's place in ctx and state. A field with items gets the skeleton of
// their keys, which their fields fill.
func (f *formField) toBrowser(ctx context.Context, state FormState, value any) (any, error) {
	if f.ItemSchema() != nil {
		return browserItems(value), nil
	}

	return f.BrowserState(newContext(ctx, state), value)
}

// defaultValue returns the value the field starts with, for its place in ctx
// and state: no items for a field with items.
func (f *formField) defaultValue(ctx context.Context, state FormState) (any, error) {
	if f.ItemSchema() != nil {
		return Items{}, nil
	}

	return f.DefaultState(newContext(ctx, state))
}

// toSubmitted returns the value the submit handler receives, before
// SubmittedStateUsing.
func (f *formField) toSubmitted(ctx context.Context, state FormState, value any) (any, error) {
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
func (f *formField) validate(ctx context.Context, value any, state FormState, resolved ResolvedField) (string, error) {
	if f.ItemSchema() != nil {
		if _, ok := value.(Items); !ok {
			return fmt.Sprintf("The %s field must be a list.", resolved.ValidationLabel()), nil
		}
	}

	return f.ValidateState(newContext(ctx, state), value, resolved)
}

// render returns the field as the frontend receives it, for the values
// ctx.State, at the place in the form that ctx is for: its own props from
// Props, and those every field has.
func (f *formField) render(ctx *Context) (Node, error) {
	resolved, err := f.resolve(ctx, ctx.State)
	if err != nil {
		return hiddenNode(f.kind), err
	}

	where := ctx.where
	hiddenWhen := f.hidden.exprAt(where.container)

	// Its own settings, apart from those of the components around it.
	ownHidden, ownDisabled := resolved.hidden, resolved.disabled
	if where.hidden {
		if ownHidden, err = f.hidden.resolve(ctx, ctx.State); err != nil {
			return Node{}, err
		}
	}

	if where.disabled {
		if ownDisabled, err = f.disabled.resolve(ctx, ctx.State); err != nil {
			return Node{}, err
		}
	}

	// The browser hides and shows a field that an Expr hides, so it needs
	// its props.
	if where.rendersHidden || ownHidden && hiddenWhen == nil {
		return hiddenNode(f.kind), nil
	}

	own, err := f.Props(ctx, resolved)
	if err != nil {
		return Node{}, err
	}

	var exprs map[string]*exprNode

	if settings, ok := own.(map[string]any); ok {
		if own, exprs, err = resolveProps(ctx, settings); err != nil {
			return Node{}, err
		}
	}

	props, err := jsonValues(own)
	if err != nil {
		return Node{}, fmt.Errorf("filament: the props of the field %q aren't a JSON object: %w", resolved.path, err)
	}

	if props == nil {
		props = map[string]any{}
	}

	// Whether the user can't change the field whatever they do in the form,
	// which the browser can't follow.
	locked := where.locked || ownDisabled && f.disabled.expr == nil

	var live *liveProps

	if !locked {
		config, err := f.live.resolve(ctx, ctx.State)
		if err != nil {
			return Node{}, err
		}

		if config != nil {
			live = &liveProps{OnBlur: config.OnBlur}

			if config.Debounce > 0 {
				milliseconds := config.Debounce.Milliseconds()
				live.Debounce = &milliseconds
			}
		}
	}

	props["name"] = resolved.path
	props["label"] = resolved.label
	props["helperText"] = textOrNull(resolved.helperText)
	props["required"] = resolved.required
	props["disabled"] = resolved.disabled
	props["runsHooks"] = resolved.hooks && !locked
	props["live"] = live

	for name, setting := range map[string]prop[string]{"label": f.label, "helperText": f.helperText} {
		if expr := setting.exprAt(where.container); expr != nil {
			exprs = withExpr(exprs, name, expr)
		}
	}

	if expr := f.required.exprAt(where.container); expr != nil {
		exprs = withExpr(exprs, "required", expr)
	}

	// A field is disabled while any component around it is, so its
	// condition is any of theirs.
	if !locked {
		conditions := slices.Clone(where.disabledWhen)
		if expr := f.disabled.exprAt(where.container); expr != nil {
			conditions = append(conditions, expr)
		}

		switch len(conditions) {
		case 0:
		case 1:
			exprs = withExpr(exprs, "disabled", conditions[0])
		default:
			exprs = withExpr(exprs, "disabled", &exprNode{op: "any", args: conditions})
		}
	}

	return Node{Type: f.kind, Props: props, Expressions: exprs, HiddenWhen: hiddenWhen}, nil
}

func withExpr(exprs map[string]*exprNode, name string, expr *exprNode) map[string]*exprNode {
	if exprs == nil {
		exprs = map[string]*exprNode{}
	}

	exprs[name] = expr

	return exprs
}

// hiddenNode is a hidden field as the frontend receives it: in its place,
// without props, so it shows there again. Its page sets its key.
func hiddenNode(kind string) Node {
	return Node{Type: kind, Hidden: true, Props: struct{}{}}
}

// textOf returns a filled number, or a bool when convertBool is set, as the
// text the frontend sends for it, and any other value as it is.
func textOf(value any, convertBool bool) any {
	switch value := value.(type) {
	case json.Number:
		return value.String()
	case bool:
		if convertBool {
			return strconv.FormatBool(value)
		}
	}

	return value
}

// defaultLabel returns the label of a field named name: the part after the
// last `.`, converted from camelCase to kebab-case, with `-` and `_` replaced
// by spaces and the first letter uppercased. So `owner_id` becomes "Owner id",
// and `siteName` "Site name".
func defaultLabel(name string) string {
	if index := strings.LastIndex(name, "."); index >= 0 {
		name = name[index+1:]
	}

	// Like Laravel's `Str::kebab()`, which uppercases the first letter of
	// each word, removes whitespace, and puts a `-` before each uppercase
	// letter that follows another character.
	var words strings.Builder
	for _, word := range strings.Fields(name) {
		first, size := utf8.DecodeRuneInString(word)
		words.WriteRune(unicode.ToUpper(first))
		words.WriteString(word[size:])
	}

	var kebab strings.Builder
	for index, character := range words.String() {
		if index > 0 && character >= 'A' && character <= 'Z' {
			kebab.WriteByte('-')
		}

		kebab.WriteRune(unicode.ToLower(character))
	}

	label := strings.NewReplacer("-", " ", "_", " ").Replace(kebab.String())

	return changeFirst(label, unicode.ToUpper)
}

// validationLabel returns how validation messages name a field labelled label: the
// label with its first letter lowercased, like Laravel's `Str::lcfirst()`.
func validationLabel(label string) string {
	return changeFirst(label, unicode.ToLower)
}

func changeFirst(text string, change func(rune) rune) string {
	first, size := utf8.DecodeRuneInString(text)
	if size == 0 {
		return text
	}

	return string(change(first)) + text[size:]
}
