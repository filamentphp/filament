package filament

import (
	"context"
	"maps"
	"slices"
	"strings"
)

const templateItem = "__fi__"

// LocalItemSupport opts a component into rendering with synthetic items.
// Return the receiver only if rendering needs no application callbacks or
// private data. An embedded component cannot opt its wrapper in implicitly.
type LocalItemSupport struct {
	Component    Component
	FixedDefault bool // A scalar field can supply a constant browser default.
	PreviewLimit int  // Maximum rows for a display component bound to form state.
}

type localItemComponent interface {
	LocalItemSupport() LocalItemSupport
}

type localItemField struct {
	Limit int  `json:"limit"`
	Add   bool `json:"add"`
}

type localItems struct {
	Limit  int                       `json:"limit"`
	Fields map[string]localItemField `json:"fields"`
	Schema []wireNode                `json:"schema,omitempty"`
	State  map[string]any            `json:"state,omitzero"`
}

type itemTemplate struct {
	localItems
	paths          map[string]bool
	state          *FormState
	nonLive        bool
	dynamicDefault bool
	previews       map[DisplayItemComponent]int
}

func (f *formSettings) localItems(ctx context.Context, resolved *tree) *localItems {
	limit, fixed := f.itemLimit.Value()
	if !fixed || limit <= 0 || whereOf(ctx).disabled || f.persistence != nil || f.subject.set ||
		!slices.ContainsFunc(resolved.fields(), func(index int) bool { return resolved.entries[index].itemSchema() != nil }) {
		return nil
	}

	template := &itemTemplate{
		localItems: localItems{Limit: limit, Fields: map[string]localItemField{}},
		paths:      map[string]bool{},
		state:      NewFormState(nil),
		previews:   map[DisplayItemComponent]int{},
	}
	if !template.inspect(f.schema, "") || !template.nonLive || template.dynamicDefault && len(template.previews) > 0 {
		return nil
	}
	// A dotted sibling under a collection is not a child of its item.
	for path := range template.paths {
		for parent := path; strings.Contains(parent, "."); {
			parent = parent[:strings.LastIndex(parent, ".")]
			if template.paths[parent] && !strings.HasPrefix(path, parent+"."+templateItem+".") {
				return nil
			}
		}
	}
	if template.dynamicDefault {
		return &template.localItems
	}

	// Keep the example independent of request memoization and loaded values.
	// Example rows do not consume the actual form's item budget.
	state := template.state
	example, err := resolveTree(f.schema, resolved.rootKeys, resolveMode{live: true, ctx: ctx, state: state})
	if err != nil {
		return nil
	}
	example.template = template
	for _, index := range example.fields() {
		entry := &example.entries[index]
		if entry.itemSchema() != nil || !hasTemplateItem(entry.path) {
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
	maps.DeleteFunc(template.State, func(path string, _ any) bool { return !hasTemplateItem(path) })
	template.Schema, err = example.renderRoots(ctx, state)
	if err != nil {
		return nil
	}
	for path, field := range template.Fields {
		field.Add = true
		template.Fields[path] = field
	}

	return &template.localItems
}

// Inspect declarations before resolving anything, including descendants of
// empty collections and previews that the current render never visited.
func (t *itemTemplate) inspect(schema *Schema, parent string) bool {
	if schema != nil && schema.subject.set {
		return false
	}
	for _, component := range schema.children() {
		local, ok := component.(localItemComponent)
		if !ok {
			return false
		}
		support := local.LocalItemSupport()
		if support.Component != component {
			return false
		}
		if field, ok := component.(Field); ok {
			if !t.field(field, parent, support.FixedDefault) {
				return false
			}

			continue
		}
		settings := settingsOf(component)
		if settings == nil || settings.subject.set || settings.relationship != nil || len(settings.slots) != 0 || settings.schema.dynamic() ||
			!localVisibility(settings.hidden, settings.disabled) || hasTemplateItem(settings.key) || hasTemplateItem(settings.statePath) {
			return false
		}
		if display, ok := component.(DisplayItemComponent); ok {
			t.previews[display] = support.PreviewLimit
		}
		container := parent
		if settings.statePath != "" {
			container = join(parent, settings.statePath)
		}
		if !t.inspect(settings.schema.value, container) {
			return false
		}
	}

	return true
}

func (t *itemTemplate) field(field Field, parent string, fixedDefault bool) bool {
	base := field.base()
	path := join(parent, base.name)
	if t.paths[path] || hasTemplateItem(base.name) || hasTemplateItem(base.key) || base.subject.set ||
		base.relationship != nil || field.ItemIdentity() != "" ||
		!localVisibility(base.hidden, base.disabled) || HasCallbacks(base.label, base.helperText, base.required, base.live) {
		return false
	}
	t.paths[path] = true
	setting := field.ItemSchema()
	if setting == nil {
		if hasTemplateItem(parent) && (!fixedDefault || base.fillUsing != nil) {
			t.dynamicDefault = true
		}

		return true
	}
	limit, fixed := base.itemLimit.Value()
	if !fixed || limit <= 0 || setting.dynamic() || base.fillUsing != nil {
		return false
	}
	// Even live collections contribute to the total and can contain local ones.
	t.nonLive = t.nonLive || base.live.value == nil
	t.Fields[path] = localItemField{Limit: limit}
	t.state.Set(path, skeleton([]string{templateItem}))

	return t.inspect(setting.value, join(path, templateItem))
}

func localVisibility(hidden, disabled Prop[bool]) bool {
	return hidden.using == nil && !hidden.value && !disabled.dynamic() && !disabled.value
}

func hasTemplateItem(path string) bool {
	return slices.Contains(strings.Split(path, "."), templateItem)
}
