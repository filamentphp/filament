package filament

import (
	"context"
	"maps"
	"slices"
	"strings"
)

const templateItem = "__fi__"

type itemTemplateKey struct{}

// LocalItemSupport opts a component into local edits. Return the receiver
// only if rendering examples needs no callbacks or private data, or restrict
// a collection to its existing rows. Embedding does not opt in a wrapper.
type LocalItemSupport struct {
	Component    Component
	FixedDefault bool // A scalar field can supply a constant browser default.
	PreviewLimit int  // Maximum rows for a display component bound to form state.
	ExistingOnly bool // The server must render new rows.
}

type localItemComponent interface {
	LocalItemSupport() LocalItemSupport
}

type localItemField struct {
	Limit int    `json:"limit"`
	Mode  string `json:"mode"`
	// DefaultItems is how many empty items a new surrounding item starts
	// this collection with.
	DefaultItems int `json:"defaultItems,omitzero"`
	reorderOnly  bool
}

type localItems struct {
	Limit  int                        `json:"limit"`
	Fields map[string]*localItemField `json:"fields"`
	Schema []wireNode                 `json:"schema,omitempty"`
	State  map[string]any             `json:"state,omitzero"`
}

type itemTemplate struct {
	localItems
	paths    map[string]bool // Every field path, true for defaults to include.
	state    *FormState
	previews map[DisplayItemComponent]int
}

// A new outer row must be able to reproduce its entire subtree. Independent
// branches share the form budget, but not their rendering requirements.
type itemBranch struct {
	collections  []string
	existingOnly bool
	protected    bool
	preview      bool
}

func (f *formSettings) localItems(ctx context.Context, resolved *tree, rendered []wireNode) *localItems {
	limit, fixed := f.maxItemsForProcessing.Value()
	if !fixed || limit <= 0 || whereOf(ctx).disabled ||
		!slices.ContainsFunc(resolved.fields(), func(index int) bool { return resolved.entries[index].itemSchema() != nil }) {
		return nil
	}

	template := &itemTemplate{
		localItems: localItems{Limit: limit, Fields: map[string]*localItemField{}},
		paths:      map[string]bool{},
		state:      NewFormState(nil),
		previews:   map[DisplayItemComponent]int{},
	}
	schema := template.project(resolved, resolved.roots, rendered)
	if schema == nil {
		return nil
	}
	// A custom item's slots can add collections outside the declared schema.
	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		if entry.itemSchema() == nil || template.Fields[entry.path] != nil {
			continue
		}
		path := ""
		for segment := range strings.SplitSeq(entry.path, ".") {
			if template.Fields[path] != nil {
				segment = templateItem
			}
			path = join(path, segment)
		}
		if template.Fields[path] == nil {
			return nil
		}
	}
	// A dotted sibling under a collection is not a child of its item.
	for path := range template.paths {
		for parent := path; strings.Contains(parent, "."); {
			parent = parent[:strings.LastIndex(parent, ".")]
			if _, found := template.paths[parent]; found && !strings.HasPrefix(path, parent+"."+templateItem+".") {
				return nil
			}
		}
	}
	if !schemaHasExamples(schema) {
		for _, field := range template.Fields {
			if field.Mode != "server" {
				return &template.localItems
			}
		}

		return nil
	}

	// Keep the application's locale and translations, but do not inherit
	// the request's subjects or its loaded form values.
	ctx = context.WithValue(ctx, memoKey{}, (*memo)(nil))
	ctx = context.WithValue(ctx, itemTemplateKey{}, true)
	state := template.state
	example, err := resolveTree(schema, resolved.rootKeys, resolveMode{live: true, ctx: ctx, state: state})
	if err != nil {
		return nil
	}
	example.template = template
	for _, index := range example.fields() {
		entry := &example.entries[index]
		if entry.itemSchema() != nil && template.Fields[entry.path] == nil {
			return nil
		}
		if entry.itemSchema() != nil || !template.paths[entry.path] {
			continue
		}
		value, err := entry.field.defaultValue(example.contextFor(ctx, index, state), state)
		if err != nil {
			return nil
		}
		state.Set(entry.path, value)
	}
	example.values = copyState(state)
	template.State, err = flat(ctx, example, state)
	if err != nil {
		return nil
	}
	maps.DeleteFunc(template.State, func(path string, _ any) bool { return !template.paths[path] })
	template.Schema, err = example.renderRoots(ctx, state)
	if err != nil {
		return nil
	}

	return &template.localItems
}

// Reuse the visible layout's props without calling its renderer again.
// Other nodes retain only their position and type.
type projectedNode struct {
	ComponentBase[*projectedNode]
	node Node
}

func (n *projectedNode) Node() Node { return n.node }

func schemaHasExamples(schema *Schema) bool {
	return slices.ContainsFunc(schema.children(), func(component Component) bool {
		node, skipped := component.(*projectedNode)
		return !skipped || !node.hidden.value
	})
}

func (t *itemTemplate) project(resolved *tree, indexes []int, rendered []wireNode) *Schema {
	projected := &Schema{components: make([]Component, len(indexes))}
	for position, index := range indexes {
		entry := &resolved.entries[index]
		if entry.dynamic {
			return nil
		}
		node := &projectedNode{}
		node.hidden = fixed(true)
		projected.components[position] = node
		var current wireNode
		if position < len(rendered) {
			current = rendered[position]
			node.node.Type = current.Type
		}

		switch component := entry.component.(type) {
		case Field:
			branch := &itemBranch{}
			if hasTemplateItem(entry.path) || !t.field(branch, component, entry.path, entry.itemSchema(), nil) {
				return nil
			}
			if entry.itemSchema() == nil {
				if !t.projectChildren(resolved, entry, current, node) {
					return nil
				}

				continue
			}
			if branch.protected || branch.existingOnly {
				// A skipped preview could depend on another collection.
				if branch.preview {
					return nil
				}
				for _, path := range branch.collections {
					field := t.Fields[path]
					field.Mode, field.DefaultItems = "existing", 0
					if branch.protected {
						field.Mode = "server"
					} else if field.reorderOnly {
						field.Mode = "reorder"
					}
				}

				continue
			}
			for _, path := range branch.collections {
				t.state.Set(path, skeleton([]string{templateItem}))
			}
		case DisplayItemComponent:
			branch := &itemBranch{}
			if !entry.entryScope.fromState || !t.content(branch, component, "", nil) || branch.existingOnly || branch.protected {
				return nil
			}
		default:
			if !t.projectChildren(resolved, entry, current, node) {
				return nil
			}

			continue
		}
		projected.components[position] = entry.component
		projected.fromState, projected.inlineLabel = &entry.entryScope.fromState, &entry.entryScope.inlineLabel
	}

	return projected
}

func (t *itemTemplate) projectChildren(resolved *tree, entry *entry, current wireNode, node *projectedNode) bool {
	children := entry.children
	if entry.field != nil {
		children = entry.slots
	}
	if len(children) == 0 {
		return true
	}
	before := len(t.Fields)
	body := t.project(resolved, children, current.Schema)
	if body == nil {
		return false
	}
	hasExamples := schemaHasExamples(body)
	if before == len(t.Fields) && !hasExamples {
		return true
	}
	if current.Hidden || len(children) != len(current.Schema) {
		return false
	}
	// Only the server can apply an attribute's decisions.
	if entry.attributeCase() != nil {
		return false
	}
	var key, statePath string
	if field := entry.field; field != nil {
		if !localVisibility(field.hidden, field.disabled) {
			return false
		}
		// Field slots inherit the enclosing state path, not the field's name.
		key = field.fieldKey()
	} else {
		settings := settingsOf(entry.component)
		if settings == nil || !localVisibility(settings.hidden, settings.disabled) || hasTemplateItem(settings.ownKey()) || hasTemplateItem(settings.statePath) {
			return false
		}
		key, statePath = settings.ownKey(), settings.statePath
	}
	if hasExamples {
		node.hidden = fixed(false)
		node.node.Props = current.Props
		node.key, node.statePath, node.schema = key, statePath, fixed(body)
	}

	return true
}

func itemSupport(component Component) LocalItemSupport {
	if local, ok := component.(localItemComponent); ok {
		if support := local.LocalItemSupport(); support.Component == component {
			return support
		}
	}

	return LocalItemSupport{}
}

func (t *itemTemplate) field(branch *itemBranch, field Field, path string, setting *Prop[*Schema], owner *localItemField) bool {
	base := field.base()
	if _, found := t.paths[path]; found || hasTemplateItem(base.key) || hasTemplateItem(base.name) {
		return false
	}
	t.paths[path] = owner != nil
	if setting == nil && owner == nil {
		return true
	}

	if len(base.hints.hintSlots("")) > 0 || len(base.affixActions) > 0 || len(base.suffixActions) > 0 {
		return false
	}
	if len(base.contentSlots) > 0 && (owner == nil || base.hidden.using != nil || base.hidden.value) {
		return false
	}

	if owner != nil && field.DependsOnSiblingItems() {
		branch.existingOnly = true
		owner.reorderOnly = true
	}

	support := itemSupport(field)
	// Buttons and default modals can depend on the item's position or siblings.
	_, hasDefaultActions := field.(HasDefaultActions)
	if len(base.buttons) > 0 || len(base.surfaces) > 0 || hasDefaultActions || !localVisibility(base.hidden, base.disabled) || base.placement.hasCallbacks() || base.itemLayout.hasCallbacks() {
		branch.protected = true
	}
	if support.Component == nil || base.subject.set || base.relationship != nil || base.grow != nil && base.grow.hasCallback() || HasCallbacks(base.label, base.helperText, base.required, base.trim, base.stripCharacters, base.live, base.liveOnBlur, base.liveDebounce) || base.hasCallbacks() || base.hints.hasCallbacks() || slices.ContainsFunc(base.extraInput, func(setting Prop[map[string]string]) bool { return HasCallbacks(setting) }) {
		branch.existingOnly = true
	}
	if setting == nil {
		if !support.FixedDefault || base.fillUsing != nil || base.fieldDefault.dynamic() {
			t.paths[path], owner.Mode = false, "copy"
		}

		return true
	}

	limit, fixed := base.maxItemsForProcessing.Value()
	if !fixed || limit <= 0 || setting.dynamic() || base.hidden.using != nil || base.hidden.value {
		return false
	}
	if support.Component == nil {
		branch.protected = true
	}
	if support.ExistingOnly || field.ItemIdentity() != "" || base.fillUsing != nil {
		branch.existingOnly = true
	}
	local := &localItemField{Limit: limit, Mode: "create"}
	// Only the server can start a new item's collection with items it can't count.
	if count, ok := field.LocalDefaultItemCount(); !ok || count < 0 || count > limit {
		if owner != nil {
			owner.Mode = "copy"
		}
	} else if owner != nil {
		local.DefaultItems = count
	}
	t.Fields[path] = local
	branch.collections = append(branch.collections, path)

	return t.inspect(branch, setting.value, join(path, templateItem), local)
}

// Inspect even the descendants of unsupported rows: their collections still
// count against the same limit, and their previews must not go stale.
func (t *itemTemplate) inspect(branch *itemBranch, schema *Schema, parent string, owner *localItemField) bool {
	if schema.hasLazyLoadingConfiguration() {
		return false
	}
	if schema != nil && (schema.subject.set || schema.layout.hasCallbacks()) {
		branch.protected = true
	}
	for _, component := range schema.children() {
		if field, ok := component.(Field); ok {
			if owner == nil || !t.field(branch, field, join(parent, field.base().name), field.ItemSchema(), owner) {
				return false
			}
			// The enclosing row may not exist yet, so inspect its declared slots.
			for _, slot := range field.base().contentSlots {
				if slot.schema.dynamic() || !t.inspect(branch, slot.schema.value, parent, owner) {
					return false
				}
			}
		} else if !t.content(branch, component, parent, owner) {
			return false
		}
	}

	return true
}

func (t *itemTemplate) content(branch *itemBranch, component Component, parent string, owner *localItemField) bool {
	support := itemSupport(component)
	if support.Component == nil {
		branch.existingOnly = true
	}
	if _, action := component.(ActionGroupItem); action {
		branch.protected = true
	}
	settings := settingsOf(component)
	if settings == nil {
		return true
	}
	if settings.hasLazyLoadingConfiguration() || settings.lazyState.configured() || settings.schema.dynamic() || len(slotsOf(component, settings)) > 0 || hasTemplateItem(settings.ownKey()) || hasTemplateItem(settings.statePath) {
		return false
	}
	if settings.hidden.using != nil || settings.hidden.value {
		// A withheld subtree may contain collections the browser cannot count.
		return false
	}
	if settings.subject.set || settings.relationship != nil || len(settings.surfaces) > 0 || settings.disabled.dynamic() || settings.disabled.value || settings.placement.hasCallbacks() || settings.childLayout.hasCallbacks() {
		branch.protected = true
	}
	if settings.grow != nil && settings.grow.hasCallback() || settings.id.hasCallback() || slices.ContainsFunc(settings.extraAttributes, func(setting Prop[map[string]string]) bool { return HasCallbacks(setting) }) {
		branch.existingOnly = true
	}
	if display, ok := component.(DisplayItemComponent); ok {
		branch.preview = true
		t.previews[display] = support.PreviewLimit
		owner = nil
	}
	if settings.statePath != "" {
		parent = join(parent, settings.statePath)
	}

	return t.inspect(branch, settings.schema.value, parent, owner)
}

func localVisibility(hidden, disabled Prop[bool]) bool {
	return hidden.using == nil && !hidden.value && !disabled.dynamic() && !disabled.value
}

func hasTemplateItem(path string) bool {
	return slices.Contains(strings.Split(path, "."), templateItem)
}
