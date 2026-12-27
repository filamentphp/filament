package filament

import "fmt"

// TextSize is the font size of text, such as a schema text or a list's bullets.
type TextSize string

const (
	// TextSizeExtraSmall is extra small text.
	TextSizeExtraSmall TextSize = "xs"
	// TextSizeSmall is small text.
	TextSizeSmall TextSize = "sm"
	// TextSizeMedium is medium text.
	TextSizeMedium TextSize = "md"
	// TextSizeLarge is large text.
	TextSizeLarge TextSize = "lg"
	// TextSizeExtraLarge is extra large text.
	TextSizeExtraLarge TextSize = "xl"
)

// TextSizeProp validates the text size, including every possible expression result.
func TextSizeProp(ctx *Context, setting Prop[TextSize]) (any, error) {
	check := func(value any) (any, error) {
		switch value {
		case string(TextSizeExtraSmall), string(TextSizeSmall), string(TextSizeMedium), string(TextSizeLarge), string(TextSizeExtraLarge):
			return value, nil
		}

		return nil, fmt.Errorf("filament: unsupported text size [%q]", value)
	}

	if setting.expr != nil {
		expression, err := setting.expr.mapResults(check)
		setting.expr = expression

		return setting, err
	}

	size, err := setting.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return check(string(size))
}
