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
	// AlignmentLeft is the left, whatever the text direction.
	AlignmentLeft Alignment = "left"
	// AlignmentRight is the right, whatever the text direction.
	AlignmentRight Alignment = "right"
	// AlignmentJustify stretches the content to fill the line.
	AlignmentJustify Alignment = "justify"
	// AlignmentBetween spreads the content across the line, with the space between.
	AlignmentBetween Alignment = "between"
)

// AlignmentProp validates the alignment, including every possible expression result.
func AlignmentProp(ctx *Context, setting Prop[Alignment]) (any, error) {
	check := func(value any) (any, error) {
		switch value {
		case string(AlignmentStart), string(AlignmentLeft), string(AlignmentCenter), string(AlignmentEnd), string(AlignmentRight), string(AlignmentJustify), string(AlignmentBetween):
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

// VerticalAlignment positions a table column's cells vertically.
type VerticalAlignment string

const (
	// VerticalAlignmentStart is the top, as by default.
	VerticalAlignmentStart VerticalAlignment = "start"
	// VerticalAlignmentCenter is the middle.
	VerticalAlignmentCenter VerticalAlignment = "center"
	// VerticalAlignmentEnd is the bottom.
	VerticalAlignmentEnd VerticalAlignment = "end"
)
