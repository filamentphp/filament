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
