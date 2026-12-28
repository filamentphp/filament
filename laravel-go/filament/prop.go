package filament

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
)

// Prop is a setting of a component: a fixed value, a callback that works it
// out from the [Context], or an [Expression] that both the server and the browser
// work out from the form's state. Filament's own settings are Props, and so
// are a custom field's or component's, made with [NewProp], so their setters
// take what Filament's own do. Put one in the map that a field's Props or a
// component's Render returns, and the form sends its value, and an Expression for
// the browser to follow, as the prop of that name. The zero Prop is the zero
// T.
type Prop[T any] struct {
	value               T
	using               func(ctx *Context) (T, error)
	expr                *expressionNode
	fallbackTranslation string
	// mapValue converts the value the server sends, for [MapProp].
	mapValue func(T) any
	// resolved is whether value was already worked out from a setting, for
	// [ResolvedProp], so only the browser follows expr.
	resolved bool
	// omitted leaves the prop out for [OptionalProp], still sending expr.
	omitted bool
}

// NewProp returns the setting value: a T, a func(*Context) (T, error), or an
// [Expression][T]. A setter checks which it takes with a type constraint.
// For example, add a setter to the Rating field shown in [Field]:
//
//	import "github.com/filamentphp/filament-laravel-go"
//
//	func (r *Rating) Stars[V int | func(ctx *filament.Context) (int, error) | filament.Expression[int]](stars V) *Rating {
//		r.stars = filament.NewProp[int](stars)
//
//		return r
//	}
//
// It panics for any other value, and for a nil callback.
func NewProp[T any](value any) Prop[T] {
	switch value := value.(type) {
	case fields.TranslatedSetting:
		setting := value.Setting.(Prop[T])
		setting.fallbackTranslation = value.Key

		return setting
	case func(ctx *Context) (T, error):
		if value == nil {
			var zero T

			panic(fmt.Sprintf("filament: a %T setting takes a callback, not a nil func(*filament.Context) (%T, error)", zero, zero))
		}

		return Prop[T]{using: value}
	case Expression[T]:
		return Prop[T]{expr: value.node}
	case T:
		return fixed(value)
	}

	var zero T

	panic(fmt.Sprintf("filament: a %T setting takes a %T, a func(*filament.Context) (%T, error) or a filament.Expression[%T], not a %T", zero, zero, zero, zero, value))
}

// Value returns the fixed value, and whether the setting has one rather than
// a callback or an Expression, such as for a field's Validate, which run without a
// request.
func (p Prop[T]) Value() (T, bool) { return p.value, !p.dynamic() }

// Resolve returns the setting for the request and the form's state in
// ctx. A callback gets its own copy of the values.
func (p Prop[T]) Resolve(ctx *Context) (T, error) {
	return p.resolve(ctx, ctx.State)
}

// MapProp returns setting as a prop whose value mapValue converts, such as
// an empty text to nil, to put in the map of props a field's Props or a
// component's Render returns. The browser receives an [Expression]'s result
// without mapValue, so keep to conversions its React component makes
// itself, such as reading an empty text as none, and change the setting
// itself for others, as [OrIfBlank] does.
func MapProp[T any](setting Prop[T], mapValue func(T) any) any {
	setting.mapValue = mapValue

	return setting
}

// ResolvedProp returns value, which a field or component already worked out
// from setting, such as a select's options, to put in the map of props its
// Props or Render returns, so the browser follows setting's [Expression].
func ResolvedProp[T any](value T, setting Prop[T]) any {
	return Prop[T]{value: value, expr: setting.expr, resolved: true}
}

// OptionalProp returns value, which a component already worked out from
// setting, like [ResolvedProp], but leaves the prop out when value is
// fallback, the value the browser assumes without it. The browser still
// follows setting's [Expression].
func OptionalProp[T comparable](value T, setting Prop[T], fallback T) any {
	return Prop[T]{value: value, expr: setting.expr, resolved: true, omitted: value == fallback}
}

// OptionalChoiceProp checks that setting is empty or one of allowed,
// including every possible [Expression] result, like [TextSizeProp], and then
// works like [OptionalProp]: the prop is left out when its value is empty or
// fallback. A text entry's font family is one such setting.
func OptionalChoiceProp[T ~string](ctx *Context, setting Prop[T], fallback T, description string, allowed ...T) (any, error) {
	check := func(value any) (any, error) {
		if text, ok := value.(string); value == nil || ok && (text == "" || slices.Contains(allowed, T(text))) {
			return value, nil
		}

		return nil, fmt.Errorf("filament: unsupported %s [%v]", description, value)
	}

	if setting.expr != nil {
		expression, err := setting.expr.mapResults(check)
		if err != nil {
			return nil, err
		}
		setting.expr = expression
	}

	value, err := setting.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if _, err := check(string(value)); err != nil {
		return nil, err
	}

	return Prop[T]{value: value, expr: setting.expr, resolved: true, omitted: value == "" || value == fallback}, nil
}

// OrIfBlank returns setting with fallback when its text is blank (empty or
// only whitespace), on the server and in the browser alike, such as a
// repeater's add label that falls back to one made from the field's label.
func OrIfBlank(setting Prop[string], fallback string) Prop[string] {
	or := func(text string) string {
		if strings.TrimSpace(text) == "" {
			return fallback
		}

		return text
	}

	switch {
	case setting.expr != nil:
		return Prop[string]{expr: &expressionNode{op: "if", args: []*expressionNode{
			{op: "filled", args: []*expressionNode{setting.expr}}, setting.expr, literal(fallback),
		}}}
	case setting.using != nil:
		return Prop[string]{using: func(ctx *Context) (string, error) {
			text, err := setting.using(ctx)

			return or(text), err
		}}
	}

	return fixed(or(setting.value))
}

func fixed[T any](value T) Prop[T] { return Prop[T]{value: value} }

func isBlank(setting Prop[string]) Prop[bool] {
	switch {
	case setting.expr != nil:
		return NewProp[bool](Operand{setting.expr}.IsBlank())
	case setting.using != nil:
		return Prop[bool]{using: func(ctx *Context) (bool, error) {
			text, err := setting.using(ctx)

			return strings.TrimSpace(text) == "", err
		}}
	}

	return fixed(strings.TrimSpace(setting.value) == "")
}

// besideItems returns a field's setting for a component in its items, which
// still resolves beside the field.
func besideItems[T any](setting Prop[T]) Prop[T] {
	switch {
	case setting.expr != nil:
		setting.expr = setting.expr.mapPaths(func(path string) string {
			if strings.HasPrefix(path, "/") {
				return path
			}

			// One level for the item's key and one for the field's name.
			return "../../" + path
		})
	case setting.using != nil:
		using := setting.using
		setting.using = func(ctx *Context) (T, error) {
			return using(ctx.where.tree.contextFor(ctx, ctx.repeater.index, ctx.State))
		}
	}

	return setting
}

// not returns the opposite setting, for Visible.
func not(setting Prop[bool]) Prop[bool] {
	switch {
	case setting.expr != nil:
		return Prop[bool]{expr: Expression[bool]{setting.expr}.Not().node}
	case setting.using != nil:
		return Prop[bool]{using: func(ctx *Context) (bool, error) {
			shown, err := setting.using(ctx)

			return !shown, err
		}}
	}

	return fixed(!setting.value)
}

// resolve returns the value for state. A callback gets its own copy of it.
func (p Prop[T]) resolve(ctx context.Context, state *FormState) (T, error) {
	if p.fallbackTranslation != "" {
		return p.localized(ctx).resolve(ctx, state)
	}
	switch {
	case p.resolved:
	case p.using != nil:
		if ctx.Value(itemTemplateKey{}) != nil {
			var zero T

			return zero, errors.New("filament: item templates cannot evaluate callbacks")
		}

		return p.using(newContext(ctx, state))
	case p.expr != nil:
		return result[T](p.expr.evaluate(at(ctx, whereOf(ctx), state)))
	}

	return p.value, nil
}

// dynamic reports whether the setting depends on the request or the form's
// state, rather than being fixed.
func (p Prop[T]) dynamic() bool {
	return p.using != nil || p.expr != nil || p.fallbackTranslation != ""
}

func (p Prop[T]) hasCallback() bool { return p.using != nil }

// HasCallbacks reports whether any setting needs the server rather than a
// fixed value or a browser expression, without evaluating it.
func HasCallbacks(settings ...interface{ hasCallback() bool }) bool {
	for _, setting := range settings {
		if setting.hasCallback() {
			return true
		}
		if options, ok := setting.(Prop[[]SelectOption]); ok && (slices.ContainsFunc(options.value, needsOptionContext) || options.expr != nil && options.expr.needsOptionContext()) {
			return true
		}
	}

	return false
}

// PrepareProps returns a component method result with resolved props and,
// when present, their browser expressions. As in [Renderer.Render], each
// [Prop] reads from the component's state scope and expressions sent to the
// browser use absolute state paths.
func PrepareProps(ctx *Context, props map[string]any) (map[string]any, error) {
	resolved, expressions, err := resolveProps(ctx, props)
	if err != nil {
		return nil, err
	}
	if resolved == nil {
		resolved = map[string]any{}
	}
	result := map[string]any{"props": resolved}
	if len(expressions) > 0 {
		result["expressions"] = expressions
	}

	return result, nil
}

// exprAt returns the setting's Expression with absolute state paths, for a
// component in the container with the state path levels container, or nil.
func (p Prop[T]) exprAt(container []string) *expressionNode {
	if p.expr == nil {
		return nil
	}

	return p.expr.absolute(container)
}

// resolveProp returns the value the browser receives for the state in ctx,
// and the Expression it follows, with absolute state paths, or nil.
func (p Prop[T]) resolveProp(ctx *Context) (any, *expressionNode, error) {
	p = p.localized(ctx)
	value, err := p.resolve(ctx, ctx.State)
	if err != nil {
		return nil, nil, err
	}
	if _, ok := any(value).([]SelectOption); ok && p.expr != nil {
		p.expr, err = p.expr.mapResults(func(result any) (any, error) {
			if options, ok := result.([]SelectOption); ok {
				return resolveSelectOptions(ctx, options), nil
			}

			return result, nil
		})
		if err != nil {
			return nil, nil, err
		}
	}

	if p.omitted {
		return omittedProp{}, p.exprAt(ctx.where.container), nil
	}

	if p.mapValue != nil {
		return p.mapValue(value), p.exprAt(ctx.where.container), nil
	}

	return value, p.exprAt(ctx.where.container), nil
}

func (p Prop[T]) localized(ctx context.Context) Prop[T] {
	if p.fallbackTranslation == "" {
		return p
	}
	key := p.fallbackTranslation
	p.fallbackTranslation = ""

	return any(OrIfBlank(any(p).(Prop[string]), localization.Get(ctx, key))).(Prop[T])
}

// omittedProp is the resolved value of a prop that the browser doesn't receive.
type omittedProp struct{}

// anyProp is a [Prop] of any type, as the props a component returns hold
// it, since a type switch can't name a generic type.
type anyProp interface {
	resolveProp(ctx *Context) (any, *expressionNode, error)
}

// resolveProps returns a copy of props with each [Prop] replaced by its
// value for the state in ctx, leaving props as the component keeps it, and
// the Expressions of those the browser follows, by prop name.
func resolveProps(ctx *Context, props map[string]any) (map[string]any, map[string]*expressionNode, error) {
	var exprs map[string]*expressionNode

	props = maps.Clone(props)

	for name, value := range props {
		setting, ok := value.(anyProp)
		if !ok {
			continue
		}

		resolved, expr, err := setting.resolveProp(ctx)
		if err != nil {
			return nil, nil, err
		}

		if _, omitted := resolved.(omittedProp); omitted {
			delete(props, name)
		} else {
			props[name] = resolved
		}

		if expr != nil {
			exprs = withExpr(exprs, name, expr)
		}
	}

	return props, exprs, nil
}

func withExpr(exprs map[string]*expressionNode, name string, expr *expressionNode) map[string]*expressionNode {
	if exprs == nil {
		exprs = map[string]*expressionNode{}
	}

	exprs[name] = expr

	return exprs
}
