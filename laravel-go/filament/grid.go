package filament

import (
	"errors"
	"fmt"
	"maps"
	"slices"
)

// WithoutBreakpoint removes an earlier count, span, start or order at one
// breakpoint, including a value supplied by an expression.
type WithoutBreakpoint string

// NullableColumns sets counts, starts or orders. A nil value clears the breakpoint.
type NullableColumns map[string]*int

// NullableColumnSpans sets spans. A nil value clears the breakpoint.
type NullableColumnSpans map[string]*ColumnSpan

// ColumnCallbacks resolves individual counts, starts or orders. A callback may
// return nil to clear its breakpoint. A later declaration at that breakpoint
// replaces the callback without running it.
type ColumnCallbacks map[string]func(ctx *Context) (*int, error)

// ColumnSpanCallbacks resolves individual spans, as [ColumnCallbacks] does for counts.
type ColumnSpanCallbacks map[string]func(ctx *Context) (*ColumnSpan, error)

type gridNumberSetting interface {
	int | WithoutBreakpoint | func(*Context) (int, error) | func(*Context) (*int, error) | Expression[int] | Expression[*int]
}

// ColumnSetting accepts the same declarations as [Schema.Columns].
type ColumnSetting interface{ columnSetting }

type columnSetting interface {
	gridNumberSetting | Columns | NullableColumns | ColumnCallbacks |
		func(*Context) (Columns, error) | func(*Context) (NullableColumns, error) | Expression[Columns] | Expression[NullableColumns]
}

type spanSetting interface {
	gridNumberSetting | ColumnSpan | ColumnSpans | NullableColumnSpans | ColumnSpanCallbacks |
		func(*Context) (ColumnSpan, error) | func(*Context) (*ColumnSpan, error) | func(*Context) (ColumnSpans, error) | func(*Context) (NullableColumnSpans, error) |
		Expression[ColumnSpan] | Expression[*ColumnSpan] | Expression[ColumnSpans] | Expression[NullableColumnSpans]
}

// Keep declarations in order: a browser rule may supply different breakpoints
// in each branch, and subsequent declarations override just the keys they set.
type gridSetting []gridDeclaration

type gridDeclaration struct {
	Prop[map[string]any]
	breakpoint string
}

func (g gridSetting) add(name string, value any) gridSetting {
	var setting Prop[map[string]any]
	switch value := value.(type) {
	case ColumnCallbacks:
		return withGridCallbacks(g, name, value)
	case ColumnSpanCallbacks:
		return withGridCallbacks(g, name, value)
	case func(*Context) (int, error):
		setting = gridCallback(name, value)
	case func(*Context) (*int, error):
		setting = gridCallback(name, value)
	case func(*Context) (Columns, error):
		setting = gridCallback(name, value)
	case func(*Context) (NullableColumns, error):
		setting = gridCallback(name, value)
	case func(*Context) (ColumnSpan, error):
		setting = gridCallback(name, value)
	case func(*Context) (*ColumnSpan, error):
		setting = gridCallback(name, value)
	case func(*Context) (ColumnSpans, error):
		setting = gridCallback(name, value)
	case func(*Context) (NullableColumnSpans, error):
		setting = gridCallback(name, value)
	case Expression[int]:
		setting = gridExpression(name, value)
	case Expression[*int]:
		setting = gridExpression(name, value)
	case Expression[Columns]:
		setting = gridExpression(name, value)
	case Expression[NullableColumns]:
		setting = gridExpression(name, value)
	case Expression[ColumnSpan]:
		setting = gridExpression(name, value)
	case Expression[*ColumnSpan]:
		setting = gridExpression(name, value)
	case Expression[ColumnSpans]:
		setting = gridExpression(name, value)
	case Expression[NullableColumnSpans]:
		setting = gridExpression(name, value)
	default:
		values, err := gridValues(name, value)
		if err != nil {
			panic(err)
		}

		return append(withoutGridKeys(g, values), gridDeclaration{Prop: fixed(values)})
	}

	return append(slices.Clip(g), gridDeclaration{Prop: setting})
}

func withoutGridKeys[T any](g gridSetting, values map[string]T) gridSetting {
	settings := make(gridSetting, 0, len(g)+len(values))
	for _, setting := range g {
		if _, replaced := values[setting.breakpoint]; replaced {
			continue
		}
		if previous, fixed := setting.Value(); fixed {
			remaining := maps.Clone(previous)
			for key := range values {
				delete(remaining, key)
			}
			if len(remaining) == 0 {
				continue
			}
			setting.value = remaining
		}
		settings = append(settings, setting)
	}

	return settings
}

func withGridCallbacks[T int | ColumnSpan](g gridSetting, name string, callbacks map[string]func(*Context) (*T, error)) gridSetting {
	if err := checkBreakpoints(callbacks); err != nil {
		panic(err)
	}
	settings := withoutGridKeys(g, callbacks)
	for _, breakpoint := range slices.Sorted(maps.Keys(callbacks)) {
		callback := callbacks[breakpoint]
		if callback == nil {
			panic("filament: a grid callback cannot be nil")
		}
		setting := NewProp[map[string]any](func(ctx *Context) (map[string]any, error) {
			value, err := callback(ctx)
			if err != nil {
				return nil, err
			}

			return normalizeGridValues(name, map[string]any{breakpoint: value})
		})
		settings = append(settings, gridDeclaration{Prop: setting, breakpoint: breakpoint})
	}

	return settings
}

func gridCallback[T any](name string, callback func(*Context) (T, error)) Prop[map[string]any] {
	if callback == nil {
		panic("filament: a grid callback cannot be nil")
	}

	return NewProp[map[string]any](func(ctx *Context) (map[string]any, error) {
		value, err := callback(ctx)
		if err != nil {
			return nil, err
		}

		return gridValues(name, value)
	})
}

func gridExpression[T any](name string, expression Expression[T]) Prop[map[string]any] {
	if expression.node == nil {
		panic("filament: a grid expression cannot be empty")
	}
	if err := expression.mapResults(func(value any) (any, error) {
		return gridValues(name, value)
	}); err != nil {
		panic(err)
	}

	return Prop[map[string]any]{expr: expression.node}
}

func gridValues(name string, value any) (map[string]any, error) {
	values := map[string]any{}
	switch value := value.(type) {
	case WithoutBreakpoint:
		values[string(value)] = nil
	case int, *int, ColumnSpan, *ColumnSpan:
		values["lg"] = value
		if name == "columnSpan" {
			values["default"] = 1
		}
	case Columns:
		values = gridMap(value)
	case NullableColumns:
		values = gridMap(value)
	case ColumnSpans:
		values = gridMap(value)
	case NullableColumnSpans:
		values = gridMap(value)
	}

	return normalizeGridValues(name, values)
}

func gridMap[T any](source map[string]T) map[string]any {
	values := make(map[string]any, len(source))
	for key, value := range source {
		values[key] = value
	}

	return values
}

func normalizeGridValues(name string, values map[string]any) (map[string]any, error) {
	if err := checkBreakpoints(values); err != nil {
		return nil, err
	}
	for breakpoint, value := range values {
		switch pointer := value.(type) {
		case *int:
			value = nil
			if pointer != nil {
				value = *pointer
			}
		case *ColumnSpan:
			value = nil
			if pointer != nil {
				value = *pointer
			}
		}
		if span, ok := value.(ColumnSpan); ok {
			value = span.Count
			if span.Full {
				if span.Count != 0 {
					return nil, errors.New("filament: a full column span cannot also set a count")
				}
				value = "full"
			}
		}
		if count, ok := value.(int); ok && name != "columnOrder" && count < 1 {
			return nil, fmt.Errorf("filament: %s at %q must be positive", name, breakpoint)
		}
		values[breakpoint] = value
	}

	return values, nil
}

func (g gridSetting) hasCallback() bool {
	return slices.ContainsFunc(g, gridDeclaration.hasCallback)
}

func (g gridSetting) resolve(ctx *Context) (any, error) {
	if len(g) == 0 {
		return nil, nil
	}
	var parts []any
	var values map[string]any
	for _, setting := range g {
		if expression := setting.exprAt(ctx.where.container); expression != nil {
			if len(values) > 0 {
				parts = append(parts, gridPart(values))
				values = nil
			}
			parts = append(parts, expression)

			continue
		}
		resolved, err := setting.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if values == nil {
			values = make(map[string]any, len(resolved))
		}
		maps.Copy(values, resolved)
	}
	if len(parts) == 0 {
		maps.DeleteFunc(values, func(_ string, value any) bool { return value == nil })
		if len(values) == 0 {
			return nil, nil
		}

		return values, nil
	}
	if len(values) > 0 {
		parts = append(parts, gridPart(values))
	}

	return parts, nil
}

// A literal expression can clear a breakpoint set by an earlier browser rule.
func gridPart(values map[string]any) any {
	for _, value := range values {
		if value == nil {
			return &expressionNode{op: "value", value: values}
		}
	}

	return values
}

type gridPlacement struct {
	span, start, order gridSetting
	container          Prop[bool]
}

func (g gridPlacement) hasCallbacks() bool {
	return g.span.hasCallback() || g.start.hasCallback() || g.order.hasCallback() || g.container.hasCallback()
}

type wireGridPlacement struct {
	ColumnSpan    any  `json:"columnSpan,omitempty"`
	ColumnStart   any  `json:"columnStart,omitempty"`
	ColumnOrder   any  `json:"columnOrder,omitempty"`
	GridContainer bool `json:"gridContainer,omitzero"`
}

func (g gridPlacement) resolve(ctx *Context) (wireGridPlacement, error) {
	var placement wireGridPlacement
	var err error
	if placement.ColumnSpan, err = g.span.resolve(ctx); err != nil {
		return wireGridPlacement{}, err
	}
	if placement.ColumnStart, err = g.start.resolve(ctx); err != nil {
		return wireGridPlacement{}, err
	}
	if placement.ColumnOrder, err = g.order.resolve(ctx); err != nil {
		return wireGridPlacement{}, err
	}
	placement.GridContainer, err = g.container.Resolve(ctx)

	return placement, err
}
