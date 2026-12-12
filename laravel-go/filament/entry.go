package filament

import (
	"cmp"
	"encoding/json"
	"errors"
	"fmt"
	"reflect"
	"strconv"
	"strings"
)

// Entry displays a labeled value without adding a field to the form.
type Entry struct {
	EntryBase[*Entry]
}

// NewEntry returns an entry whose name supplies the default label and data path.
func NewEntry(name string) *Entry {
	entry := &Entry{}
	entry.EntryBase = NewEntryBase(entry, name)

	return entry
}

// Node returns the entry's type.
func (e *Entry) Node() Node { return Node{Type: "entry"} }

// Render returns the entry with its value and presentation settings.
func (e *Entry) Render(ctx *Context) (Node, error) {
	props, err := e.EntryProps(ctx)

	return Node{Type: "entry", Props: props}, err
}

// EntryBase gives a custom entry [ComponentBase] and the settings shared by
// entries. Implement [Component] and [Renderer], adding the entry's own
// settings to the map returned by [EntryBase.EntryProps].
type EntryBase[Self any] struct {
	ComponentBase[Self]

	name            string
	data            *Prop[any]
	value           *Prop[any]
	fallback        Prop[any]
	label           Prop[string]
	placeholder     Prop[string]
	hiddenLabel     Prop[bool]
	inlineLabel     *Prop[bool]
	alignment       Prop[Alignment]
	tooltip         Prop[string]
	url             Prop[string]
	openURLInNewTab Prop[bool]
}

// NewEntryBase returns the base of the entry self. It panics if a path
// segment or the generated label is blank.
func NewEntryBase[Self any](self Self, name string) EntryBase[Self] {
	validateEntryPath(name)
	label := defaultLabel(name)
	if strings.TrimSpace(label) == "" {
		panic("filament: entry names must generate a nonblank label")
	}

	return EntryBase[Self]{ComponentBase: NewComponentBase(self), name: name, label: fixed(label), alignment: fixed(AlignmentStart)}
}

// Data selects the named value from nested maps and lists, supplied directly
// or by a callback. A missing path gives nil. Value always takes precedence.
func (e *EntryBase[Self]) Data[V map[string]any | func(ctx *Context) (map[string]any, error)](data V) Self {
	switch data := any(data).(type) {
	case map[string]any:
		e.data = &Prop[any]{value: entryDataValue(data, e.name)}
	case func(*Context) (map[string]any, error):
		e.data = &Prop[any]{using: func(ctx *Context) (any, error) {
			values, err := data(ctx)
			if err != nil {
				return nil, err
			}

			return entryDataValue(values, e.name), nil
		}}
	}

	return e.self
}

// Value overrides Data with text, a number, a bool, nil, a callback returning
// (any, error), or a server-side [Expression].
func (e *EntryBase[Self]) Value(value any) Self {
	setting := entryProp(value)
	e.value = &setting

	return e.self
}

// Default replaces a missing, nil or blank value and takes the same inputs as Value.
func (e *EntryBase[Self]) Default(value any) Self {
	e.fallback = entryProp(value)

	return e.self
}

// Label sets the label. Blank text falls back to the entry's name.
func (e *EntryBase[Self]) Label[V string | func(ctx *Context) (string, error) | Expression[string]](label V) Self {
	e.label = OrIfBlank(NewProp[string](label), defaultLabel(e.name))

	return e.self
}

// Placeholder sets the text shown for a missing value, without changing it.
func (e *EntryBase[Self]) Placeholder[V string | func(ctx *Context) (string, error) | Expression[string]](placeholder V) Self {
	e.placeholder = NewProp[string](placeholder)

	return e.self
}

// HiddenLabel visually hides the label.
func (e *EntryBase[Self]) HiddenLabel[V bool | func(ctx *Context) (bool, error) | Expression[bool]](hidden V) Self {
	e.hiddenLabel = NewProp[bool](hidden)

	return e.self
}

// InlineLabel places the label beside the value.
func (e *EntryBase[Self]) InlineLabel[V bool | func(ctx *Context) (bool, error) | Expression[bool]](inline V) Self {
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

// ResolveValue evaluates the value and default in the caller's scope, without
// binding this entry's subject or checking its visibility. Each call evaluates
// the projection again. In presentation callbacks, use [Context.EntryValue].
func (e *EntryBase[Self]) ResolveValue(ctx *Context) (any, error) {
	scope := *ctx
	scope.where.entryValue = nil
	value, _, err := e.resolveValue(&scope)

	return value, err
}

// EntryProps resolves the value once for this render and returns the common
// props. Call it from Render before adding any custom props to the map.
func (e *EntryBase[Self]) EntryProps(ctx *Context) (map[string]any, error) {
	value, wireValue, err := e.resolveValue(ctx)
	if err != nil {
		return nil, err
	}
	ctx.where.entryValue = value
	inlineLabel := fixed(ctx.where.entryScope.inlineLabel)
	if e.inlineLabel != nil {
		inlineLabel = *e.inlineLabel
	}

	alignment, err := e.alignment.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	switch alignment {
	case AlignmentStart, AlignmentCenter, AlignmentEnd:
	default:
		return nil, fmt.Errorf("filament: unsupported entry alignment [%q]", alignment)
	}

	return map[string]any{
		"label":           e.label,
		"value":           wireValue,
		"placeholder":     MapProp(e.placeholder, textOrNull),
		"hiddenLabel":     e.hiddenLabel,
		"inlineLabel":     inlineLabel,
		"alignment":       ResolvedProp(alignment, e.alignment),
		"tooltip":         MapProp(e.tooltip, textOrNull),
		"url":             MapProp(e.url, textOrNull),
		"openUrlInNewTab": e.openURLInNewTab,
	}, nil
}

func (e *EntryBase[Self]) resolveValue(ctx *Context) (any, any, error) {
	source := cmp.Or(e.value, e.data)
	if source == nil {
		source = &Prop[any]{value: entryDataValue(ctx.where.entryScope.data, e.name)}
	}
	for _, setting := range []*Prop[any]{source, &e.fallback} {
		value, err := setting.Resolve(ctx)
		if err != nil {
			return nil, nil, err
		}
		wireValue, ok := entryWireValue(value)
		if !ok {
			return nil, nil, fmt.Errorf("filament: entry %q requires a scalar value or nil, got %T", e.name, value)
		}
		if !blank(wireValue) {
			return value, wireValue, nil
		}
	}

	return nil, nil, nil
}

// EntryValue returns the value after the default in an entry's presentation
// callbacks, or nil elsewhere. It never includes the placeholder.
func (c *Context) EntryValue() any { return c.where.entryValue }

// Read the underlying scalar without invoking custom JSON or string methods.
// Keep large integers exact when the browser decodes the props.
func entryWireValue(value any) (any, bool) {
	if number, ok := value.(json.Number); ok {
		if !strings.ContainsAny(number.String(), ".eE") {
			integer, err := number.Int64()
			if errors.Is(err, strconv.ErrRange) || integer < -maxSafeInteger || integer > maxSafeInteger {
				return number.String(), true
			}
		}

		return number, true
	}

	scalar := reflect.ValueOf(value)
	switch scalar.Kind() {
	case reflect.Invalid:
		return nil, true
	case reflect.String:
		return scalar.String(), true
	case reflect.Bool:
		return scalar.Bool(), true
	case reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64:
		integer := scalar.Int()
		if integer < -maxSafeInteger || integer > maxSafeInteger {
			return strconv.FormatInt(integer, 10), true
		}

		return integer, true
	case reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64, reflect.Uintptr:
		integer := scalar.Uint()
		if integer > maxSafeInteger {
			return strconv.FormatUint(integer, 10), true
		}

		return integer, true
	case reflect.Float32:
		return float32(scalar.Float()), true
	case reflect.Float64:
		return scalar.Float(), true
	}

	return nil, false
}

func entryProp(value any) Prop[any] {
	switch value := value.(type) {
	case func(*Context) (any, error):
		return Prop[any]{using: value}
	case anyExpression:
		return Prop[any]{using: value.resolveExpression}
	}

	return fixed(value)
}

func validateEntryPath(path string) {
	for segment := range strings.SplitSeq(path, ".") {
		if strings.TrimSpace(segment) == "" {
			panic("filament: entry paths cannot contain blank segments")
		}
	}
}

func entryDataValue(current any, name string) any {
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
