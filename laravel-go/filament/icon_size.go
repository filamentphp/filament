package filament

import "fmt"

// IconSize is the size of an icon.
type IconSize string

const (
	// IconSizeExtraSmall is the `xs` size.
	IconSizeExtraSmall IconSize = "xs"
	// IconSizeSmall is the `sm` size.
	IconSizeSmall IconSize = "sm"
	// IconSizeMedium is the `md` size.
	IconSizeMedium IconSize = "md"
	// IconSizeLarge is the `lg` size.
	IconSizeLarge IconSize = "lg"
	// IconSizeExtraLarge is the `xl` size.
	IconSizeExtraLarge IconSize = "xl"
	// IconSizeTwoExtraLarge is the `2xl` size.
	IconSizeTwoExtraLarge IconSize = "2xl"
)

// IconSizeProp validates the icon size of a component, such as "section",
// against the sizes it can draw, including every possible expression result.
// An empty size is sent as null, so the component uses its default.
func IconSizeProp(ctx *Context, setting Prop[IconSize], component string, sizes ...IconSize) (any, error) {
	check := func(value any) (any, error) {
		if value == nil || value == "" {
			return nil, nil
		}
		for _, size := range sizes {
			if value == string(size) {
				return value, nil
			}
		}

		return nil, fmt.Errorf("filament: unsupported %s icon size [%q]", component, value)
	}

	if setting.expr != nil {
		expression, err := setting.expr.mapResults(check)

		// Resolving the expression as `IconSize` would turn null back into an empty string.
		return Prop[any]{expr: expression}, err
	}

	size, err := setting.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return check(string(size))
}
