package filament

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"slices"
	"strconv"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"
)

// Field is a component whose value its form holds, validates and submits.
// Filament's own fields implement it, and so does a custom field, by
// embedding [FieldBase], which gives it every field's setters (WithLabel,
// Required, Live, WithAfterStateUpdated, ...) and defaults for the rest:
//
//	type Rating struct {
//		filament.FieldBase[*Rating]
//
//		stars filament.Prop[int]
//	}
//
//	func NewRating(name string) *Rating {
//		rating := &Rating{stars: filament.Fixed(5)}
//		rating.FieldBase = filament.NewFieldBase(rating, "rating", name)
//
//		return rating
//	}
//
//	func (r *Rating) FieldProps(ctx *filament.Context, _ filament.ResolvedField) (any, error) {
//		stars, err := r.stars.Resolve(ctx)
//
//		return map[string]any{"stars": stars}, err
//	}
//
// The form handles what the shared setters set: hiding, disabling, hooks,
// live updates and partial renders. Its React component, registered under
// the type given to [NewFieldBase], receives the props every field has
// (name, label, helperText, required, disabled, afterStateUpdated and live)
// and those FieldProps returns. The other methods' defaults suit a field
// holding one value; a field overrides them to hold, convert, validate or
// call something else. Each one that takes a [Context] gets the request and a
// copy of the form's values, at the component around the field, so
// [Context.Get] reads its siblings.
type Field interface {
	Callable
	// FieldProps returns the props of the field's React component, besides
	// those every field has, as a JSON object. It isn't called while the
	// field is hidden.
	FieldProps(ctx *Context, field ResolvedField) (any, error)
	// DefaultState returns the value the field starts with when the form
	// fills none. nil by default.
	DefaultState() any
	// HydrateState converts a value the form filled, decoded with
	// `json.Number` for numbers, or a hook's old value, to the type the
	// field's React component sends back. Unchanged by default.
	HydrateState(value any) any
	// DehydrateState converts the valid value to the one the submit handler
	// receives, before WithDehydrateStateUsing. Unchanged by default.
	DehydrateState(value any) any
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
	// submits them as a list; HydrateState, DefaultState and DehydrateState
	// aren't called.
	ItemSchema() []Component

	base() *fieldSettings
}

// prop is a setting of a component: a fixed value, or a callback that works
// it out from the [Context] each time the component renders.
type prop[T any] struct {
	value T
	using func(ctx *Context) (T, error)
}

// Prop is a setting of a custom field: a fixed value made with [Fixed], or a
// callback made with [Using] that works it out from the [Context] each time
// it's needed, so the field's setters can have `Using` twins like Filament's
// own.
type Prop[T any] struct{ prop prop[T] }

// Fixed returns a setting that is always value.
func Fixed[T any](value T) Prop[T] { return Prop[T]{fixed(value)} }

// Using returns a setting that callback works out from the [Context].
func Using[T any](callback func(ctx *Context) (T, error)) Prop[T] {
	return Prop[T]{using(callback)}
}

// Value returns the fixed value, and whether the setting has one rather than
// a callback, such as for a field's Problems, which run without a request.
func (p Prop[T]) Value() (T, bool) { return p.prop.value, p.prop.using == nil }

// Resolve returns the setting for the request and the form's values in
// ctx. A callback gets its own copy of the values.
func (p Prop[T]) Resolve(ctx *Context) (T, error) {
	return p.prop.resolve(ctx, ctx.State)
}

func fixed[T any](value T) prop[T] { return prop[T]{value: value} }

func using[T any](callback func(ctx *Context) (T, error)) prop[T] {
	return prop[T]{using: callback}
}

// resolve returns the value for state. A callback gets its own copy of it.
func (p prop[T]) resolve(ctx context.Context, state FormState) (T, error) {
	if p.using != nil {
		return p.using(newContext(ctx, state))
	}

	return p.value, nil
}

// liveConfig is how a live field sends its changes. A nil Debounce leaves it
// to the field.
type liveConfig struct {
	OnBlur   bool   `json:"onBlur"`
	Debounce *int64 `json:"debounce"`
}

// ResolvedField is a field's shared settings, worked out for one request
// and the form's values, with its state path. A field inside a hidden or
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

// Required reports whether the field needs a value.
func (r ResolvedField) Required() bool { return r.required }

// Disabled reports whether the user can't change the field.
func (r ResolvedField) Disabled() bool { return r.disabled }

// Attribute returns how validation messages name the field: its label with
// the first letter lowercased, as in "The site name field is required."
func (r ResolvedField) Attribute() string { return attribute(r.label) }

// RequiredError returns "The … field is required." when the field is
// required and value is blank: nil, a text of only whitespace, or an empty
// list or map, as Laravel's `required` rule says, and "" otherwise.
func (r ResolvedField) RequiredError(value any) string {
	blank := false

	switch value := value.(type) {
	case nil:
		blank = true
	case string:
		blank = strings.TrimSpace(value) == ""
	case []any:
		blank = len(value) == 0
	case Items:
		blank = len(value) == 0
	case map[string]any:
		blank = len(value) == 0
	}

	if !r.required || !blank {
		return ""
	}

	return fmt.Sprintf("The %s field is required.", r.Attribute())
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
	saved             prop[bool]
	dehydrateState    func(ctx *Context, value any) (any, error)
	afterUpdated      func(ctx *Context) error
	live              *liveConfig
	partialSelf       bool
	partialComponents []string
}

// FieldBase holds what every field has, whatever its type, and the setters
// for it. Each field embeds it with itself as Self, so the setters return the
// field and chain with its own: NewTextInput("title").WithLabel("Title").Email().
// It gives the field the defaults of [Field]'s methods.
type FieldBase[Self any] struct {
	fieldSettings

	self Self
}

// NewFieldBase returns the base of the field self, whose React component's
// type is kind, such as "rating", for the form value name. Until WithLabel
// sets one, its label comes from the name, as in Filament PHP: `owner_id` is
// labelled "Owner id".
func NewFieldBase[Self any](self Self, kind, name string) FieldBase[Self] {
	return FieldBase[Self]{self: self, fieldSettings: fieldSettings{kind: kind, name: name, label: fixed(defaultLabel(name)), saved: fixed(true)}}
}

// WithKey sets the key that addresses the field on its page, instead of its
// name. Like a [Callable] component's, it follows the keys of the components
// around it, such as `settings.billing_city`. Two fields with the same state
// path, such as one shown at a time, need different keys.
func (f *FieldBase[Self]) WithKey(key string) Self {
	f.key = key

	return f.self
}

// WithLabel sets the label shown above the field.
func (f *FieldBase[Self]) WithLabel(label string) Self {
	f.label = fixed(label)

	return f.self
}

// WithLabelUsing works out the label from ctx each time the form renders,
// such as from another field's value in ctx.State. To show the change as the
// user edits that field, make it Live.
func (f *FieldBase[Self]) WithLabelUsing(label func(ctx *Context) (string, error)) Self {
	f.label = using(label)

	return f.self
}

// WithHelperText sets the text shown under the field.
func (f *FieldBase[Self]) WithHelperText(text string) Self {
	f.helperText = fixed(text)

	return f.self
}

// WithHelperTextUsing works out the text shown under the field from ctx each
// time the form renders. An empty text shows none.
func (f *FieldBase[Self]) WithHelperTextUsing(text func(ctx *Context) (string, error)) Self {
	f.helperText = using(text)

	return f.self
}

// Required requires a value.
func (f *FieldBase[Self]) Required() Self {
	f.required = fixed(true)

	return f.self
}

// WithRequiredUsing requires a value when required returns true, from ctx
// each time the form renders and validates.
func (f *FieldBase[Self]) WithRequiredUsing(required func(ctx *Context) (bool, error)) Self {
	f.required = using(required)

	return f.self
}

// Disabled stops the user changing the value. The form doesn't submit it,
// and a method can't change it.
func (f *FieldBase[Self]) Disabled() Self {
	f.disabled = fixed(true)

	return f.self
}

// WithDisabledUsing disables the field when disabled returns true, from ctx
// each time the form renders, submits, or runs a method. ctx.State comes from
// the browser, so decide from the request, such as the user's permissions,
// when a disabled field protects a value.
func (f *FieldBase[Self]) WithDisabledUsing(disabled func(ctx *Context) (bool, error)) Self {
	f.disabled = using(disabled)

	return f.self
}

// Hidden hides the field. The form doesn't validate or submit it.
func (f *FieldBase[Self]) Hidden() Self {
	f.hidden = fixed(true)

	return f.self
}

// WithHiddenUsing hides the field when hidden returns true, from ctx each
// time the form renders and submits. A hidden field isn't validated or
// submitted.
func (f *FieldBase[Self]) WithHiddenUsing(hidden func(ctx *Context) (bool, error)) Self {
	f.hidden = using(hidden)

	return f.self
}

// WithVisibleUsing shows the field only when visible returns true, the
// opposite of WithHiddenUsing.
func (f *FieldBase[Self]) WithVisibleUsing(visible func(ctx *Context) (bool, error)) Self {
	f.hidden = using(func(ctx *Context) (bool, error) {
		shown, err := visible(ctx)

		return !shown, err
	})

	return f.self
}

// WithDehydrateStateUsing transforms the field's value before the submit
// handler receives it, such as to hash a password. dehydrate receives the
// valid value and returns the value to submit. It runs only when the form
// saves, after validation.
func (f *FieldBase[Self]) WithDehydrateStateUsing(dehydrate func(ctx *Context, value any) (any, error)) Self {
	f.dehydrateState = dehydrate

	return f.self
}

// NotSaved leaves the field out of the values the submit handler receives.
// It still validates, as Filament PHP's `saved(false)` does.
func (f *FieldBase[Self]) NotSaved() Self {
	f.saved = fixed(false)

	return f.self
}

// WithSavedUsing leaves the field out of the values the submit handler
// receives unless saved returns true, from ctx when the form saves, such as
// to keep an empty password from replacing the current one.
func (f *FieldBase[Self]) WithSavedUsing(saved func(ctx *Context) (bool, error)) Self {
	f.saved = using(saved)

	return f.self
}

// WithAfterStateUpdated runs hook on the server after the user changes the
// field, such as to fill a slug from a title: at once when the field is Live,
// otherwise when a live field sends its change or in the same request as the
// submit, before validation. Hooks of several changed fields run in the
// order of their last change, and a change the user undid before it was sent
// runs none. It reads and sets the form's values in ctx.State by state path,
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
func (f *FieldBase[Self]) WithAfterStateUpdated(hook func(ctx *Context) error) Self {
	f.afterUpdated = hook

	return f.self
}

// Live sends the field's changes to the server at once, through its form's
// afterStateUpdated method, runs its WithAfterStateUpdated hook and those of
// other changed fields, and renders the form again, so every setting that
// reads the form's values, such as WithLabelUsing or a select's
// WithOptionsUsing, follows it. Text is sent once the user stops typing for 300 milliseconds.
func (f *FieldBase[Self]) Live() Self {
	if f.live == nil {
		f.live = &liveConfig{}
	}

	return f.self
}

// LiveOnBlur makes the field Live, sending its changes when the user leaves
// it instead of as they type. A select sends its change when the user
// chooses a value.
func (f *FieldBase[Self]) LiveOnBlur() Self {
	f.Live()
	f.live.OnBlur = true

	return f.self
}

// LiveDebounce makes the field Live, sending its changes once the user stops
// typing for debounce.
func (f *FieldBase[Self]) LiveDebounce(debounce time.Duration) Self {
	f.Live()

	milliseconds := debounce.Milliseconds()
	f.live.Debounce = &milliseconds

	return f.self
}

// PartiallyRenderAfterStateUpdated renders only this field again when its
// change reaches the server, instead of the whole form, such as when only its
// own settings read its value. The form renders only the keys that every
// field changed in the request asks for, or all of it when one of them
// doesn't render partially. It combines with
// PartiallyRenderComponentsAfterStateUpdated.
func (f *FieldBase[Self]) PartiallyRenderAfterStateUpdated() Self {
	f.partialSelf = true

	return f.self
}

// PartiallyRenderComponentsAfterStateUpdated renders only the components
// with these keys again when the field's change reaches the server, instead
// of the whole form, as with PartiallyRenderAfterStateUpdated. Keys are
// relative to the components around the field, as its own key is, such as
// "city" for a sibling, or "address.city" for a field inside a sibling
// section with WithKey("address"). Each leading `../` leaves one keyed
// component, such as a repeater item.
func (f *FieldBase[Self]) PartiallyRenderComponentsAfterStateUpdated(keys ...string) Self {
	f.partialComponents = slices.Clone(keys)

	return f.self
}

// Key returns the field's key: WithKey's, or its name.
func (f *FieldBase[Self]) Key() string { return f.fieldKey() }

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
func (f *FieldBase[Self]) DefaultState() any { return nil }

// HydrateState returns value unchanged, as fields do by default.
func (f *FieldBase[Self]) HydrateState(value any) any { return value }

// DehydrateState returns value unchanged, as fields do by default.
func (f *FieldBase[Self]) DehydrateState(value any) any { return value }

// ValidateState requires a value that isn't blank when the field is
// required, as fields do by default.
func (f *FieldBase[Self]) ValidateState(_ *Context, value any, field ResolvedField) (string, error) {
	return field.RequiredError(value), nil
}

// Problems returns none, as fields do by default.
func (f *FieldBase[Self]) Problems() []string { return nil }

// ItemSchema returns nil: by default a field holds one value, not items.
func (f *FieldBase[Self]) ItemSchema() []Component { return nil }

func (f *FieldBase[Self]) base() *fieldSettings { return &f.fieldSettings }

func (f *fieldSettings) fieldName() string { return f.name }

func (f *fieldSettings) fieldKey() string {
	if f.key != "" {
		return f.key
	}

	return f.name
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

func (f *fieldSettings) isSaved(ctx context.Context, state FormState) (bool, error) {
	return f.saved.resolve(ctx, state)
}

func (f *fieldSettings) dehydrateUsing(ctx *Context, value any) (any, error) {
	if f.dehydrateState == nil {
		return value, nil
	}

	return f.dehydrateState(ctx, value)
}

// resolve returns the field's shared settings for state, at the place in
// the form that ctx is for.
func (f *fieldSettings) resolve(ctx context.Context, state FormState) (ResolvedField, error) {
	var err error

	where := whereOf(ctx)
	resolved := ResolvedField{path: where.path, hooks: where.hooks || f.afterUpdated != nil}

	if resolved.path == "" {
		resolved.path = f.name
	}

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

func (f *fieldSettings) afterStateUpdatedHook() func(ctx *Context) error {
	return f.afterUpdated
}

// partialRender returns the keys, relative to the components around the
// field, of the components that a live field renders again after a change,
// or nil for the whole form.
func (f *fieldSettings) partialRender() []string {
	if !f.partialSelf && len(f.partialComponents) == 0 {
		return nil
	}

	keys := slices.Clone(f.partialComponents)
	if f.partialSelf && !slices.Contains(keys, f.fieldKey()) {
		keys = slices.Insert(keys, 0, f.fieldKey())
	}

	return keys
}

// formField is how a form uses a [Field]: through its methods, and the
// settings every field shares.
type formField struct {
	Field
	*fieldSettings
}

// field is a [Field] as its form uses it, or nil.
type field = *formField

func asField(component Component) field {
	if component, ok := component.(Field); ok {
		return &formField{Field: component, fieldSettings: component.base()}
	}

	return nil
}

// hydrate converts a filled value to the type the frontend sends. A field
// with items gets the skeleton of their keys, which their fields fill.
func (f *formField) hydrate(value any) any {
	if f.ItemSchema() != nil {
		return hydrateItems(value)
	}

	return f.HydrateState(value)
}

// defaultValue returns the value the field starts with: no items for a
// field with items.
func (f *formField) defaultValue() any {
	if f.ItemSchema() != nil {
		return Items{}
	}

	return f.DefaultState()
}

// dehydrate returns the value the submit handler receives, before
// WithDehydrateStateUsing.
func (f *formField) dehydrate(value any) any {
	if f.ItemSchema() != nil {
		return value
	}

	return f.DehydrateState(value)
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
			return fmt.Sprintf("The %s field must be a list.", resolved.Attribute()), nil
		}
	}

	return f.ValidateState(newContext(ctx, state), value, resolved)
}

// render returns the field as the frontend receives it, for the values
// ctx.State, at the place in the form that ctx is for: its own props from
// FieldProps, and those every field has.
func (f *formField) render(ctx *Context) (Node, error) {
	resolved, err := f.resolve(ctx, ctx.State)
	if err != nil || resolved.hidden {
		return hiddenNode(f.kind), err
	}

	own, err := f.FieldProps(ctx, resolved)
	if err != nil {
		return Node{}, err
	}

	props := map[string]any{}

	if own != nil {
		encoded, err := json.Marshal(own)
		if err != nil {
			return Node{}, err
		}

		decoder := json.NewDecoder(bytes.NewReader(encoded))
		decoder.UseNumber()

		if err := decoder.Decode(&props); err != nil {
			return Node{}, fmt.Errorf("filament: the props of the field %q aren't a JSON object: %w", resolved.path, err)
		}

		if props == nil {
			props = map[string]any{}
		}
	}

	var live *liveConfig
	if !resolved.disabled {
		live = f.live
	}

	props["name"] = resolved.path
	props["label"] = resolved.label
	props["helperText"] = optionalText(resolved.helperText)
	props["required"] = resolved.required
	props["disabled"] = resolved.disabled
	props["afterStateUpdated"] = resolved.hooks && !resolved.disabled
	props["live"] = live

	return Node{Type: f.kind, Props: props}, nil
}

// hiddenNode is a hidden field as the frontend receives it: in its place,
// without props, so it shows there again. Its page sets its key.
func hiddenNode(kind string) Node {
	return Node{Type: kind, Hidden: true, Props: struct{}{}}
}

// optionalText sends an empty string as null, like an unset option.
func optionalText(text string) *string {
	if text == "" {
		return nil
	}

	return &text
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

// defaultLabel returns the label of a field named name, as Filament PHP's
// `Field::getDefaultLabel()` does: the part after the last `.`, converted from
// camelCase to kebab-case, with `-` and `_` replaced by spaces and the first
// letter uppercased. So `owner_id` becomes "Owner id", and `siteName` "Site
// name".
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

// attribute returns how validation messages name a field labelled label: the
// label with its first letter lowercased, like Laravel's `Str::lcfirst()`.
func attribute(label string) string {
	return changeFirst(label, unicode.ToLower)
}

func changeFirst(text string, change func(rune) rune) string {
	first, size := utf8.DecodeRuneInString(text)
	if size == 0 {
		return text
	}

	return string(change(first)) + text[size:]
}
