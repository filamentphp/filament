package filament

import (
	"maps"
	"slices"
	"strings"
	"time"

	"go.laravel.com/db"

	"github.com/filamentphp/filament-laravel-go/internal/slots"
)

// componentSettings are what every component that isn't a field or a form
// may have, which the page reads to walk, render and address it.
type componentSettings struct {
	surfaces surfaceSet
	key      string
	// nameKey is an entry's name, which keys it when a feature needs a key
	// and Key gives none. methods is whether the entry has component methods.
	nameKey                string
	methods                bool
	lazyState              lazyLoadedState
	id                     Prop[string]
	statePath              string
	statePathSet           bool
	placement              gridPlacement
	schema                 Prop[*Schema]
	childLayout            layoutSettings
	fieldRestriction       error
	slots                  []*slot
	slotLabel              *Prop[string]
	extraAttributes        []Prop[map[string]string]
	afterUpdated           func(ctx *Context) error
	afterUpdatedSet        bool
	hidden                 Prop[bool]
	grow                   *Prop[bool]
	disabled               Prop[bool]
	realtime               Prop[bool]
	lazyLoaded             Prop[bool]
	lazyLoadingPlaceholder Prop[*HTMLString]
	pollingInterval        Prop[*time.Duration]
	subject                subjectSetting
	subjectKey             *Prop[string]
	relationship           *relationshipSetting
	relationshipBinding    relationshipBinding
	relationshipCondition  Prop[bool]
	triggers               slotTriggers
}

// ComponentBase holds what components share, such as a key, the components
// inside them and whether they're hidden, and the setters for it. A custom
// component embeds it with itself as Self, as schemas.Section does, so the setters
// return the component and chain with its own. A component that needs none
// of it, such as one that only shows content, needs only a Node method.
type ComponentBase[Self any] struct {
	componentSettings

	self      Self
	leaf      string
	leafSlots []string
}

// NewComponentBase returns the base of the component self.
func NewComponentBase[Self any](self Self) ComponentBase[Self] {
	return ComponentBase[Self]{self: self, componentSettings: componentSettings{relationshipCondition: fixed(true)}}
}

// Surface registers separately mounted content.
func (c *ComponentBase[Self]) Surface(name string, modal Surface) Self {
	c.surfaces.set(name, modal)
	return c.self
}

// WithoutSurface removes a named surface from the component.
func (c *ComponentBase[Self]) WithoutSurface(name string) Self {
	c.surfaces.remove(name)
	return c.self
}

// NewLeafComponentBase rejects child schemas and child layout. Only the named slots are allowed.
func NewLeafComponentBase[Self any](self Self, kind string, allowedSlots ...string) ComponentBase[Self] {
	base := NewComponentBase(self)
	base.leaf = kind
	base.leafSlots = allowedSlots

	return base
}

// Subject replaces the inherited subject for this component and its children.
// Entries read from the new root unless previewing form state.
func (c *ComponentBase[Self]) Subject(subject *Subject) Self {
	c.subject = subjectSetting{set: true, value: requireSubject(subject)}

	return c.self
}

// WithoutSubject clears the inherited subject for this component and its
// children.
func (c *ComponentBase[Self]) WithoutSubject() Self {
	c.subject = subjectSetting{set: true}

	return c.self
}

// SubjectKey identifies the resolved subject for real-time updates instead of
// using its model identity. The key must be unique across the application.
func (c *ComponentBase[Self]) SubjectKey[V string | func(ctx *Context) (string, error)](key V) Self {
	c.subjectKey = new(NewProp[string](key))

	return c.self
}

// WithoutSubjectKey restores automatic identification of an observed model.
func (c *ComponentBase[Self]) WithoutSubjectKey() Self {
	c.subjectKey = nil

	return c.self
}

// Realtime refreshes this keyed, read-only page component when its subject
// changes. The subject resolver must authorize each read.
func (c *ComponentBase[Self]) Realtime[V bool | func(ctx *Context) (bool, error)](condition V) Self {
	c.realtime = NewProp[bool](condition)

	return c.self
}

// LazyLoaded defers rendering this keyed, read-only component until it enters the viewport.
func (c *ComponentBase[Self]) LazyLoaded[V bool | func(ctx *Context) (bool, error)](condition V) Self {
	c.lazyLoaded = NewProp[bool](condition)

	return c.self
}

// LazyLoadingPlaceholder replaces the component's loading indicator with decorative markup.
// A callback may return a nil *HTMLString to use the default indicator.
func (c *ComponentBase[Self]) LazyLoadingPlaceholder[V loadingPlaceholderContent](placeholder V) Self {
	c.lazyLoadingPlaceholder = loadingPlaceholderSetting(placeholder)

	return c.self
}

// WithoutLazyLoadingPlaceholder restores the default loading indicator.
func (c *ComponentBase[Self]) WithoutLazyLoadingPlaceholder() Self {
	c.lazyLoadingPlaceholder = Prop[*HTMLString]{}

	return c.self
}

// Poll refreshes this keyed, read-only component at interval, including inside
// a form. An interval callback may return a nil *time.Duration to disable polling.
// Intervals must be whole milliseconds from 1 through 2147483647.
func (c *ComponentBase[Self]) Poll[V time.Duration | func(ctx *Context) (time.Duration, error) | func(ctx *Context) (*time.Duration, error)](interval V) Self {
	switch interval := any(interval).(type) {
	case time.Duration:
		c.pollingInterval = fixed(&interval)
	case func(ctx *Context) (time.Duration, error):
		if interval == nil {
			panic("filament: Poll takes a callback, not nil")
		}
		c.pollingInterval = NewProp[*time.Duration](func(ctx *Context) (*time.Duration, error) {
			duration, err := interval(ctx)

			return &duration, err
		})
	case func(ctx *Context) (*time.Duration, error):
		c.pollingInterval = NewProp[*time.Duration](interval)
	}

	return c.self
}

// WithoutPolling removes a fixed interval or callback set with Poll.
func (c *ComponentBase[Self]) WithoutPolling() Self {
	c.pollingInterval = Prop[*time.Duration]{}

	return c.self
}

// Relationship loads and saves a singular relationship at StatePath,
// which defaults to the relationship's column name, such as `metadata` for
// "Metadata". Parent is explicit because the native model APIs require its
// static type. [ComponentBase.RelationshipPersistence] customizes it.
func (c *ComponentBase[Self]) Relationship[Parent, Related any](name string) Self {
	c.relationship = bindRelationship[Parent, Related](&c.relationshipBinding, name, false)
	if !c.statePathSet {
		c.statePath = db.ColumnName(name)
	}

	return c.self
}

// RelationshipPersistence adds checks or custom persistence to the
// [ComponentBase.Relationship], within the form's authorization, before or
// after it's set. Linked records require explicit authorization. For a morph_to
// relationship, pass one policy for each allowed concrete model.
func (c *ComponentBase[Self]) RelationshipPersistence[Related any](persistence *ModelPersistence[Related], others ...relationshipPolicy) Self {
	c.relationshipBinding.persistence, c.relationshipBinding.hasPersistence = persistence, true
	c.relationshipBinding.others = slices.Clone(others)
	c.relationship = c.relationshipBinding.setting()

	return c.self
}

// RelationshipRelatedModel chooses the native morph name to create for a missing link.
func (c *ComponentBase[Self]) RelationshipRelatedModel[V string | func(ctx *Context) (string, error)](name V) Self {
	setting := NewProp[string](name)
	c.relationshipBinding.relatedModel = &setting
	c.relationship = c.relationshipBinding.setting()

	return c.self
}

// WithoutRelationshipRelatedModel restores update-only morph_to persistence.
func (c *ComponentBase[Self]) WithoutRelationshipRelatedModel() Self {
	c.relationshipBinding.relatedModel = nil
	c.relationship = c.relationshipBinding.setting()

	return c.self
}

// RelationshipCondition controls writes of submitted singular relationship data.
// False skips creation, unlinks an independent record or deletes an owned record.
// It does not affect loading, visibility, disabled state or validation.
func (c *ComponentBase[Self]) RelationshipCondition[V bool | func(ctx *Context) (bool, error) | Expression[bool]](condition V) Self {
	c.relationshipCondition = NewProp[bool](condition)
	c.relationshipBinding.hasCondition = true

	return c.self
}

// Validate reports a [ComponentBase.RelationshipPersistence] that doesn't fit
// its [ComponentBase.Relationship]. A component that adds its own checks
// joins these.
func (c *ComponentBase[Self]) Validate() error { return c.relationshipBinding.validate() }

// Key sets the key that addresses the component on its page, for its
// methods and for partial renders. Keys nest: a component's absolute key is
// the keys of the keyed components around it, such as a form or a section
// with a key, each followed by a `.`, and then its own, such as
// `settings.preview`. Components without a key, such as most sections, add
// nothing to the keys inside them. The frontend receives the absolute key
// with the component's node.
func (c *ComponentBase[Self]) Key(key string) Self {
	c.key = key

	return c.self
}

// GetKey returns the key given to [ComponentBase.Key], or "" without one, so
// a component's Validate can check it, as Laravel PHP's getKey() does. An
// entry without one returns its name when it has slots, polling, real-time
// updates, lazy loading, surfaces, component methods or lazy-loaded state.
func (c *ComponentBase[Self]) GetKey() string {
	return c.ownKey()
}

// GetStatePath returns the state path given to [ComponentBase.StatePath], or
// for a singular relationship without one, the relationship's name.
func (c *ComponentBase[Self]) GetStatePath() string {
	return c.statePath
}

// GetSchema returns the components given to [ComponentBase.Schema], or nil
// when a callback works them out.
func (c *ComponentBase[Self]) GetSchema() *Schema {
	schema, _ := c.schema.Value()

	return schema
}

// HasDynamicSchema reports whether [ComponentBase.Schema] takes the
// components from a callback.
func (c *ComponentBase[Self]) HasDynamicSchema() bool {
	_, isFixed := c.schema.Value()

	return !isFixed
}

// StatePath nests fields and entry lookups inside the component under path.
// A `city` field or entry inside StatePath("address") uses `address.city`.
// Fields and previews start again at each form. Lookups on a map subject
// start again where the subject is bound.
func (c *ComponentBase[Self]) StatePath(path string) Self {
	c.statePath = path
	c.statePathSet = true

	return c.self
}

// ColumnSpan updates the component's span in its parent schema. An int
// sets a default of one and the given span from 64rem. [ColumnSpans] sets
// individual breakpoints. Invalid spans and empty maps panic.
func (c *ComponentBase[Self]) ColumnSpan[V spanSetting](span V) Self {
	c.placement.span = c.placement.span.add("columnSpan", span)

	return c.self
}

// ColumnSpanFull spans every column by default, retaining larger breakpoints.
func (c *ComponentBase[Self]) ColumnSpanFull() Self {
	return c.ColumnSpan(ColumnSpans{"default": {Full: true}})
}

// ColumnStart sets the first grid column, counting from one.
func (c *ComponentBase[Self]) ColumnStart[V columnSetting](start V) Self {
	c.placement.start = c.placement.start.add("columnStart", start)

	return c.self
}

// ColumnOrder changes visual order without changing keyboard or reading order.
func (c *ComponentBase[Self]) ColumnOrder[V columnSetting](order V) Self {
	c.placement.order = c.placement.order.add("columnOrder", order)

	return c.self
}

// GridContainer makes the component a container for responsive grid queries.
func (c *ComponentBase[Self]) GridContainer[V bool | func(*Context) (bool, error)](condition V) Self {
	c.placement.container = NewProp[bool](condition)

	return c.self
}

// Columns overrides [Schema.Columns] for the immediate children, even when
// Schema is set later or returns a schema from a callback. Slots are independent.
func (c *ComponentBase[Self]) Columns[V columnSetting](columns V) Self {
	c.childLayout.columns = c.childLayout.columns.add("columns", columns)

	return c.self
}

// Gap overrides [Schema.Gap] for the immediate children, independently of Columns.
func (c *ComponentBase[Self]) Gap[V spacingSetting](gap V) Self {
	c.childLayout.gap = newSpacing(gap)

	return c.self
}

// WithoutGap restores the child schema's gap setting.
func (c *ComponentBase[Self]) WithoutGap() Self {
	c.childLayout.gap = nil

	return c.self
}

// Dense overrides [Schema.Dense] for the immediate children.
func (c *ComponentBase[Self]) Dense[V spacingSetting](dense V) Self {
	c.childLayout.dense = newSpacing(dense)

	return c.self
}

// WithoutDense restores the child schema's density setting.
func (c *ComponentBase[Self]) WithoutDense() Self {
	c.childLayout.dense = nil

	return c.self
}

// Schema sets the components inside the component: a slice, a [Schema], or
// a callback returning either that works them out from ctx when the form
// renders, submits or runs
// a method, such as different fields for each type of account. Make the
// fields it reads Live to show the change at once. A field that appears
// starts with its default, and one that disappears leaves the form's state,
// validation and submission. A callback's components' keys can't be checked
// when the app starts, so two with the same key fail the request instead.
// The values it reads come from the browser, so a user can make any of its
// branches appear, submit the values of its fields and call their methods.
// Decide what the user may change from the request, such as their
// permissions, never from the form's state alone.
func (c *ComponentBase[Self]) Schema[V SchemaContent](schema V) Self {
	c.schema = schemaSetting(schema)

	return c.self
}

// Slot replaces a named child schema with text, components or a schema.
// The name namespaces child keys and state paths. Its callback reads the
// owner's child state scope; child callbacks read the slot's nested scope.
func (c *ComponentBase[Self]) Slot[V SlotContent](name string, schema V) Self {
	if name == "" || !slotLetter(name[0]) {
		panic("filament: invalid slot name")
	}
	for index := range len(name) {
		character := name[index]
		if !slotLetter(character) && (character < '0' || character > '9') && character != '_' && character != '-' {
			panic("filament: invalid slot name")
		}
	}
	child := newContentSlot(name, schema)
	if index := slices.IndexFunc(c.slots, func(existing *slot) bool { return existing.name == name }); index >= 0 {
		c.slots[index] = child
	} else {
		c.slots = append(c.slots, child)
	}

	return c.self
}

// withoutSlot removes the slot called name, if there is one.
func (c *ComponentBase[Self]) withoutSlot(name string) {
	c.slots = slices.DeleteFunc(c.slots, func(existing *slot) bool { return existing.name == name })
}

type slotRemover interface{ withoutSlot(name string) }

func init() {
	slots.BindLabel = func(component, label any) {
		component.(baseComponent).componentBase().slotLabel = label.(*Prop[string])
	}
	slots.Without = func(component any, name string) { component.(slotRemover).withoutSlot(name) }
	slots.SmallTriggers = func(component any, name string) {
		for _, child := range component.(baseComponent).componentBase().slots {
			if child.name == name {
				child.smallTriggers()
				return
			}
		}
	}
}

// ID sets the HTML ID of the outer element independently of the component key.
func (c *ComponentBase[Self]) ID[V string | func(ctx *Context) (string, error)](id V) Self {
	c.id = NewProp[string](id)

	return c.self
}

// WithoutID removes the ID setting, leaving any ID in ExtraAttributes intact.
func (c *ComponentBase[Self]) WithoutID() Self {
	return c.ID("")
}

// ExtraAttributes sets HTML attributes for the component's outer element,
// such as {"data-section": "billing"}, replacing those set before: a map, or
// a callback that works them out from ctx. The element's own attributes win,
// except class, which joins them, and the browser ignores event handler
// attributes. An empty value adds an attribute without a value.
func (c *ComponentBase[Self]) ExtraAttributes[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) Self {
	c.extraAttributes = []Prop[map[string]string]{attributeSetting(attributes)}

	return c.self
}

// MergeExtraAttributes adds HTML attributes for the component's outer element
// to those set before, as [ComponentBase.ExtraAttributes] takes them. A later
// class joins an earlier one, and other names replace earlier values.
func (c *ComponentBase[Self]) MergeExtraAttributes[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) Self {
	c.extraAttributes = append(c.extraAttributes, attributeSetting(attributes))

	return c.self
}

func attributeSetting[V map[string]string | func(ctx *Context) (map[string]string, error)](attributes V) Prop[map[string]string] {
	if fixedAttributes, ok := any(attributes).(map[string]string); ok {
		return fixed(maps.Clone(fixedAttributes))
	}

	return NewProp[map[string]string](attributes)
}

func resolveAttributesWithID(ctx *Context, settings []Prop[map[string]string], id Prop[string]) (map[string]any, error) {
	attributes, err := resolveAttributes(ctx, settings)
	if err != nil {
		return nil, err
	}
	value, err := id.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	value = strings.Map(func(character rune) rune {
		if character <= ' ' || character == 0x7f || strings.ContainsRune("<>\"'`", character) {
			return -1
		}

		return character
	}, value)
	if value != "" {
		if attributes == nil {
			attributes = map[string]any{}
		}
		attributes["id"] = value
	}

	return attributes, nil
}

// resolveAttributes merges attribute settings in order. A later class joins
// an earlier one, other names replace earlier values, and an empty value is
// sent as true, an attribute without a value.
func resolveAttributes(ctx *Context, settings []Prop[map[string]string]) (map[string]any, error) {
	merged := map[string]string{}
	for _, setting := range settings {
		attributes, err := setting.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		for name, value := range attributes {
			if class, ok := merged[name]; ok && name == "class" {
				value = class + " " + value
			}
			merged[name] = value
		}
	}
	if len(merged) == 0 {
		return nil, nil
	}

	attributes := make(map[string]any, len(merged))
	for name, value := range merged {
		attributes[name] = value
		if value == "" {
			attributes[name] = true
		}
	}

	return attributes, nil
}

func slotLetter(character byte) bool {
	return character >= 'a' && character <= 'z' || character >= 'A' && character <= 'Z'
}

type slot struct {
	ComponentBase[*slot]
	name         string
	fixedActions *Schema
}

func newContentSlot[V SlotContent](name string, content V) *slot {
	child := &slot{name: name}
	child.ComponentBase = NewComponentBase(child)
	child.schema = schemaSetting(content)

	return child.Key(name).StatePath(name)
}

func (s *slot) smallTriggers() {
	var action Trigger = (&Link{}).Size(SizeSmall)
	if s.name == "prefixActions" || s.name == "suffixActions" {
		action = (&IconButton{}).Size(SizeSmall)
	}
	s.defaultTriggers(action, (&IconButton{}).Size(SizeSmall))
}

func (s *slot) Node() Node {
	return Node{Type: "slot", Props: map[string]any{"slot": s.name}}
}

// AfterStateUpdated runs hook after a field inside the component changes,
// once that field's own hooks ran. It runs once in a request, however many
// fields inside the component changed, after their own hooks and before
// those of the components around it. It reads and sets values relative to
// the component, with ctx.Get and ctx.Set, and its ctx.Old is nil. Calling it
// again adds another hook, which runs after the earlier ones. It panics for a
// nil hook.
func (c *ComponentBase[Self]) AfterStateUpdated(hook func(ctx *Context) error) Self {
	c.afterUpdated = chainHooks(c.afterUpdated, hook)
	c.afterUpdatedSet = true

	return c.self
}

// ClearAfterStateUpdatedHooks removes all hooks added to this component with AfterStateUpdated.
func (c *ComponentBase[Self]) ClearAfterStateUpdatedHooks() Self {
	c.afterUpdated = nil
	c.afterUpdatedSet = true

	return c.self
}

// Hidden sets whether the component and everything inside it are hidden: a
// bool, a callback that works it out from ctx each time the form renders,
// submits or runs a method, or an [Expression] that the browser follows as the
// user changes the form, such as State("has_company").IsTrue().Not().
// Hidden components don't render, their fields aren't validated or
// submitted, and their methods can't be called. They keep their place, so
// they show there again.
func (c *ComponentBase[Self]) Hidden[V bool | func(ctx *Context) (bool, error) | Expression[bool]](hidden V) Self {
	c.hidden = NewProp[bool](hidden)

	return c.self
}

// Grow controls whether this child fills the available space in a Flex layout.
func (c *ComponentBase[Self]) Grow[V bool | func(ctx *Context) (bool, error) | Expression[bool]](condition V) Self {
	c.grow = new(NewProp[bool](condition))

	return c.self
}

// WithoutGrow restores the parent layout's default growth.
func (c *ComponentBase[Self]) WithoutGrow() Self {
	c.grow = nil

	return c.self
}

// Visible sets whether the component shows, the opposite of Hidden.
func (c *ComponentBase[Self]) Visible[V bool | func(ctx *Context) (bool, error) | Expression[bool]](visible V) Self {
	c.hidden = not(NewProp[bool](visible))

	return c.self
}

// Disabled sets whether every field inside the component, and its writing
// methods and theirs, are disabled, and takes what Hidden takes. The form's
// state comes from the browser, so decide from the request, such as the
// user's permissions, when it protects values.
func (c *ComponentBase[Self]) Disabled[V bool | func(ctx *Context) (bool, error) | Expression[bool]](disabled V) Self {
	c.disabled = NewProp[bool](disabled)

	return c.self
}

func (c *ComponentBase[Self]) componentBase() *componentSettings {
	if c.leaf != "" {
		children, fixed := c.schema.Value()
		if !fixed || c.childLayout.configured() ||
			slices.ContainsFunc(c.slots, func(child *slot) bool { return !slices.Contains(c.leafSlots, child.name) }) ||
			(children != nil && (len(children.components) > 0 || children.layout.configured())) {
			panic("filament: " + c.leaf + " cannot contain a schema")
		}
	}

	return &c.componentSettings
}

// baseComponent is a component that embeds a [ComponentBase].
type baseComponent interface {
	Component
	componentBase() *componentSettings
}

// settingsOf returns the shared settings of a component that embeds a
// [ComponentBase], or nil.
// A plain entry stays unkeyed, so a preview can share its field's name.
func (c *componentSettings) ownKey() string {
	if c.key == "" && c.nameKey != "" && c.needsKey() {
		return c.nameKey
	}

	return c.key
}

// needsKey reports whether a feature addresses the component by its key.
func (c *componentSettings) needsKey() bool {
	schema, fixed := c.schema.Value()

	return len(c.slots) > 0 || len(c.surfaces) > 0 || c.methods || c.hasPollingConfiguration() || c.hasRealtimeConfiguration() ||
		c.hasLazyLoadingConfiguration() || c.lazyState.configured() || fixed && schema.hasLazyLoadingConfiguration()
}

func settingsOf(component Component) *componentSettings {
	if component, ok := component.(baseComponent); ok {
		return component.componentBase()
	}

	return nil
}
