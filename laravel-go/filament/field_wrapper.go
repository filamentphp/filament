package filament

import (
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// fieldWrapper is what the wrapper around every field's input shows: its
// hint, label placement, required mark, attributes and content slots.
type fieldWrapper struct {
	extraAttributes  []Prop[map[string]string]
	extraWrapper     []Prop[map[string]string]
	hint             Prop[string]
	hintIcon         Prop[string]
	hintIconTooltip  Prop[string]
	hintColor        Prop[Color]
	hintActions      []Prop[[]ActionGroupItem]
	hintActionsSlot  *slot
	hiddenLabel      Prop[bool]
	inlineLabel      *Prop[bool]
	autofocus        Prop[bool]
	markedAsRequired *Prop[bool]
	contentSlots     []*slot
}

// slotContent is what a field's content slot takes: text, components, a
// schema, or a callback returning one of them.
type slotContent interface {
	string | []Component | *Schema | func(ctx *Context) (string, error) | func(ctx *Context) ([]Component, error) | func(ctx *Context) (*Schema, error)
}

// ExtraAttributes sets HTML attributes for the field's outer element, such
// as a text input's wrapper around its input, as
// [FieldBase.ExtraInputAttributes] takes them, replacing those set before.
func (f *FieldBase[Self]) ExtraAttributes[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) Self {
	f.extraAttributes = []Prop[map[string]string]{attributeSetting(attributes)}

	return f.self
}

// MergeExtraAttributes adds HTML attributes for the field's outer element to
// those set before, as [FieldBase.MergeExtraInputAttributes] does.
func (f *FieldBase[Self]) MergeExtraAttributes[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) Self {
	f.extraAttributes = append(f.extraAttributes, attributeSetting(attributes))

	return f.self
}

// ExtraFieldWrapperAttributes sets HTML attributes for the wrapper around the
// field's label and content, as [FieldBase.ExtraInputAttributes] takes them,
// replacing those set before.
func (f *FieldBase[Self]) ExtraFieldWrapperAttributes[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) Self {
	f.extraWrapper = []Prop[map[string]string]{attributeSetting(attributes)}

	return f.self
}

// MergeExtraFieldWrapperAttributes adds HTML attributes for the wrapper around
// the field's label and content to those set before, as
// [FieldBase.MergeExtraInputAttributes] does.
func (f *FieldBase[Self]) MergeExtraFieldWrapperAttributes[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) Self {
	f.extraWrapper = append(f.extraWrapper, attributeSetting(attributes))

	return f.self
}

// Hint sets the text shown beside the field's label, as Label takes it. An
// empty text shows none.
func (f *FieldBase[Self]) Hint[V string | func(ctx *Context) (string, error) | Expression[string]](hint V) Self {
	f.hint = NewProp[string](hint)

	return f.self
}

// HintIcon sets the icon shown beside the hint, such as
// [HeroiconOutlinedInformationCircle], as Label takes it. An empty name shows
// none.
func (f *FieldBase[Self]) HintIcon[V string | func(ctx *Context) (string, error) | Expression[string]](icon V) Self {
	f.hintIcon = NewProp[string](icon)

	return f.self
}

// HintIconTooltip sets the tooltip of the hint's icon, as Label takes it.
func (f *FieldBase[Self]) HintIconTooltip[V string | func(ctx *Context) (string, error) | Expression[string]](tooltip V) Self {
	f.hintIconTooltip = NewProp[string](tooltip)

	return f.self
}

// HintColor sets the color of the hint and its icon, as Label takes it. The
// hint is gray until it's set.
func (f *FieldBase[Self]) HintColor[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) Self {
	f.hintColor = NewProp[Color](color)

	return f.self
}

// HintAction adds an action, or an action group, beside the hint. Each call
// adds another, after the earlier ones.
func (f *FieldBase[Self]) HintAction(action ActionGroupItem) Self {
	return f.HintActions([]ActionGroupItem{action})
}

// HintActions adds actions, or action groups, beside the hint, after the
// earlier ones: a list, or a callback that works them out from ctx each time
// the form renders, submits or runs a method.
func (f *FieldBase[Self]) HintActions[V []ActionGroupItem | func(ctx *Context) ([]ActionGroupItem, error)](actions V) Self {
	setting := NewProp[[]ActionGroupItem](actions)
	if fixedActions, ok := any(actions).([]ActionGroupItem); ok {
		setting = fixed(slices.Clone(fixedActions))
	}
	f.hintActions = append(f.hintActions, setting)
	f.hintActionsSlot = hintActionsSlot(slices.Clone(f.hintActions))

	return f.self
}

// HiddenLabel sets whether the field's label is visually hidden, as Required
// takes it. Screen readers still read it.
func (f *FieldBase[Self]) HiddenLabel[V bool | func(ctx *Context) (bool, error) | Expression[bool]](hidden V) Self {
	f.hiddenLabel = NewProp[bool](hidden)

	return f.self
}

// InlineLabel sets whether the field's label is beside its content instead of
// above it, as Required takes it. Until it's set, the field follows
// [Schema.InlineLabel].
func (f *FieldBase[Self]) InlineLabel[V bool | func(ctx *Context) (bool, error) | Expression[bool]](inline V) Self {
	setting := NewProp[bool](inline)
	f.inlineLabel = &setting

	return f.self
}

// Autofocus sets whether the field is focused when its page loads: a bool, or
// a callback that works it out from ctx.
func (f *FieldBase[Self]) Autofocus[V bool | func(ctx *Context) (bool, error)](autofocus V) Self {
	f.autofocus = NewProp[bool](autofocus)

	return f.self
}

// MarkAsRequired sets whether the field's label shows the required mark,
// instead of following Required, as Required takes it. It doesn't change
// validation.
func (f *FieldBase[Self]) MarkAsRequired[V bool | func(ctx *Context) (bool, error) | Expression[bool]](marked V) Self {
	setting := NewProp[bool](marked)
	f.markedAsRequired = &setting

	return f.self
}

// AboveLabel sets the content above the field's label: text, components, a
// [Schema], or a callback that works one of them out from ctx, which reads
// the field's siblings, each time the form renders. A nil slice, schema or
// callback removes it.
func (f *FieldBase[Self]) AboveLabel[V slotContent](content V) Self {
	return f.contentSlot("aboveLabel", content)
}

// BelowLabel sets the content below the field's label, as AboveLabel takes it.
func (f *FieldBase[Self]) BelowLabel[V slotContent](content V) Self {
	return f.contentSlot("belowLabel", content)
}

// BeforeLabel sets the content before the field's label, as AboveLabel takes it.
func (f *FieldBase[Self]) BeforeLabel[V slotContent](content V) Self {
	return f.contentSlot("beforeLabel", content)
}

// AfterLabel sets the content after the field's label, as AboveLabel takes it.
func (f *FieldBase[Self]) AfterLabel[V slotContent](content V) Self {
	return f.contentSlot("afterLabel", content)
}

// AboveContent sets the content above the field's input, as AboveLabel takes it.
func (f *FieldBase[Self]) AboveContent[V slotContent](content V) Self {
	return f.contentSlot("aboveContent", content)
}

// BelowContent sets the content below the field's input, as AboveLabel takes it.
func (f *FieldBase[Self]) BelowContent[V slotContent](content V) Self {
	return f.contentSlot("belowContent", content)
}

// BeforeContent sets the content before the field's input, as AboveLabel takes it.
func (f *FieldBase[Self]) BeforeContent[V slotContent](content V) Self {
	return f.contentSlot("beforeContent", content)
}

// AfterContent sets the content after the field's input, as AboveLabel takes it.
func (f *FieldBase[Self]) AfterContent[V slotContent](content V) Self {
	return f.contentSlot("afterContent", content)
}

// AboveErrorMessage sets the content above the field's validation error, shown
// only while it has one, as AboveLabel takes it.
func (f *FieldBase[Self]) AboveErrorMessage[V slotContent](content V) Self {
	return f.contentSlot("aboveErrorMessage", content)
}

// BelowErrorMessage sets the content below the field's validation error, shown
// only while it has one, as AboveLabel takes it.
func (f *FieldBase[Self]) BelowErrorMessage[V slotContent](content V) Self {
	return f.contentSlot("belowErrorMessage", content)
}

func (f *FieldBase[Self]) contentSlot[V slotContent](name string, content V) Self {
	index := slices.IndexFunc(f.contentSlots, func(existing *slot) bool { return existing.name == name })
	schema, ok := contentSchema(content)
	switch {
	case !ok && index >= 0:
		f.contentSlots = slices.Delete(f.contentSlots, index, index+1)
	case !ok:
	case index >= 0:
		f.contentSlots[index] = newFieldSlot(name, schema)
	default:
		f.contentSlots = append(f.contentSlots, newFieldSlot(name, schema))
	}

	return f.self
}

// contentSchema returns the slot's schema setting, or false for nil content.
func contentSchema[V slotContent](content V) (Prop[*Schema], bool) {
	switch content := any(content).(type) {
	case string:
		return fixed(NewSchema([]Component{contentText{content}})), true
	case []Component:
		return schemaSetting(content), content != nil
	case *Schema:
		return schemaSetting(content), content != nil
	case func(*Context) (string, error):
		return Prop[*Schema]{using: func(ctx *Context) (*Schema, error) {
			text, err := content(ctx)

			return NewSchema([]Component{contentText{text}}), err
		}}, content != nil
	case func(*Context) ([]Component, error):
		return schemaSetting(content), content != nil
	case func(*Context) (*Schema, error):
		return schemaSetting(content), content != nil
	}

	panic("filament: invalid slot content")
}

// newFieldSlot returns a slot keyed `@<name>` inside the field, without a
// state path, so the components inside it read the field's siblings.
func newFieldSlot(name string, schema Prop[*Schema]) *slot {
	child := &slot{name: name}
	child.ComponentBase = NewComponentBase(child)
	child.key = "@" + name
	child.schema = schema

	return child
}

func hintActionsSlot(settings []Prop[[]ActionGroupItem]) *slot {
	var components []Component
	for _, setting := range settings {
		actions, fixed := setting.Value()
		if !fixed {
			return newFieldSlot("hintActions", Prop[*Schema]{using: func(ctx *Context) (*Schema, error) {
				var components []Component
				for _, setting := range settings {
					actions, err := setting.Resolve(ctx)
					if err != nil {
						return nil, err
					}
					for _, action := range actions {
						components = append(components, action)
					}
				}

				return NewSchema(components), nil
			}})
		}
		for _, action := range actions {
			components = append(components, action)
		}
	}

	return newFieldSlot("hintActions", schemaSetting(components))
}

// slots returns the field's content slots, then its hint actions.
func (f *fieldWrapper) slots() []*slot {
	if f.hintActionsSlot == nil {
		return f.contentSlots
	}

	return append(slices.Clone(f.contentSlots), f.hintActionsSlot)
}

// hasCallbacks reports whether a wrapper setting needs the server.
func (f *fieldWrapper) hasCallbacks() bool {
	if HasCallbacks(f.hint, f.hintIcon, f.hintIconTooltip, f.hintColor, f.hiddenLabel, f.autofocus) ||
		f.inlineLabel != nil && f.inlineLabel.hasCallback() || f.markedAsRequired != nil && f.markedAsRequired.hasCallback() {
		return true
	}

	return slices.ContainsFunc(slices.Concat(f.extraAttributes, f.extraWrapper), func(setting Prop[map[string]string]) bool { return HasCallbacks(setting) })
}

// wrapperProps returns the wrapper's props for resolveProps, each only when
// it's set.
func (f *fieldWrapper) wrapperProps(ctx *Context) (map[string]any, error) {
	props := map[string]any{}
	for name, setting := range map[string]Prop[string]{"hint": f.hint, "hintIcon": f.hintIcon, "hintIconTooltip": f.hintIconTooltip} {
		if setting.dynamic() || setting.value != "" {
			props[name] = MapProp(setting, wire.TextOrNull)
		}
	}
	if f.hintColor.dynamic() || f.hintColor.value != "" {
		color, err := ColorProp(ctx, f.hintColor, "hint")
		if err != nil {
			return nil, err
		}
		props["hintColor"] = color
	}

	// A schema's InlineLabel applies to the fields inside it that don't set their own.
	inlineLabel := fixed(ctx.where.entryScope.inlineLabel)
	if f.inlineLabel != nil {
		inlineLabel = *f.inlineLabel
	}
	for name, setting := range map[string]Prop[bool]{"hiddenLabel": f.hiddenLabel, "inlineLabel": inlineLabel} {
		if setting.dynamic() || setting.value {
			props[name] = setting
		}
	}
	if f.markedAsRequired != nil {
		props["markedAsRequired"] = *f.markedAsRequired
	}

	autofocus, err := f.autofocus.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if autofocus {
		props["autofocus"] = true
	}

	return props, nil
}

// contentText is text given to a content slot, which renders as a
// schemas.Text with that content does by default.
type contentText struct{ content string }

func (t contentText) Node() Node {
	return Node{Type: "text", Props: map[string]any{"content": t.content, "color": ColorGray, "size": nil, "weight": nil, "badge": false}}
}
