package filament

import (
	"strings"
	"unicode"
	"unicode/utf8"
)

// Fields and entries use the last segment of their name as the label, so
// `account.owner_id` becomes "Owner id" and `siteName` becomes "Site name".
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

// Keep leading acronyms like "URL" and "VAT number" intact.
func lcfirstPreservingAcronyms(value string) string {
	_, size := utf8.DecodeRuneInString(value)
	if second, _ := utf8.DecodeRuneInString(value[size:]); unicode.IsUpper(second) || unicode.Is(unicode.Other_Uppercase, second) {
		return value
	}

	return changeFirst(value, unicode.ToLower)
}

func changeFirst(text string, change func(rune) rune) string {
	first, size := utf8.DecodeRuneInString(text)
	if size == 0 {
		return text
	}

	return string(change(first)) + text[size:]
}
