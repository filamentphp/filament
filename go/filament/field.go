package filament

import (
	"context"
	"encoding/json"
	"slices"
	"strconv"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"
)

// field is a component whose value a form submits.
type field interface {
	Component
	Renderer
	// fieldName returns the name the field was made with: its state path
	// inside the components around it.
	fieldName() string
	// fieldKey returns the field's key: WithKey's, or its name.
	fieldKey() string
	// resolve returns the field's shared settings for state, at the place
	// in the form that ctx is for.
	resolve(ctx context.Context, state FormState) (resolvedField, error)
	// isDisabled reports whether the field is disabled for state.
	isDisabled(ctx context.Context, state FormState) (bool, error)
	// isHidden reports whether the field is hidden for state.
	isHidden(ctx context.Context, state FormState) (bool, error)
	defaultValue() any
	// hydrate converts a value that [Form.WithFill] loaded, decoded with
	// `json.Number` for numbers, to the type the frontend sends.
	hydrate(value any) any
	// dehydrate returns the value the submit handler receives.
	dehydrate(value any) any
	// dehydrateUsing returns value after the field's
	// WithDehydrateStateUsing callback, if it has one.
	dehydrateUsing(ctx *Context, value any) (any, error)
	// isSaved reports whether the submit handler receives the field's value.
	isSaved(ctx context.Context, state FormState) (bool, error)
	// flat returns the value the browser holds for the field: a repeater's
	// is its item keys in order.
	flat(value any) any
	// validate returns the validation message for value, or "" when it's valid.
	validate(ctx context.Context, value any, state FormState, resolved resolvedField) (string, error)
	// afterStateUpdatedHook returns the hook that every field's
	// WithAfterStateUpdated sets, or nil.
	afterStateUpdatedHook() func(ctx *Context) error
	// liveUpdates returns how a live field sends its changes, or nil when it
	// isn't live.
	liveUpdates() *liveConfig
	// partialRender returns the keys, relative to the components around the
	// field, of the components that a live field renders again after a
	// change, or nil for the whole form.
	partialRender() []string
}

// prop is a setting of a component: a fixed value, or a callback that works
// it out from the [Context] each time the component renders.
type prop[T any] struct {
	value T
	using func(ctx *Context) (T, error)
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

// resolvedField is a field's shared settings, worked out for one request and
// the form's values, with its state path. A field inside a hidden or disabled
// repeater is hidden or disabled too. hooks is whether a change to it runs a
// hook, its own or one of the components around it.
type resolvedField struct {
	path       string
	hooks      bool
	label      string
	helperText string
	required   bool
	disabled   bool
	hidden     bool
}

// fieldBase holds what every field has, whatever its type, and the setters
// for it. Each field embeds it with itself as Self, so the setters return the
// field and chain with its own: NewTextInput("title").WithLabel("Title").Email().
type fieldBase[Self any] struct {
	self              Self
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

// newFieldBase returns the base of the field self for the form value name.
// Until WithLabel sets one, its label comes from the name, as in Filament
// PHP: `owner_id` is labelled "Owner id".
func newFieldBase[Self any](self Self, name string) fieldBase[Self] {
	return fieldBase[Self]{self: self, name: name, label: fixed(defaultLabel(name)), saved: fixed(true)}
}

// WithKey sets the key that addresses the field on its page, instead of its
// name. Like a [Callable] component's, it follows the keys of the components
// around it, such as `settings.billing_city`. Two fields with the same state
// path, such as one shown at a time, need different keys.
func (f *fieldBase[Self]) WithKey(key string) Self {
	f.key = key

	return f.self
}

// WithLabel sets the label shown above the field.
func (f *fieldBase[Self]) WithLabel(label string) Self {
	f.label = fixed(label)

	return f.self
}

// WithLabelUsing works out the label from ctx each time the form renders,
// such as from another field's value in ctx.State. To show the change as the
// user edits that field, make it Live.
func (f *fieldBase[Self]) WithLabelUsing(label func(ctx *Context) (string, error)) Self {
	f.label = using(label)

	return f.self
}

// WithHelperText sets the text shown under the field.
func (f *fieldBase[Self]) WithHelperText(text string) Self {
	f.helperText = fixed(text)

	return f.self
}

// WithHelperTextUsing works out the text shown under the field from ctx each
// time the form renders. An empty text shows none.
func (f *fieldBase[Self]) WithHelperTextUsing(text func(ctx *Context) (string, error)) Self {
	f.helperText = using(text)

	return f.self
}

// Required requires a value.
func (f *fieldBase[Self]) Required() Self {
	f.required = fixed(true)

	return f.self
}

// WithRequiredUsing requires a value when required returns true, from ctx
// each time the form renders and validates.
func (f *fieldBase[Self]) WithRequiredUsing(required func(ctx *Context) (bool, error)) Self {
	f.required = using(required)

	return f.self
}

// Disabled stops the user changing the value. The form doesn't submit it,
// and a method can't change it.
func (f *fieldBase[Self]) Disabled() Self {
	f.disabled = fixed(true)

	return f.self
}

// WithDisabledUsing disables the field when disabled returns true, from ctx
// each time the form renders, submits, or runs a method. ctx.State comes from
// the browser, so decide from the request, such as the user's permissions,
// when a disabled field protects a value.
func (f *fieldBase[Self]) WithDisabledUsing(disabled func(ctx *Context) (bool, error)) Self {
	f.disabled = using(disabled)

	return f.self
}

// Hidden hides the field. The form doesn't validate or submit it.
func (f *fieldBase[Self]) Hidden() Self {
	f.hidden = fixed(true)

	return f.self
}

// WithHiddenUsing hides the field when hidden returns true, from ctx each
// time the form renders and submits. A hidden field isn't validated or
// submitted.
func (f *fieldBase[Self]) WithHiddenUsing(hidden func(ctx *Context) (bool, error)) Self {
	f.hidden = using(hidden)

	return f.self
}

// WithVisibleUsing shows the field only when visible returns true, the
// opposite of WithHiddenUsing.
func (f *fieldBase[Self]) WithVisibleUsing(visible func(ctx *Context) (bool, error)) Self {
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
func (f *fieldBase[Self]) WithDehydrateStateUsing(dehydrate func(ctx *Context, value any) (any, error)) Self {
	f.dehydrateState = dehydrate

	return f.self
}

// NotSaved leaves the field out of the values the submit handler receives.
// It still validates, as Filament PHP's `saved(false)` does.
func (f *fieldBase[Self]) NotSaved() Self {
	f.saved = fixed(false)

	return f.self
}

// WithSavedUsing leaves the field out of the values the submit handler
// receives unless saved returns true, from ctx when the form saves, such as
// to keep an empty password from replacing the current one.
func (f *fieldBase[Self]) WithSavedUsing(saved func(ctx *Context) (bool, error)) Self {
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
func (f *fieldBase[Self]) WithAfterStateUpdated(hook func(ctx *Context) error) Self {
	f.afterUpdated = hook

	return f.self
}

// Live sends the field's changes to the server at once, through its form's
// afterStateUpdated method, runs its WithAfterStateUpdated hook and those of
// other changed fields, and renders the form again, so every setting that
// reads the form's values, such as WithLabelUsing or a select's
// WithOptionsUsing, follows it. Text is sent once the user stops typing for 300 milliseconds.
func (f *fieldBase[Self]) Live() Self {
	if f.live == nil {
		f.live = &liveConfig{}
	}

	return f.self
}

// LiveOnBlur makes the field Live, sending its changes when the user leaves
// it instead of as they type. A select sends its change when the user
// chooses a value.
func (f *fieldBase[Self]) LiveOnBlur() Self {
	f.Live()
	f.live.OnBlur = true

	return f.self
}

// LiveDebounce makes the field Live, sending its changes once the user stops
// typing for debounce.
func (f *fieldBase[Self]) LiveDebounce(debounce time.Duration) Self {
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
func (f *fieldBase[Self]) PartiallyRenderAfterStateUpdated() Self {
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
func (f *fieldBase[Self]) PartiallyRenderComponentsAfterStateUpdated(keys ...string) Self {
	f.partialComponents = slices.Clone(keys)

	return f.self
}

func (f *fieldBase[Self]) fieldName() string { return f.name }

func (f *fieldBase[Self]) fieldKey() string {
	if f.key != "" {
		return f.key
	}

	return f.name
}

func (f *fieldBase[Self]) isDisabled(ctx context.Context, state FormState) (bool, error) {
	if whereOf(ctx).disabled {
		return true, nil
	}

	return f.disabled.resolve(ctx, state)
}

func (f *fieldBase[Self]) isHidden(ctx context.Context, state FormState) (bool, error) {
	if whereOf(ctx).hidden {
		return true, nil
	}

	return f.hidden.resolve(ctx, state)
}

func (f *fieldBase[Self]) isSaved(ctx context.Context, state FormState) (bool, error) {
	return f.saved.resolve(ctx, state)
}

func (f *fieldBase[Self]) dehydrateUsing(ctx *Context, value any) (any, error) {
	if f.dehydrateState == nil {
		return value, nil
	}

	return f.dehydrateState(ctx, value)
}

func (f *fieldBase[Self]) flat(value any) any { return value }

func (f *fieldBase[Self]) resolve(ctx context.Context, state FormState) (resolvedField, error) {
	var err error

	where := whereOf(ctx)
	resolved := resolvedField{path: where.path, hooks: where.hooks || f.afterUpdated != nil}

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

func (f *fieldBase[Self]) afterStateUpdatedHook() func(ctx *Context) error {
	return f.afterUpdated
}

func (f *fieldBase[Self]) liveUpdates() *liveConfig { return f.live }

func (f *fieldBase[Self]) partialRender() []string {
	if !f.partialSelf && len(f.partialComponents) == 0 {
		return nil
	}

	keys := slices.Clone(f.partialComponents)
	if f.partialSelf && !slices.Contains(keys, f.fieldKey()) {
		keys = slices.Insert(keys, 0, f.fieldKey())
	}

	return keys
}

// hasHook returns the afterStateUpdated prop of a field with the shared
// settings resolved: whether it has a hook the user can trigger.
func (f *fieldBase[Self]) hasHook(resolved resolvedField) bool {
	return resolved.hooks && !resolved.disabled
}

// liveProp returns the live prop of a field with the shared settings
// resolved: how it sends its changes at once, or nil when they wait for the
// next request.
func (f *fieldBase[Self]) liveProp(resolved resolvedField) *liveConfig {
	if resolved.disabled {
		return nil
	}

	return f.live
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
