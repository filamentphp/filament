package filament

import "fmt"

// Alignment positions an entry's content or a repeater's add button.
type Alignment string

const (
	// AlignmentStart is the start of the line, as by default.
	AlignmentStart Alignment = "start"
	// AlignmentCenter is the middle.
	AlignmentCenter Alignment = "center"
	// AlignmentEnd is the end of the line.
	AlignmentEnd Alignment = "end"
)

// AlignmentProp validates the alignment, including every possible expression result.
func AlignmentProp(ctx *Context, setting Prop[Alignment]) (any, error) {
	check := func(value any) (any, error) {
		switch value {
		case string(AlignmentStart), string(AlignmentCenter), string(AlignmentEnd):
			return value, nil
		}

		return nil, fmt.Errorf("filament: unsupported alignment [%v]", value)
	}

	if setting.expr != nil {
		expression, err := setting.expr.mapResults(check)
		setting.expr = expression

		return setting, err
	}

	alignment, err := setting.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return check(string(alignment))
}
