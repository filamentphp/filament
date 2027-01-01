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

	"github.com/filamentphp/filament-laravel-go/internal/slots"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// EntryBase gives a custom entry [ComponentBase] and the settings shared by
// entries. Implement [Component] and [Renderer], adding the entry's own
// settings to the map returned by [EntryBase.EntryProps].
type EntryBase[Self any] struct {
	EntryLabelBase[Self]

	emptyTooltip    Prop[string]
	action          actionComponent
	state           *entrySetting
	requires        Prop[[]string]
	fallback        entrySetting
	alignment       Prop[Alignment]
	tooltip         Prop[string]
	url             Prop[string]
	openURLInNewTab Prop[bool]
}

// EntryStateNormalizer lets an entry display more than one scalar, such as a
// list or a time, or format its state on the server. [EntryBase] checks for it
// on the entry.
type EntryStateNormalizer interface {
	// NormalizeEntryState converts the resolved state before rendering,
	// returning nil for a missing value. It also converts the default unless
	// the entry has a NormalizeEntryDefault(*Context, any) (any, error) method.
	// A non-scalar result reaches the browser as a nil state.
	NormalizeEntryState(ctx *Context, state any) (any, error)
	// DisplaysStateInBrowser reports whether the browser shows the state
	// itself, so it can follow a state expression.
	DisplaysStateInBrowser() bool
}

// EntryLabelBase shares labels and placeholders with entries that resolve
// their own non-scalar state.
type EntryLabelBase[Self any] struct {
	ComponentBase[Self]
	hintBase[Self]

	helperText   Prop[string]
	extraWrapper []Prop[map[string]string]
	name         string
	label        Prop[string]
	placeholder  Prop[string]
	hiddenLabel  Prop[bool]
	inlineLabel  *Prop[bool]

	attributeCase HasAttribute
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

	base := EntryLabelBase[Self]{ComponentBase: NewComponentBase(self), hintBase: newHintBase(self), name: name, label: fixed(label)}
	base.nameKey = name
	_, base.methods = any(self).(MethodComponent)

	return base
}

// EntryName returns the entry's declared path relative to its container.
func (e *EntryLabelBase[Self]) EntryName() string { return e.name }

// EntryAttributeType returns the declared type of the entry's model field,
// ignoring pointers. A map subject or an unknown field has no declared type.
func (e *EntryLabelBase[Self]) EntryAttributeType(ctx *Context) reflect.Type {
	record := ctx.SubjectType()
	if ctx.subject != nil && ctx.subject.modelType != nil {
		record = ctx.subject.modelType
	}
	if record == nil || record.Kind() != reflect.Struct {
		return nil
	}
	attribute := NewAttribute(join(ctx.where.entryScope.subjectPath, e.name))
	if e.attributeCase != nil {
		attribute = e.attributeCase.Attribute()
	}

	return attribute.Type(reflect.New(record).Interface())
}

// EntryDisplayItems reads a collection on a map subject, or previews the
// corresponding visible field when [Schema.FromState] is enabled.
func (e *EntryLabelBase[Self]) EntryDisplayItems(ctx *Context) (DisplayItems, error) {
	if ctx.where.entryScope.fromState {
		return ctx.DisplayItemsFromState(e.name)
	}

	return NewDisplayItems(ctx.entryValue(e.name))
}

// State overrides the schema's source with text, a number, a bool, nil, a
// callback returning (any, error), or an [Expression]. The browser follows
// the expression unless the default is a callback.
func (e *EntryBase[Self]) State(state any) Self {
	setting := entryProp(state)
	e.state = &setting

	return e.self
}

type requiredInput interface {
	string | func(*Context) ([]string, error)
}

func requiredAttributes[V requiredInput](attributes []V) Prop[[]string] {
	if names, ok := any(attributes).([]string); ok {
		return fixed(slices.Clone(names))
	}
	if len(attributes) != 1 {
		panic("filament: Requires takes attribute names or one callback")
	}

	return NewProp[[]string](attributes[0])
}

// Requires limits the resource subject supplied to this entry's calculation.
func (e *EntryBase[Self]) Requires[V requiredInput](attributes ...V) Self {
	e.requires = requiredAttributes(attributes)

	return e.self
}

// WithoutRequires restores the default inputs for this entry.
func (e *EntryBase[Self]) WithoutRequires() Self {
	e.requires = Prop[[]string]{}

	return e.self
}

func (e *EntryBase[Self]) displayAttributes(ctx *Context) ([]string, error) {
	names, err := e.requires.Resolve(ctx)
	if e.state == nil && !ctx.where.entryScope.fromState {
		return append([]string{join(ctx.where.entryScope.subjectPath, e.name)}, names...), err
	}
	if names == nil && (e.state == nil || !e.state.hasCallback()) {
		names = []string{}
	}

	return names, err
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

// AttributeCase returns the case the entry was built from, such as by
// infolists.NewTextEntryFromAttribute, or nil for an entry made with a name.
func (e *EntryLabelBase[Self]) AttributeCase() HasAttribute { return e.attributeCase }

// fromAttribute copies the label as Label would.
func (e *EntryLabelBase[Self]) fromAttribute(attributeCase HasAttribute, attribute *Attribute) {
	e.attributeCase = attributeCase
	if attribute.label != nil {
		e.label = OrIfBlank(*attribute.label, defaultLabel(e.name))
	}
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

// HelperText sets the text shown under the entry's value: a string, a
// callback that works it out from ctx, whose [Context.EntryState] is the
// entry's state, or an [Expression]. An empty text shows none.
func (e *EntryLabelBase[Self]) HelperText[V string | func(ctx *Context) (string, error) | Expression[string]](text V) Self {
	e.helperText = NewProp[string](text)

	return e.self
}

// ExtraEntryWrapperAttributes sets HTML attributes for the wrapper around the
// entry's label and content, replacing those set before: a map, or a callback
// that works them out from ctx. The wrapper's own attributes win, except
// class, which joins them, and the browser ignores event handler attributes.
// An empty value adds an attribute without a value.
func (e *EntryLabelBase[Self]) ExtraEntryWrapperAttributes[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) Self {
	e.extraWrapper = []Prop[map[string]string]{attributeSetting(attributes)}

	return e.self
}

// MergeExtraEntryWrapperAttributes adds HTML attributes for the wrapper around
// the entry's label and content to those set before, as
// [EntryLabelBase.ExtraEntryWrapperAttributes] takes them. A later class joins
// an earlier one, and other names replace earlier values.
func (e *EntryLabelBase[Self]) MergeExtraEntryWrapperAttributes[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) Self {
	e.extraWrapper = append(e.extraWrapper, attributeSetting(attributes))

	return e.self
}

// EmptyTooltip sets the tooltip shown while the entry shows its placeholder,
// as Tooltip takes it. Tooltip shows only on a value.
func (e *EntryBase[Self]) EmptyTooltip[V string | func(ctx *Context) (string, error) | Expression[string]](tooltip V) Self {
	e.emptyTooltip = NewProp[string](tooltip)

	return e.self
}

// Action runs an actions.Action when a value is clicked. A URL takes precedence.
func (e *EntryBase[Self]) Action(action actionComponent) Self {
	e.action = action

	return e.self
}

// ownedSlots returns the slot of the hint's actions. An entry without a key
// has none to prefix its actions' keys, so its name does instead.
func (e *EntryLabelBase[Self]) ownedSlots() []*slot {
	return e.hintSlots(e.actionSlotPrefix())
}

// ownedSlots adds the slot of the entry's action after its hint's actions.
func (e *EntryBase[Self]) ownedSlots() []*slot {
	slots := e.EntryLabelBase.ownedSlots()
	if e.action == nil {
		return slots
	}

	return append(slots, newOwnedSlot("action", e.actionSlotPrefix(), schemaSetting([]Component{e.action})))
}

func (e *EntryLabelBase[Self]) actionSlotPrefix() string {
	if e.ownKey() == "" {
		return e.name + "."
	}

	return ""
}

// Alignment aligns the content, defaulting to [AlignmentStart].
func (e *EntryBase[Self]) Alignment[V Alignment | func(ctx *Context) (Alignment, error) | Expression[Alignment]](alignment V) Self {
	e.alignment = NewProp[Alignment](alignment)

	return e.self
}

// AlignStart aligns the content to the start, as by default.
func (e *EntryBase[Self]) AlignStart() Self { return e.Alignment(AlignmentStart) }

// AlignCenter aligns the content to the center.
func (e *EntryBase[Self]) AlignCenter() Self { return e.Alignment(AlignmentCenter) }

// AlignEnd aligns the content to the end.
func (e *EntryBase[Self]) AlignEnd() Self { return e.Alignment(AlignmentEnd) }

// AlignLeft aligns the content to the left.
func (e *EntryBase[Self]) AlignLeft() Self { return e.Alignment(AlignmentLeft) }

// AlignRight aligns the content to the right.
func (e *EntryBase[Self]) AlignRight() Self { return e.Alignment(AlignmentRight) }

// AlignJustify justifies the content.
func (e *EntryBase[Self]) AlignJustify() Self { return e.Alignment(AlignmentJustify) }

// AlignBetween spreads the content across the line, with the space between.
func (e *EntryBase[Self]) AlignBetween() Self { return e.Alignment(AlignmentBetween) }

func init() {
	slots.AppendEntryActions = func(entry any, name string, setting any) bool {
		owner := entry.(baseComponent).componentBase()
		actions := setting.(Prop[[]Component])
		index := slices.IndexFunc(owner.slots, func(child *slot) bool { return child.name == name })
		if index < 0 {
			return false
		}
		child := owner.slots[index]
		previous := child.schema
		appendActions := func(schema Schema, items []Component) *Schema {
			schema.components = slices.Concat(schema.components, items)

			return &schema
		}
		if !previous.dynamic() && !actions.dynamic() {
			child.schema = fixed(appendActions(*previous.value, actions.value))

			return true
		}
		child.schema = Prop[*Schema]{using: func(ctx *Context) (*Schema, error) {
			schema, err := previous.Resolve(ctx)
			if err != nil {
				return nil, err
			}
			items, err := actions.Resolve(ctx)
			if err != nil {
				return nil, err
			}

			return appendActions(*schema, items), nil
		}}

		return true
	}
}

// Slot replaces a named child schema. Built-in entries only accept positions their renderer displays.
func (e *EntryLabelBase[Self]) Slot[V SlotContent](name string, components V) Self {
	switch name {
	case "aboveLabel", "belowLabel", "beforeLabel", "afterLabel", "aboveContent", "belowContent", "beforeContent", "afterContent":
	default:
		kind := any(e.self).(Component).Node().Type
		if kind == "repeatable-entry" || kind == "key-value-entry" || kind == "icon-entry" || kind == "color-entry" || kind == "image-entry" || (kind == "text-entry" && name != "prefixActions" && name != "suffixActions") {
			panic(fmt.Sprintf("filament: unsupported slot [%s] on [%s]", name, kind))
		}
	}

	return e.ComponentBase.Slot(name, components)
}

func (e *EntryLabelBase[Self]) entrySlot[V SlotContent](name string, components V) Self {
	owner := e.Slot(name, components)
	slots.SmallTriggers(owner, name)

	return owner
}

// AboveLabel sets text, components, a schema or a callback returning one of them above the label.
func (e *EntryLabelBase[Self]) AboveLabel[V SlotContent](content V) Self {
	return e.entrySlot("aboveLabel", content)
}

// BelowLabel sets the content below the label, as AboveLabel takes it.
func (e *EntryLabelBase[Self]) BelowLabel[V SlotContent](content V) Self {
	return e.entrySlot("belowLabel", content)
}

// BeforeLabel sets the content before the label, as AboveLabel takes it.
func (e *EntryLabelBase[Self]) BeforeLabel[V SlotContent](content V) Self {
	return e.entrySlot("beforeLabel", content)
}

// AfterLabel sets the content after the label, as AboveLabel takes it.
func (e *EntryLabelBase[Self]) AfterLabel[V SlotContent](content V) Self {
	return e.entrySlot("afterLabel", content)
}

// AboveContent sets the content above the value, as AboveLabel takes it.
func (e *EntryLabelBase[Self]) AboveContent[V SlotContent](content V) Self {
	return e.entrySlot("aboveContent", content)
}

// BelowContent sets the content below the value, as AboveLabel takes it.
func (e *EntryLabelBase[Self]) BelowContent[V SlotContent](content V) Self {
	return e.entrySlot("belowContent", content)
}

// BeforeContent sets the content before the value, as AboveLabel takes it.
func (e *EntryLabelBase[Self]) BeforeContent[V SlotContent](content V) Self {
	return e.entrySlot("beforeContent", content)
}

// AfterContent sets the content after the value, as AboveLabel takes it.
func (e *EntryLabelBase[Self]) AfterContent[V SlotContent](content V) Self {
	return e.entrySlot("afterContent", content)
}

// WithoutAboveLabel removes the content above the label.
func (e *EntryLabelBase[Self]) WithoutAboveLabel() Self {
	e.withoutSlot("aboveLabel")
	return e.self
}

// WithoutBelowLabel removes the content below the label.
func (e *EntryLabelBase[Self]) WithoutBelowLabel() Self {
	e.withoutSlot("belowLabel")
	return e.self
}

// WithoutBeforeLabel removes the content before the label.
func (e *EntryLabelBase[Self]) WithoutBeforeLabel() Self {
	e.withoutSlot("beforeLabel")
	return e.self
}

// WithoutAfterLabel removes the content after the label.
func (e *EntryLabelBase[Self]) WithoutAfterLabel() Self {
	e.withoutSlot("afterLabel")
	return e.self
}

// WithoutAboveContent removes the content above the value.
func (e *EntryLabelBase[Self]) WithoutAboveContent() Self {
	e.withoutSlot("aboveContent")
	return e.self
}

// WithoutBelowContent removes the content below the value.
func (e *EntryLabelBase[Self]) WithoutBelowContent() Self {
	e.withoutSlot("belowContent")
	return e.self
}

// WithoutBeforeContent removes the content before the value.
func (e *EntryLabelBase[Self]) WithoutBeforeContent() Self {
	e.withoutSlot("beforeContent")
	return e.self
}

// WithoutAfterContent removes the content after the value.
func (e *EntryLabelBase[Self]) WithoutAfterContent() Self {
	e.withoutSlot("afterContent")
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
	return HasCallbacks(e.label, e.placeholder, e.hiddenLabel, e.helperText) || e.inlineLabel != nil && e.inlineLabel.using != nil ||
		e.hasCallbacks() || slices.ContainsFunc(e.extraWrapper, func(setting Prop[map[string]string]) bool { return HasCallbacks(setting) })
}

// HasEntryCallbacks includes the state and fallback, even if the current
// state doesn't need the fallback.
func (e *EntryBase[Self]) HasEntryCallbacks() bool {
	if e.attributeCase != nil && slices.ContainsFunc(e.attributeCase.Attribute().displayOptions(nil), needsOptionContext) {
		return true
	}

	return e.EntryLabelBase.HasEntryCallbacks() || e.lazyState.configured() || e.state != nil && e.state.using != nil ||
		e.fallback.using != nil || e.HasTooltipCallback() || HasCallbacks(e.alignment, e.emptyTooltip, e.url, e.openURLInNewTab)
}

// HasTooltipCallback reports whether the server supplies the value's tooltip.
func (e *EntryBase[Self]) HasTooltipCallback() bool {
	return HasCallbacks(e.tooltip)
}

// browserStatePath returns the state path of the form field whose value the
// entry previews, which the browser can change, or "". Expressions only
// return literal values.
func (e *EntryBase[Self]) browserStatePath(ctx *Context) string {
	if e.entryStatePath(ctx) == "" {
		return ""
	}

	return relative(ctx.where.container, nil, e.name)
}

// ResolveState evaluates the state and default in the caller's scope, without
// binding this entry's subject or checking its visibility. Each call evaluates
// the projection again. In presentation callbacks, use [Context.EntryState].
func (e *EntryBase[Self]) ResolveState(ctx *Context) (any, error) {
	if deferred, err := e.lazyState.deferred(ctx); err != nil || deferred && !e.loaded(ctx) {
		return nil, err
	}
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

	props, err := e.EntryLabelProps(ctx)
	if err != nil {
		return nil, err
	}
	props["state"] = state
	props["alignment"] = alignment
	props["tooltip"] = MapProp(e.tooltip, wire.TextOrNull)
	props["url"] = MapProp(e.url, wire.TextOrNull)
	props["openUrlInNewTab"] = e.openURLInNewTab
	if e.emptyTooltip.dynamic() || e.emptyTooltip.value != "" {
		props["emptyTooltip"] = MapProp(e.emptyTooltip, wire.TextOrNull)
	}

	return props, nil
}

// EntryValueContext returns a copy of ctx whose [Context.EntryState] returns
// value, for presentation callbacks that run outside the entry's render, such
// as for one item of a list or for a collection's [DisplayItems].
func (e *EntryLabelBase[Self]) EntryValueContext(ctx *Context, value any) *Context {
	scope := *ctx
	scope.where.entryState = value

	return &scope
}

// EntryLink resolves the URL and tooltip in ctx, such as a context from
// [EntryLabelBase.EntryValueContext], for a value the entry formats itself.
func (e *EntryBase[Self]) EntryLink(ctx *Context) (url, tooltip string, err error) {
	if url, err = e.url.Resolve(ctx); err != nil {
		return "", "", err
	}
	tooltip, err = e.tooltip.Resolve(ctx)

	return url, tooltip, err
}

// EntryLabelProps returns the entry's label, placeholder, helper text, hint
// and wrapper settings for Render.
func (e *EntryLabelBase[Self]) EntryLabelProps(ctx *Context) (map[string]any, error) {
	props := map[string]any{
		"label":       e.label,
		"placeholder": MapProp(e.placeholder, wire.TextOrNull),
		"hiddenLabel": e.hiddenLabel,
		"inlineLabel": e.inlineLabelSetting(ctx),
	}
	if e.helperText.dynamic() || e.helperText.value != "" {
		props["helperText"] = MapProp(e.helperText, wire.TextOrNull)
	}
	attributes, err := resolveAttributes(ctx, e.extraWrapper)
	if err != nil {
		return nil, err
	}
	if len(attributes) > 0 {
		props["extraEntryWrapperAttributes"] = attributes
	}

	return props, e.hintProps(ctx, props)
}

func (e *EntryLabelBase[Self]) inlineLabelSetting(ctx *Context) Prop[bool] {
	if e.inlineLabel != nil {
		return *e.inlineLabel
	}

	return fixed(ctx.where.entryScope.inlineLabel)
}

func (e *EntryBase[Self]) loaded(ctx *Context) bool {
	loaded := ctx.where.loadedState

	return loaded != nil && loaded.component == any(e.self)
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
	if e.loaded(ctx) {
		// A group's raw value replaces the entry's own state, including nil.
		source = entrySetting{Prop: fixed(ctx.where.loadedState.value)}
	} else if e.state != nil {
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
		source.value = ctx.entryValue(e.name)
	}
	for index, setting := range []entrySetting{source, e.fallback} {
		state, err := setting.resolveState(ctx)
		if err != nil {
			return resolved, err
		}
		state, wireState, err := e.normalizeState(ctx, state, index == 1)
		if err != nil {
			return resolved, err
		}
		if state != nil {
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

// normalizeState returns the state to display and its browser copy, or nil
// for a missing value.
func (e *EntryBase[Self]) normalizeState(ctx *Context, state any, fallback bool) (any, any, error) {
	values, ok := any(e.self).(EntryStateNormalizer)
	if !ok {
		wireState, err := e.EntryWireState(state)
		if err != nil || wireState == nil {
			return nil, nil, err
		}

		return state, wireState, nil
	}

	normalize := values.NormalizeEntryState
	if defaults, ok := values.(interface {
		NormalizeEntryDefault(*Context, any) (any, error)
	}); fallback && ok {
		normalize = defaults.NormalizeEntryDefault
	}
	state, err := normalize(ctx, state)
	if err != nil || state == nil {
		return nil, nil, err
	}
	if ctx.Value(itemTemplateKey{}) != nil {
		items, list := state.([]any)
		if !list {
			items = []any{state}
		}
		for _, item := range items {
			if _, contextual := item.(HasLabelContext); contextual {
				return nil, nil, errors.New("filament: item templates cannot evaluate contextual labels")
			}
		}
	}
	wireState, ok := entryWireState(state)
	if !ok || blank(wireState) {
		return state, nil, nil
	}

	return state, wireState, nil
}

func (e *EntryBase[Self]) stateProp(resolved resolvedEntryState) (any, error) {
	if values, ok := any(e.self).(EntryStateNormalizer); ok && !values.DisplaysStateInBrowser() {
		return resolved.wireState, nil
	}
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

		return e.EntryWireState(value)
	})
}

// EntryWireState checks a scalar value, such as one item of a list, and
// returns its browser representation, or nil for a blank value.
func (e *EntryBase[Self]) EntryWireState(state any) (any, error) {
	value, err := e.EntryWireValue(state)
	if blank(value) {
		return nil, err
	}

	return value, err
}

// EntryWireValue checks a scalar and preserves blank strings in a list.
func (e *EntryBase[Self]) EntryWireValue(state any) (any, error) {
	wireState, ok := entryWireState(state)
	if !ok {
		return nil, fmt.Errorf("filament: entry %q requires a scalar value or nil, got %T", e.name, state)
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

func (c *Context) entryValue(name string) any {
	path := join(c.where.entryScope.subjectPath, name)
	if subject, ok := c.subjectInstance().(*map[string]any); ok {
		return entrySubjectState(*subject, path)
	}

	// Model projections keep nullable columns as native pointers.
	return displayValue(reflect.ValueOf(entrySubjectState(c.where.displayValues, path)))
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
