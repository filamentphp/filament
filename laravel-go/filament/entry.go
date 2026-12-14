package filament

import (
	"encoding/json"
	"errors"
	"fmt"
	"math"
	"reflect"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// EntryBase gives a custom entry [ComponentBase] and the settings shared by
// entries. Implement [Component] and [Renderer], adding the entry's own
// settings to the map returned by [EntryBase.EntryProps].
type EntryBase[Self any] struct {
	EntryLabelBase[Self]

	state           *entrySetting
	fallback        entrySetting
	alignment       Prop[Alignment]
	tooltip         Prop[string]
	url             Prop[string]
	openURLInNewTab Prop[bool]
}

// EntryLabelBase shares labels and placeholders with entries that resolve
// their own non-scalar state.
type EntryLabelBase[Self any] struct {
	ComponentBase[Self]

	name        string
	label       Prop[string]
	placeholder Prop[string]
	hiddenLabel Prop[bool]
	inlineLabel *Prop[bool]
}

// NewEntryBase returns the base of the entry self. It panics if a path
// segment or the generated label is blank.
func NewEntryBase[Self any](self Self, name string) EntryBase[Self] {
	return EntryBase[Self]{EntryLabelBase: NewEntryLabelBase(self, name), alignment: fixed(AlignmentStart)}
}

// NewEntryLabelBase derives the entry's default label from its path.
func NewEntryLabelBase[Self any](self Self, name string) EntryLabelBase[Self] {
	validateEntryPath(name)
	label := defaultLabel(name)
	if strings.TrimSpace(label) == "" {
		panic("filament: entry names must generate a nonblank label")
	}

	return EntryLabelBase[Self]{ComponentBase: NewComponentBase(self), name: name, label: fixed(label)}
}

// EntryName returns the entry's declared path relative to its container.
func (e *EntryLabelBase[Self]) EntryName() string { return e.name }

// EntryDisplayItems reads a collection on a map subject, or previews the
// corresponding visible field when [Schema.FromState] is enabled.
func (e *EntryLabelBase[Self]) EntryDisplayItems(ctx *Context) (DisplayItems, error) {
	if ctx.where.entryScope.fromState {
		return ctx.DisplayItemsFromState(e.name)
	}
	if subject, ok := ctx.subjectInstance().(*map[string]any); ok {
		return NewDisplayItems(entrySubjectState(*subject, join(ctx.where.entryScope.subjectPath, e.name)))
	}

	return DisplayItems{}, nil
}

// State overrides the schema's source with text, a number, a bool, nil, a
// callback returning (any, error), or an [Expression]. The browser follows
// the expression unless the default is a callback.
func (e *EntryBase[Self]) State(state any) Self {
	setting := entryProp(state)
	e.state = &setting

	return e.self
}

// Default replaces missing, nil or blank state and takes the same inputs as [EntryBase.State].
// The browser receives all branches of a state rule, including unused defaults.
func (e *EntryBase[Self]) Default(value any) Self {
	e.fallback = entryProp(value)

	return e.self
}

// Label sets the label. Blank text falls back to the entry's name.
func (e *EntryLabelBase[Self]) Label[V string | func(ctx *Context) (string, error) | Expression[string]](label V) Self {
	e.label = OrIfBlank(NewProp[string](label), defaultLabel(e.name))

	return e.self
}

// Placeholder sets the text shown for a missing value, without changing it.
func (e *EntryLabelBase[Self]) Placeholder[V string | func(ctx *Context) (string, error) | Expression[string]](placeholder V) Self {
	e.placeholder = NewProp[string](placeholder)

	return e.self
}

// HiddenLabel visually hides the label.
func (e *EntryLabelBase[Self]) HiddenLabel[V bool | func(ctx *Context) (bool, error) | Expression[bool]](hidden V) Self {
	e.hiddenLabel = NewProp[bool](hidden)

	return e.self
}

// InlineLabel places the label beside the value.
func (e *EntryLabelBase[Self]) InlineLabel[V bool | func(ctx *Context) (bool, error) | Expression[bool]](inline V) Self {
	setting := NewProp[bool](inline)
	e.inlineLabel = &setting

	return e.self
}

// Alignment aligns the content, defaulting to [AlignmentStart].
func (e *EntryBase[Self]) Alignment[V Alignment | func(ctx *Context) (Alignment, error) | Expression[Alignment]](alignment V) Self {
	e.alignment = NewProp[Alignment](alignment)

	return e.self
}

// Tooltip sets supplementary text for the value.
func (e *EntryBase[Self]) Tooltip[V string | func(ctx *Context) (string, error) | Expression[string]](tooltip V) Self {
	e.tooltip = NewProp[string](tooltip)

	return e.self
}

// URL links the value to a trusted destination. Empty text removes the link.
func (e *EntryBase[Self]) URL[V string | func(ctx *Context) (string, error) | Expression[string]](url V) Self {
	e.url = NewProp[string](url)

	return e.self
}

// OpenURLInNewTab sets whether the link opens in a new tab.
func (e *EntryBase[Self]) OpenURLInNewTab[V bool | func(ctx *Context) (bool, error) | Expression[bool]](open V) Self {
	e.openURLInNewTab = NewProp[bool](open)

	return e.self
}

// HasEntryCallbacks reports whether the entry's labels need the server.
func (e *EntryLabelBase[Self]) HasEntryCallbacks() bool {
	return HasCallbacks(e.label, e.placeholder, e.hiddenLabel) || e.inlineLabel != nil && e.inlineLabel.using != nil
}

// HasEntryCallbacks includes the state and fallback, even if the current
// state doesn't need the fallback.
func (e *EntryBase[Self]) HasEntryCallbacks() bool {
	return e.EntryLabelBase.HasEntryCallbacks() || e.state != nil && e.state.using != nil ||
		e.fallback.using != nil || HasCallbacks(e.alignment, e.tooltip, e.url, e.openURLInNewTab)
}

// ResolveState evaluates the state and default in the caller's scope, without
// binding this entry's subject or checking its visibility. Each call evaluates
// the projection again. In presentation callbacks, use [Context.EntryState].
func (e *EntryBase[Self]) ResolveState(ctx *Context) (any, error) {
	scope := *ctx
	scope.where.entryState = nil
	resolved, err := e.resolveState(&scope)

	return resolved.state, err
}

// EntryProps resolves the state once for this render and returns the common
// props. Call it from Render before adding any custom props to the map.
func (e *EntryBase[Self]) EntryProps(ctx *Context) (map[string]any, error) {
	resolved, err := e.resolveState(ctx)
	if err != nil {
		return nil, err
	}
	ctx.where.entryState = resolved.state
	state, err := e.stateProp(resolved)
	if err != nil {
		return nil, err
	}

	alignment, err := AlignmentProp(ctx, e.alignment)
	if err != nil {
		return nil, err
	}

	props := e.EntryLabelProps(ctx)
	props["state"] = state
	props["alignment"] = alignment
	props["tooltip"] = MapProp(e.tooltip, wire.TextOrNull)
	props["url"] = MapProp(e.url, wire.TextOrNull)
	props["openUrlInNewTab"] = e.openURLInNewTab

	return props, nil
}

// EntryLabelProps returns the entry's label and placeholder settings for Render.
func (e *EntryLabelBase[Self]) EntryLabelProps(ctx *Context) map[string]any {
	inlineLabel := fixed(ctx.where.entryScope.inlineLabel)
	if e.inlineLabel != nil {
		inlineLabel = *e.inlineLabel
	}

	return map[string]any{
		"label":       e.label,
		"placeholder": MapProp(e.placeholder, wire.TextOrNull),
		"hiddenLabel": e.hiddenLabel,
		"inlineLabel": inlineLabel,
	}
}

func (e *EntryBase[Self]) entryStatePath(ctx *Context) string {
	// Schema and visibility callbacks run before the set of shown fields is known.
	tree := ctx.where.tree
	scope := ctx.where.entryScope
	if e.state != nil || !scope.fromState || tree == nil {
		return ""
	}

	path := relative(ctx.where.container, nil, e.name)
	if template := tree.template; template != nil {
		// A preview can read a scalar outside the examples. Bind its path
		// without rendering the field or copying its value into the example.
		if _, found := template.paths[path]; found && template.Fields[path] == nil {
			return e.name
		}

		return ""
	}
	fields := tree.fieldsAt(path)
	if len(fields) == 0 || slices.ContainsFunc(fields, func(index int) bool { return tree.entries[index].itemSchema() != nil }) {
		return ""
	}

	return e.name
}

type resolvedEntryState struct {
	state     any
	wireState any
	source    *expressionNode
}

func (e *EntryBase[Self]) resolveState(ctx *Context) (resolvedEntryState, error) {
	scope := ctx.where.entryScope
	var source entrySetting
	var resolved resolvedEntryState
	if e.state != nil {
		source = *e.state
		resolved.source = source.expr
	} else if path := e.entryStatePath(ctx); path != "" {
		resolved.source = State(path).node
		source.value = resolved.source.evaluate(ctx)
		switch source.value.(type) {
		case []any, map[string]any:
			source.value = nil
		}
	} else if ctx.where.tree != nil && ctx.where.tree.template != nil {
		return resolved, errors.New("filament: a local preview needs a matching field in the item template")
	} else if !scope.fromState {
		// Select one scalar without copying the whole subject for every entry.
		if subject, ok := ctx.subjectInstance().(*map[string]any); ok {
			source.value = entrySubjectState(*subject, join(scope.subjectPath, e.name))
		}
	}
	for _, setting := range []entrySetting{source, e.fallback} {
		state, err := setting.resolveState(ctx)
		if err != nil {
			return resolved, err
		}
		wireState, err := e.wireState(state)
		if err != nil {
			return resolved, err
		}
		if wireState != nil {
			resolved.state, resolved.wireState = state, wireState

			break
		}
		// A blank server result lets the browser follow just the default.
		if resolved.source == nil && e.fallback.expr != nil {
			resolved.source = &expressionNode{op: "value"}
		}
	}

	return resolved, nil
}

func (e *EntryBase[Self]) stateProp(resolved resolvedEntryState) (any, error) {
	if resolved.source == nil || e.fallback.using != nil {
		return resolved.wireState, nil
	}

	fallback := e.fallback.expr
	if fallback == nil {
		fallback = &expressionNode{op: "value", value: e.fallback.value}
	}
	source, err := e.wireExpression(resolved.source, e.state)
	if err != nil {
		return nil, err
	}
	fallback, err = e.wireExpression(fallback, &e.fallback)
	if err != nil {
		return nil, err
	}

	return ResolvedProp(resolved.wireState, Prop[any]{expr: operation[any]("entryState", source, fallback).node}), nil
}

func (e *EntryBase[Self]) wireExpression(node *expressionNode, setting *entrySetting) (*expressionNode, error) {
	return node.mapResults(func(value any) (any, error) {
		if setting != nil && setting.decode != nil {
			decoded, err := setting.decode(value)
			if err != nil {
				return nil, err
			}
			value = decoded
		}

		return e.wireState(value)
	})
}

func (e *EntryBase[Self]) wireState(state any) (any, error) {
	wireState, ok := entryWireState(state)
	if !ok {
		return nil, fmt.Errorf("filament: entry %q requires a scalar value or nil, got %T", e.name, state)
	}
	if blank(wireState) {
		return nil, nil
	}

	return wireState, nil
}

// EntryState returns the entry's state after applying the default in presentation
// callbacks, or nil elsewhere. It never includes the placeholder.
func (c *Context) EntryState() any { return cloneValue(c.where.entryState) }

// Read the underlying scalar without invoking custom JSON or string methods.
// Keep large integers exact when the browser decodes the props.
func entryWireState(state any) (any, bool) {
	if number, ok := state.(json.Number); ok {
		if !json.Valid([]byte(number)) {
			return nil, false
		}
		if strings.ContainsAny(number.String(), ".eE") {
			_, err := number.Float64()

			return number, err == nil
		}

		integer, err := number.Int64()
		if errors.Is(err, strconv.ErrRange) || integer < -wire.MaxSafeInteger || integer > wire.MaxSafeInteger {
			return number.String(), true
		}

		return number, err == nil
	}

	scalar := reflect.ValueOf(state)
	switch scalar.Kind() {
	case reflect.Invalid:
		return nil, true
	case reflect.String:
		return scalar.String(), true
	case reflect.Bool:
		return scalar.Bool(), true
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		integer := scalar.Int()
		if integer < -wire.MaxSafeInteger || integer > wire.MaxSafeInteger {
			return strconv.FormatInt(integer, 10), true
		}

		return integer, true
	case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64, reflect.Uintptr:
		integer := scalar.Uint()
		if integer > wire.MaxSafeInteger {
			return strconv.FormatUint(integer, 10), true
		}

		return integer, true
	case reflect.Float32, reflect.Float64:
		value := scalar.Float()
		if math.IsInf(value, 0) || math.IsNaN(value) {
			return nil, false
		}
		if scalar.Kind() == reflect.Float32 {
			return float32(value), true
		}

		return value, true
	}

	return nil, false
}

type entrySetting struct {
	Prop[any]
	decode func(any) (any, error)
}

func (s entrySetting) resolveState(ctx *Context) (any, error) {
	if s.expr != nil {
		return s.decode(s.expr.evaluate(ctx))
	}

	return s.Resolve(ctx)
}

func entryProp(value any) entrySetting {
	switch value := value.(type) {
	case func(*Context) (any, error):
		return entrySetting{Prop: Prop[any]{using: value}}
	case anyExpression:
		return value.entrySetting()
	}

	return entrySetting{Prop: fixed(value)}
}

func validateEntryPath(path string) {
	for segment := range strings.SplitSeq(path, ".") {
		if strings.TrimSpace(segment) == "" {
			panic("filament: entry paths cannot contain blank segments")
		}
	}
}

func entrySubjectState(current any, name string) any {
	for segment := range strings.SplitSeq(name, ".") {
		switch container := current.(type) {
		case map[string]any:
			current = container[segment]
		case []any:
			index, err := strconv.Atoi(segment)
			if err != nil || index < 0 || index >= len(container) || strconv.Itoa(index) != segment {
				return nil
			}
			current = container[index]
		default:
			return nil
		}
	}

	return current
}
