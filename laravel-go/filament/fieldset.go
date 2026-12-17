package filament

import "github.com/filamentphp/filament-laravel-go/internal/wire"

// Fieldset groups components under a legend with an optional border.
type Fieldset struct {
	ComponentBase[*Fieldset]
	label            interface{ hasCallback() bool } // Prop[string] or Prop[HTMLString]
	contained        Prop[bool]
	hiddenLabel      Prop[bool]
	markedAsRequired Prop[bool]
}

// NewFieldset returns a fieldset with two columns from 64rem wide.
// An empty label removes the legend.
func NewFieldset[V TextContent](label V) *Fieldset {
	fieldset := &Fieldset{
		contained: NewProp[bool](true),
	}
	fieldset.ComponentBase = NewComponentBase(fieldset)
	fieldset.Columns(2)

	return fieldset.Label(label)
}

// Label replaces the legend with plain text, HTML, a callback or a string expression.
// An empty label removes the legend.
func (f *Fieldset) Label[V TextContent](label V) *Fieldset {
	f.label = TextContentProp(label)

	return f
}

// Contained draws a border around the fieldset. Defaults to true.
func (f *Fieldset) Contained[V bool | func(ctx *Context) (bool, error) | Expression[bool]](contained V) *Fieldset {
	f.contained = NewProp[bool](contained)

	return f
}

// HiddenLabel visually hides the legend without removing its accessible name.
func (f *Fieldset) HiddenLabel[V bool | func(ctx *Context) (bool, error) | Expression[bool]](hidden V) *Fieldset {
	f.hiddenLabel = NewProp[bool](hidden)

	return f
}

// MarkAsRequired marks the legend as required without changing child validation.
func (f *Fieldset) MarkAsRequired[V bool | func(ctx *Context) (bool, error) | Expression[bool]](marked V) *Fieldset {
	f.markedAsRequired = NewProp[bool](marked)

	return f
}

// LocalItemSupport allows presentation the browser can resolve for new repeater items.
func (f *Fieldset) LocalItemSupport() LocalItemSupport {
	if HasCallbacks(f.label, f.contained, f.hiddenLabel, f.markedAsRequired) {
		return LocalItemSupport{}
	}

	return LocalItemSupport{Component: f}
}

// Node returns the fieldset's type.
func (f *Fieldset) Node() Node { return Node{Type: "fieldset"} }

// Render returns the legend and border setting for this request and form state.
func (f *Fieldset) Render(_ *Context) (Node, error) {
	label := any(f.label)
	if plain, ok := label.(Prop[string]); ok {
		label = MapProp(plain, wire.TextOrNull)
	}

	props := map[string]any{"label": label}
	if contained, isFixed := f.contained.Value(); !isFixed || !contained {
		props["contained"] = f.contained
	}
	for name, setting := range map[string]Prop[bool]{"hiddenLabel": f.hiddenLabel, "markedAsRequired": f.markedAsRequired} {
		if value, isFixed := setting.Value(); !isFixed || value {
			props[name] = setting
		}
	}

	return Node{Type: "fieldset", Props: props}, nil
}
