package filament

import (
	"fmt"
	"slices"
)

// FlexComponent arranges its schema in a flexible row from a breakpoint.
type FlexComponent struct {
	ComponentBase[*FlexComponent]
	tableToolbar      bool
	from              Prop[Breakpoint]
	alignment         Prop[Alignment]
	verticalAlignment Prop[VerticalAlignment]
}

// NewFlex accepts ordinary schema content, including server callbacks.
func NewFlex[V SchemaContent](schema V) *FlexComponent {
	flex := &FlexComponent{}
	flex.ComponentBase = NewComponentBase(flex)
	flex.WithoutFrom().AlignStart().VerticallyAlignStart()

	return flex.Schema(schema)
}

// NewTableToolbar arranges table controls and ordinary components in a row.
func NewTableToolbar(components ...Component) *FlexComponent {
	toolbar := NewFlex(components)
	toolbar.tableToolbar = true

	return toolbar
}

// From sets the breakpoint at which children form a row.
func (f *FlexComponent) From[V Breakpoint | func(ctx *Context) (Breakpoint, error) | Expression[Breakpoint]](breakpoint V) *FlexComponent {
	f.from = NewProp[Breakpoint](breakpoint)

	return f
}

// WithoutFrom restores a row at every viewport width.
func (f *FlexComponent) WithoutFrom() *FlexComponent { return f.From(BreakpointDefault) }

// Alignment positions children along the row.
func (f *FlexComponent) Alignment[V Alignment | func(ctx *Context) (Alignment, error) | Expression[Alignment]](alignment V) *FlexComponent {
	f.alignment = NewProp[Alignment](alignment)

	return f
}

// AlignStart restores start alignment.
func (f *FlexComponent) AlignStart() *FlexComponent { return f.Alignment(AlignmentStart) }

// AlignCenter centers children along the row.
func (f *FlexComponent) AlignCenter() *FlexComponent { return f.Alignment(AlignmentCenter) }

// AlignEnd aligns children to the end of the row.
func (f *FlexComponent) AlignEnd() *FlexComponent { return f.Alignment(AlignmentEnd) }

// AlignBetween distributes free space between children.
func (f *FlexComponent) AlignBetween() *FlexComponent { return f.Alignment(AlignmentBetween) }

// AlignJustify distributes free space between children.
func (f *FlexComponent) AlignJustify() *FlexComponent { return f.Alignment(AlignmentJustify) }

// AlignLeft aligns children to the start of the row.
func (f *FlexComponent) AlignLeft() *FlexComponent { return f.Alignment(AlignmentLeft) }

// AlignRight aligns children to the end of the row.
func (f *FlexComponent) AlignRight() *FlexComponent { return f.Alignment(AlignmentRight) }

// VerticalAlignment positions children across the row.
func (f *FlexComponent) VerticalAlignment[V VerticalAlignment | func(ctx *Context) (VerticalAlignment, error) | Expression[VerticalAlignment]](alignment V) *FlexComponent {
	f.verticalAlignment = NewProp[VerticalAlignment](alignment)

	return f
}

// VerticallyAlignStart restores top alignment.
func (f *FlexComponent) VerticallyAlignStart() *FlexComponent {
	return f.VerticalAlignment(VerticalAlignmentStart)
}

// VerticallyAlignCenter centers children vertically.
func (f *FlexComponent) VerticallyAlignCenter() *FlexComponent {
	return f.VerticalAlignment(VerticalAlignmentCenter)
}

// VerticallyAlignEnd aligns children to the bottom.
func (f *FlexComponent) VerticallyAlignEnd() *FlexComponent {
	return f.VerticalAlignment(VerticalAlignmentEnd)
}

// LocalItemSupport allows settings the browser can resolve for new items.
func (f *FlexComponent) LocalItemSupport() LocalItemSupport {
	if f.tableToolbar || HasCallbacks(f.from, f.alignment, f.verticalAlignment) {
		return LocalItemSupport{}
	}

	return LocalItemSupport{Component: f}
}

// Node returns the layout's type.
func (f *FlexComponent) Node() Node {
	if f.tableToolbar {
		return Node{Type: "table-toolbar"}
	}

	return Node{Type: "flex"}
}

// Render returns validated settings for the current request and form state.
func (f *FlexComponent) Render(ctx *Context) (Node, error) {
	from, err := flexChoiceProp(ctx, f.from, "from", BreakpointDefault, BreakpointSm, BreakpointMd, BreakpointLg, BreakpointXl, BreakpointTwoXl)
	if err != nil {
		return Node{}, err
	}
	alignment, err := AlignmentProp(ctx, f.alignment)
	if err != nil {
		return Node{}, err
	}
	verticalAlignment, err := flexChoiceProp(ctx, f.verticalAlignment, "verticalAlignment", VerticalAlignmentStart, VerticalAlignmentCenter, VerticalAlignmentEnd)
	if err != nil {
		return Node{}, err
	}

	return Node{Type: f.Node().Type, Props: map[string]any{
		"from": from, "alignment": alignment, "verticalAlignment": verticalAlignment,
	}}, nil
}

func flexChoiceProp[T ~string](ctx *Context, setting Prop[T], name string, allowed ...T) (any, error) {
	check := func(value any) (any, error) {
		if text, ok := value.(string); ok && slices.Contains(allowed, T(text)) {
			return value, nil
		}

		return nil, fmt.Errorf("filament: unsupported flex %s [%v]", name, value)
	}
	if setting.expr != nil {
		expression, err := setting.expr.mapResults(check)
		setting.expr = expression

		return setting, err
	}
	value, err := setting.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return check(string(value))
}
