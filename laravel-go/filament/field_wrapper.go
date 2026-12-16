package filament

import (
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/slots"
)

// fieldWrapper is what the wrapper around every field's input shows besides
// its hint: label placement, required mark, attributes and content slots.
type fieldWrapper struct {
	id               Prop[string]
	extraAttributes  []Prop[map[string]string]
	extraWrapper     []Prop[map[string]string]
	hiddenLabel      Prop[bool]
	inlineLabel      *Prop[bool]
	autofocus        Prop[bool]
	markedAsRequired *Prop[bool]
	contentSlots     []*slot
	affixActions     map[string][]Prop[[]ActionGroupItem]
	suffixActions    []Component
	resolveSuffix    func(*Context) ([]Component, error)
}

func init() {
	slots.SetSuffixActions = func(field, declared, resolve any) {
		wrapper := &field.(Field).base().fieldWrapper
		wrapper.suffixActions = declared.([]Component)
		wrapper.resolveSuffix = resolve.(func(*Context) ([]Component, error))
		if len(wrapper.affixActions["suffixActions"]) == 0 {
			if len(wrapper.suffixActions) == 0 {
				wrapper.contentSlots = slices.DeleteFunc(wrapper.contentSlots, func(child *slot) bool { return child.name == "suffixActions" })
			} else {
				wrapper.setContentSlot("suffixActions", actionsSlot("suffixActions", "", nil))
			}
		}
	}
	slots.AddActions = func(field any, name string, setting any) {
		wrapper := &field.(Field).base().fieldWrapper
		if wrapper.affixActions == nil {
			wrapper.affixActions = make(map[string][]Prop[[]ActionGroupItem])
		}
		wrapper.affixActions[name] = append(wrapper.affixActions[name], setting.(Prop[[]ActionGroupItem]))
		wrapper.setContentSlot(name, actionsSlot(name, "", wrapper.affixActions[name]))
	}
}

// slotContent is what a field's content slot takes: text, components, a
// schema, or a callback returning one of them.
type slotContent interface {
	string | []Component | *Schema | func(ctx *Context) (string, error) | func(ctx *Context) ([]Component, error) | func(ctx *Context) (*Schema, error)
}

// ID sets the HTML ID of the field's control independently of its name or key.
func (f *FieldBase[Self]) ID[V string | func(ctx *Context) (string, error)](id V) Self {
	f.id = NewProp[string](id)

	return f.self
}

// WithoutID removes the ID setting, leaving any ID in ExtraInputAttributes intact.
func (f *FieldBase[Self]) WithoutID() Self {
	return f.ID("")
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
// the field's siblings, each time the form renders. WithoutAboveLabel removes
// it.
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

// WithoutAboveLabel removes the AboveLabel slot, so the field sends none.
func (f *FieldBase[Self]) WithoutAboveLabel() Self {
	return f.withoutContentSlot("aboveLabel")
}

// WithoutBelowLabel removes the BelowLabel slot, so the field sends none.
func (f *FieldBase[Self]) WithoutBelowLabel() Self {
	return f.withoutContentSlot("belowLabel")
}

// WithoutBeforeLabel removes the BeforeLabel slot, so the field sends none.
func (f *FieldBase[Self]) WithoutBeforeLabel() Self {
	return f.withoutContentSlot("beforeLabel")
}

// WithoutAfterLabel removes the AfterLabel slot, so the field sends none.
func (f *FieldBase[Self]) WithoutAfterLabel() Self {
	return f.withoutContentSlot("afterLabel")
}

// WithoutAboveContent removes the AboveContent slot, so the field sends none.
func (f *FieldBase[Self]) WithoutAboveContent() Self {
	return f.withoutContentSlot("aboveContent")
}

// WithoutBelowContent removes the BelowContent slot, so the field sends none.
func (f *FieldBase[Self]) WithoutBelowContent() Self {
	return f.withoutContentSlot("belowContent")
}

// WithoutBeforeContent removes the BeforeContent slot, so the field sends none.
func (f *FieldBase[Self]) WithoutBeforeContent() Self {
	return f.withoutContentSlot("beforeContent")
}

// WithoutAfterContent removes the AfterContent slot, so the field sends none.
func (f *FieldBase[Self]) WithoutAfterContent() Self {
	return f.withoutContentSlot("afterContent")
}

// WithoutAboveErrorMessage removes the AboveErrorMessage slot, so the field sends none.
func (f *FieldBase[Self]) WithoutAboveErrorMessage() Self {
	return f.withoutContentSlot("aboveErrorMessage")
}

// WithoutBelowErrorMessage removes the BelowErrorMessage slot, so the field sends none.
func (f *FieldBase[Self]) WithoutBelowErrorMessage() Self {
	return f.withoutContentSlot("belowErrorMessage")
}

func (f *FieldBase[Self]) contentSlot[V slotContent](name string, content V) Self {
	f.setContentSlot(name, newOwnedSlot(name, "", contentSchema(content)))

	return f.self
}

func (f *fieldWrapper) setContentSlot(name string, child *slot) {
	if index := slices.IndexFunc(f.contentSlots, func(existing *slot) bool { return existing.name == name }); index >= 0 {
		f.contentSlots[index] = child
	} else {
		f.contentSlots = append(f.contentSlots, child)
	}
}

func (f *FieldBase[Self]) withoutContentSlot(name string) Self {
	f.contentSlots = slices.DeleteFunc(f.contentSlots, func(existing *slot) bool { return existing.name == name })

	return f.self
}

func contentSchema[V slotContent](content V) Prop[*Schema] {
	switch content := any(content).(type) {
	case string:
		return fixed(NewSchema(contentText{content}))
	case func(*Context) (string, error):
		return Prop[*Schema]{using: func(ctx *Context) (*Schema, error) {
			text, err := content(ctx)

			return NewSchema(contentText{text}), err
		}}
	case []Component:
		return schemaSetting(content)
	case *Schema:
		return schemaSetting(content)
	case func(*Context) ([]Component, error):
		return schemaSetting(content)
	case func(*Context) (*Schema, error):
		return schemaSetting(content)
	}

	panic("filament: invalid slot content")
}

// hasCallbacks reports whether a wrapper setting needs the server.
func (f *fieldWrapper) hasCallbacks() bool {
	if HasCallbacks(f.id, f.hiddenLabel, f.autofocus) ||
		f.inlineLabel != nil && f.inlineLabel.hasCallback() || f.markedAsRequired != nil && f.markedAsRequired.hasCallback() {
		return true
	}

	return slices.ContainsFunc(slices.Concat(f.extraAttributes, f.extraWrapper), func(setting Prop[map[string]string]) bool { return HasCallbacks(setting) })
}

// wrapperProps returns the wrapper's props for resolveProps, each only when
// it's set.
func (f *fieldWrapper) wrapperProps(ctx *Context) (map[string]any, error) {
	props := map[string]any{}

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
