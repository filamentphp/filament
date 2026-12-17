package filament

import "github.com/filamentphp/filament-laravel-go/internal/wire"

// Fieldset groups components under a legend with an optional border.
type Fieldset struct {
	ComponentBase[*Fieldset]
	label     Prop[string]
	contained Prop[bool]
}

// NewFieldset returns a fieldset with two columns from 64rem wide.
// An empty label removes the legend.
func NewFieldset[V string | func(ctx *Context) (string, error) | Expression[string]](label V) *Fieldset {
	fieldset := &Fieldset{
		label:     NewProp[string](label),
		contained: NewProp[bool](true),
	}
	fieldset.ComponentBase = NewComponentBase(fieldset)
	fieldset.Columns(2)

	return fieldset
}

// Label replaces the legend with a string, callback or expression.
// An empty label removes the legend.
func (f *Fieldset) Label[V string | func(ctx *Context) (string, error) | Expression[string]](label V) *Fieldset {
	f.label = NewProp[string](label)

	return f
}

// Contained draws a border around the fieldset. Defaults to true.
func (f *Fieldset) Contained[V bool | func(ctx *Context) (bool, error) | Expression[bool]](contained V) *Fieldset {
	f.contained = NewProp[bool](contained)

	return f
}

// LocalItemSupport allows presentation the browser can resolve for new repeater items.
func (f *Fieldset) LocalItemSupport() LocalItemSupport {
	if HasCallbacks(f.label, f.contained) {
		return LocalItemSupport{}
	}

	return LocalItemSupport{Component: f}
}

// Node returns the fieldset's type.
func (f *Fieldset) Node() Node { return Node{Type: "fieldset"} }

// Render returns the legend and border setting for this request and form state.
func (f *Fieldset) Render(_ *Context) (Node, error) {
	props := map[string]any{"label": MapProp(f.label, wire.TextOrNull)}
	if contained, isFixed := f.contained.Value(); !isFixed || !contained {
		props["contained"] = f.contained
	}

	return Node{Type: "fieldset", Props: props}, nil
}
