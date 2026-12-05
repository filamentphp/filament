package filament

import (
	"context"
	"encoding/json"
	"strconv"
	"strings"
	"unicode"
	"unicode/utf8"
)

// field is a component whose value a form submits.
type field interface {
	Component
	fieldName() string
	isDisabled() bool
	defaultValue() any
	// hydrate converts a value that [Form.WithFill] loaded, decoded with
	// `json.Number` for numbers, to the type the frontend sends.
	hydrate(value any) any
	// dehydrate returns the value the submit handler receives.
	dehydrate(value any) any
	// validate returns the validation message for value, or "" when it's valid.
	validate(ctx context.Context, value any, state FormState) (string, error)
	// afterStateUpdatedHook returns the hook that every field's
	// WithAfterStateUpdated sets, or nil.
	afterStateUpdatedHook() func(ctx *Context) error
}

// fieldBase holds what every field has, whatever its type, and the setters
// for it. Each field embeds it with itself as Self, so the setters return the
// field and chain with its own: NewTextInput("title").WithLabel("Title").Email().
type fieldBase[Self any] struct {
	self         Self
	name         string
	label        string
	helperText   string
	required     bool
	disabled     bool
	afterUpdated func(ctx *Context) error
}

// newFieldBase returns the base of the field self for the form value name.
// Until WithLabel sets one, its label comes from the name, as in Filament
// PHP: `owner_id` is labelled "Owner id".
func newFieldBase[Self any](self Self, name string) fieldBase[Self] {
	return fieldBase[Self]{self: self, name: name, label: defaultLabel(name)}
}

// WithLabel sets the label shown above the field.
func (f *fieldBase[Self]) WithLabel(label string) Self {
	f.label = label

	return f.self
}

// WithHelperText sets the text shown under the field.
func (f *fieldBase[Self]) WithHelperText(text string) Self {
	f.helperText = text

	return f.self
}

// Required requires a value.
func (f *fieldBase[Self]) Required() Self {
	f.required = true

	return f.self
}

// Disabled stops the user changing the value. The form doesn't submit it.
func (f *fieldBase[Self]) Disabled() Self {
	f.disabled = true

	return f.self
}

// WithAfterStateUpdated runs hook on the server each time the user changes
// the field, such as to fill a slug from a title. It reads and sets the form's
// values in ctx.State, such as ctx.State.Set("slug", slug). The browser
// receives the enabled fields whose values changed, and sets each one the
// user hasn't changed again while the hook ran. The form doesn't render again.
//
// ctx.State comes from the browser without validation, so authorize the user
// with ctx before querying with it.
func (f *fieldBase[Self]) WithAfterStateUpdated(hook func(ctx *Context) error) Self {
	f.afterUpdated = hook

	return f.self
}

func (f *fieldBase[Self]) fieldName() string { return f.name }

func (f *fieldBase[Self]) isDisabled() bool { return f.disabled }

func (f *fieldBase[Self]) afterStateUpdatedHook() func(ctx *Context) error {
	return f.afterUpdated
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
