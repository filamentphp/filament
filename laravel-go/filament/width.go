package filament

// Width is a maximum width on Tailwind's scale, such as a modal's or a dropdown's.
type Width string

const (
	// WidthThreeExtraSmall is the `3xs` width.
	WidthThreeExtraSmall Width = "3xs"
	// WidthTwoExtraSmall is the `2xs` width.
	WidthTwoExtraSmall Width = "2xs"
	// WidthExtraSmall is the `xs` width.
	WidthExtraSmall Width = "xs"
	// WidthSmall is the `sm` width.
	WidthSmall Width = "sm"
	// WidthMedium is the `md` width.
	WidthMedium Width = "md"
	// WidthLarge is the `lg` width.
	WidthLarge Width = "lg"
	// WidthExtraLarge is the `xl` width.
	WidthExtraLarge Width = "xl"
	// WidthTwoExtraLarge is the `2xl` width.
	WidthTwoExtraLarge Width = "2xl"
	// WidthThreeExtraLarge is the `3xl` width.
	WidthThreeExtraLarge Width = "3xl"
	// WidthFourExtraLarge is the `4xl` width.
	WidthFourExtraLarge Width = "4xl"
	// WidthFiveExtraLarge is the `5xl` width.
	WidthFiveExtraLarge Width = "5xl"
	// WidthSixExtraLarge is the `6xl` width.
	WidthSixExtraLarge Width = "6xl"
	// WidthSevenExtraLarge is the `7xl` width.
	WidthSevenExtraLarge Width = "7xl"
	// WidthNone is the `none` width.
	WidthNone Width = "none"
	// WidthFull is the `full` width.
	WidthFull Width = "full"
	// WidthMinContent is the `min` width.
	WidthMinContent Width = "min"
	// WidthMaxContent is the `max` width.
	WidthMaxContent Width = "max"
	// WidthFitContent is the `fit` width.
	WidthFitContent Width = "fit"
	// WidthProse is the `prose` width.
	WidthProse Width = "prose"
	// WidthContainer is the `container` width.
	WidthContainer Width = "container"
	// WidthScreenSmall is the `screen-sm` width.
	WidthScreenSmall Width = "screen-sm"
	// WidthScreenMedium is the `screen-md` width.
	WidthScreenMedium Width = "screen-md"
	// WidthScreenLarge is the `screen-lg` width.
	WidthScreenLarge Width = "screen-lg"
	// WidthScreenExtraLarge is the `screen-xl` width.
	WidthScreenExtraLarge Width = "screen-xl"
	// WidthScreenTwoExtraLarge is the `screen-2xl` width.
	WidthScreenTwoExtraLarge Width = "screen-2xl"
	// WidthScreen is the `screen` width.
	WidthScreen Width = "screen"
)

var widths = []Width{
	WidthThreeExtraSmall, WidthTwoExtraSmall, WidthExtraSmall, WidthSmall, WidthMedium, WidthLarge,
	WidthExtraLarge, WidthTwoExtraLarge, WidthThreeExtraLarge, WidthFourExtraLarge, WidthFiveExtraLarge,
	WidthSixExtraLarge, WidthSevenExtraLarge, WidthNone, WidthFull, WidthMinContent, WidthMaxContent,
	WidthFitContent, WidthProse, WidthContainer, WidthScreenSmall, WidthScreenMedium, WidthScreenLarge,
	WidthScreenExtraLarge, WidthScreenTwoExtraLarge, WidthScreen,
}

// WidthProp checks width values, including every expression branch, and
// falls back to the calculated width when the setting is empty.
func WidthProp(ctx *Context, setting Prop[Width], fallback Width) (any, error) {
	choice, err := OptionalChoiceProp(ctx, setting, "", "width", widths...)
	if err != nil {
		return nil, err
	}
	width := choice.(Prop[Width])
	if width.value == "" {
		width.value = fallback
		width.omitted = false
	}

	return MapProp(width, func(value Width) any {
		if value == "" {
			return nil
		}

		return value
	}), nil
}
