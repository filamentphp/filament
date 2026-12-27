package filament

import "fmt"

// FontWeight is the font weight of text, such as a schema text.
type FontWeight string

const (
	// FontWeightThin is thin weight.
	FontWeightThin FontWeight = "thin"
	// FontWeightExtraLight is extra light weight.
	FontWeightExtraLight FontWeight = "extralight"
	// FontWeightLight is light weight.
	FontWeightLight FontWeight = "light"
	// FontWeightNormal is normal weight.
	FontWeightNormal FontWeight = "normal"
	// FontWeightMedium is medium weight.
	FontWeightMedium FontWeight = "medium"
	// FontWeightSemiBold is semibold weight.
	FontWeightSemiBold FontWeight = "semibold"
	// FontWeightBold is bold weight.
	FontWeightBold FontWeight = "bold"
	// FontWeightExtraBold is extra bold weight.
	FontWeightExtraBold FontWeight = "extrabold"
	// FontWeightBlack is black weight, the heaviest.
	FontWeightBlack FontWeight = "black"
)

// FontWeightProp validates the font weight, including every possible expression result.
func FontWeightProp(ctx *Context, setting Prop[FontWeight]) (any, error) {
	check := func(value any) (any, error) {
		switch value {
		case string(FontWeightThin), string(FontWeightExtraLight), string(FontWeightLight),
			string(FontWeightNormal), string(FontWeightMedium), string(FontWeightSemiBold),
			string(FontWeightBold), string(FontWeightExtraBold), string(FontWeightBlack):
			return value, nil
		}

		return nil, fmt.Errorf("filament: unsupported font weight [%q]", value)
	}

	if setting.expr != nil {
		expression, err := setting.expr.mapResults(check)
		setting.expr = expression

		return setting, err
	}

	weight, err := setting.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return check(string(weight))
}
