package filament

import (
	"cmp"
	"context"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// wireNode is one component of a schema as the frontend receives it, as
// `SchemaComponent` in `ui/core/contract.ts` types it: the type and props
// that the component's [Node] or [Renderer] returns, and what the page works
// out itself: the absolute key of a form, a field or a component with a key,
// whether it's hidden, the [Expression] that hides it in the browser as the user
// changes the form and those of its props, by name, and the components
// inside it.
type wireNode struct {
	Surfaces        map[string]modalDefinition `json:"surfaces,omitempty"`
	Realtime        *realtimeSubscription      `json:"realtime,omitempty"`
	LazyLoaded      *lazyLoading               `json:"lazyLoaded,omitempty"`
	PollingInterval int                        `json:"pollingInterval,omitzero"`
	PageState       []string                   `json:"pageState,omitempty"`
	Type            string                     `json:"type"`
	Key             string                     `json:"key,omitempty"`
	Hidden          bool                       `json:"hidden,omitzero"`
	HiddenWhen      *expressionNode            `json:"hiddenWhen,omitempty"`
	Grow            *bool                      `json:"grow,omitempty"`
	GrowWhen        *expressionNode            `json:"growWhen,omitempty"`
	ItemsFrom       string                     `json:"itemsFrom,omitempty"`
	Props           any                        `json:"props"`
	Expressions     map[string]*expressionNode `json:"expressions,omitempty"`
	Schema          []wireNode                 `json:"schema,omitempty"`
	SchemaLayout    schemaLayout               `json:"schemaLayout,omitzero"`
	wireGridPlacement
}

// hiddenNode is a hidden component as the frontend receives it: in its
// place, without props, so it shows there again. Its page sets its key.
func hiddenNode(kind string) wireNode {
	return wireNode{Type: kind, Hidden: true, Props: struct{}{}}
}

// The collection owns the item's presentation, but not its key.
func (t *tree) renderItem(here *Context, entry *entry, state *FormState) (wireNode, error) {
	inside := here.where
	inside.container = with(entry.container, entry.item)

	field := t.entries[entry.parent].field
	// During fill an item can still be missing the values that choose its
	// fields. Check the settled row here, even when rendered by key alone.
	if entry.dynamic && !here.where.rendersHidden {
		if err := validateItemSchema(field.Field, len(entry.children)); err != nil {
			return wireNode{}, err
		}
	}

	settings, err := field.ItemProps(at(here, inside, copyState(state)))
	if err != nil {
		return wireNode{}, err
	}

	props, exprs, err := resolveProps(at(here, inside, state), settings)
	if err != nil {
		return wireNode{}, err
	}

	if props == nil {
		props = map[string]any{}
	}

	props["item"] = entry.item
	delete(exprs, "item")

	return wireNode{Type: field.ItemType(), Props: props, Expressions: exprs}, nil
}

func (t *tree) renderRoots(ctx context.Context, state *FormState) ([]wireNode, error) {
	return t.renderAll(ctx, t.roots, state)
}

func (t *tree) renderAll(ctx context.Context, indexes []int, state *FormState) ([]wireNode, error) {
	if err := t.requestDisplayAttributes(ctx, indexes, state); err != nil {
		return nil, err
	}
	nodes := make([]wireNode, 0, len(indexes))

	for _, index := range indexes {
		node, err := t.render(ctx, index, state, nil)
		if err != nil {
			return nil, err
		}

		nodes = append(nodes, node)
	}

	return nodes, nil
}

// renderKeys returns the components with these absolute keys, as the
// frontend receives them, by key. A key that no component has fails the
// request.
func (t *tree) renderKeys(ctx context.Context, keys []string, state *FormState) (map[string]wireNode, error) {
	nodes := map[string]wireNode{}

	for _, key := range keys {
		index := t.indexOf(key)
		if index < 0 {
			return nil, fmt.Errorf("filament: no component has the key %q to render again", key)
		}

		// A schema callback may have changed the headings or switched the
		// collection out of table mode entirely. Only promote whole items.
		if item := &t.entries[index]; item.item != "" {
			owner := &t.entries[item.parent]
			if owner.fromDynamicSchema || owner.field.ShouldRenderWithItem() {
				index, key = item.parent, owner.key
			}
		}
		if _, rendered := nodes[key]; rendered {
			continue
		}

		node, err := t.render(ctx, index, state, nil)
		if err != nil {
			return nil, err
		}

		nodes[key] = node
	}

	return nodes, nil
}

// Only the target of a load or refresh bypasses lazy loading, not its children.
type targetRead struct {
	updates *realtimeSubscription
	// loaded is a group's value for a lazy-loaded entry, already authorized.
	loaded *loadedEntryState
}

func (t *tree) renderContent(ctx context.Context, index int, state *FormState, read *targetRead) (wireNode, error) {
	entry := &t.entries[index]

	here, err := t.contextAround(ctx, index, state)
	if err != nil {
		return wireNode{}, err
	}

	if form := entry.form(); form != nil {
		flags, err := t.own(ctx, index, state)
		if err != nil {
			return wireNode{}, err
		}

		if here.where.rendersHidden || flags.hidden && flags.hiddenWhen == nil {
			node := hiddenNode("form")
			node.Key = entry.key

			return node, nil
		}

		// A form inside a disabled component is disabled, and the browser
		// can't follow that.
		disabled := here.where.disabled || flags.disabled

		node, err := form.render(at(ctx, where{disabled: disabled, locked: disabled}, nil), entry.key, t.fillTargets[entry.key])
		node.HiddenWhen = flags.hiddenWhen
		if err == nil {
			err = node.resolveGrowth(here, form.grow)
		}

		return node, err
	}

	var (
		node            wireNode
		itemColumns     Columns
		hiddenWhen      *expressionNode
		rows            []wireNode
		updates         *realtimeSubscription
		loading         *lazyLoading
		pollingInterval int
	)

	layoutContext := here
	switch component := entry.component.(type) {
	case nil:
		if node, err = t.renderItem(here, entry, state); err != nil {
			return wireNode{}, err
		}
		layoutContext = t.schemaContext(here, index)
		if read == nil && entry.lazySchema != nil {
			if loading, err = t.lazyLoading(here, index); err != nil {
				return wireNode{}, err
			}
		}
	case Field:
		if node, err = entry.field.render(at(here, here.where, state)); err != nil {
			return wireNode{}, err
		}
	case baseComponent:
		flags, err := t.own(ctx, index, state)
		if err != nil {
			return wireNode{}, err
		}

		// The browser hides and shows a component an Expression hides, so it
		// needs its props and those of the components inside it.
		if here.where.rendersHidden || flags.hidden && flags.hiddenWhen == nil {
			node = hiddenNode(component.Node().Type)

			break
		}

		settings := component.componentBase()
		if read != nil && read.loaded == nil {
			// A refresh of a grouped entry still reads its state through the group.
			if node, grouped, err := t.refreshGroupedState(ctx, here, index, state, read.updates); grouped || err != nil {
				return node, err
			}
		}
		if read != nil {
			updates = read.updates
		} else {
			loading, err = t.lazyLoading(here, index)
			if err != nil {
				return wireNode{}, err
			}
		}
		if loading == nil {
			pollingInterval, err = t.pollingInterval(here, index)
			if err != nil {
				return wireNode{}, err
			}
			if updates == nil && !here.where.hidden && !flags.hidden {
				updates, err = t.subscription(here, index)
				if err != nil {
					return wireNode{}, err
				}
			}
		} else if loading.Target == "component" {
			node = wireNode{Key: cmp.Or(loading.key, entry.key), Type: component.Node().Type, Props: struct{}{}, HiddenWhen: flags.hiddenWhen, LazyLoaded: loading}
			if node.wireGridPlacement, err = settings.placement.resolve(here); err != nil {
				return wireNode{}, err
			}
			if err := node.resolveGrowth(here, settings.grow); err != nil || loading.Entry == nil {
				return node, err
			}
			if node.SchemaLayout, err = entry.schemaLayout.resolve(here); err != nil {
				return wireNode{}, err
			}
			// A deferred entry keeps its children, so the form still finds their fields.
			children := entry.children
			if loading.body {
				children = t.namedSlots(index)
			}
			node.Schema, err = t.renderAll(ctx, children, state)

			return node, err
		}

		hiddenWhen = flags.hiddenWhen
		if read != nil && read.loaded != nil {
			here.where.loadedState = read.loaded
			here.subject = read.loaded.subject
		} else if err := readDisplay(here, entry, component); err != nil {
			return wireNode{}, err
		}
		var itemsFrom string
		if display, ok := component.(DisplayItemComponent); ok {
			items, err := displayItemsAt(here, display)
			if err != nil {
				return wireNode{}, err
			}
			if template := here.where.tree.template; template != nil {
				itemsFrom = strings.Join(items.preview, ".")
				source, found := template.Fields[itemsFrom]
				if !found || items.Len() != 1 || template.previews[display] < min(source.Limit, template.Limit) {
					return wireNode{}, fmt.Errorf("filament: cannot preview local items from %q", itemsFrom)
				}
			}
			itemColumns = items.Columns
			rows, err = t.renderDisplayItems(here, index, display, items)
			if err != nil {
				return wireNode{}, err
			}
		}

		presentation := here.Clone()
		if node, err = renderNode(component, presentation); err != nil {
			return wireNode{}, err
		}
		// Reuse the entry's projection, never writes made by a custom renderer.
		if presentation.where.entryState != nil {
			layoutContext = at(here, here.where, state)
			layoutContext.where.entryState = presentation.where.entryState
		}
		node.ItemsFrom = itemsFrom
		attributes, err := resolveAttributesWithID(at(here, here.where, state), settings.extraAttributes, settings.id)
		if err != nil {
			return wireNode{}, err
		}
		if node.Props, err = withProp(node.Props, "extraAttributes", attributes); err != nil {
			return wireNode{}, err
		}
		switch component.(type) {
		case ActionGroupItem, interface{ InheritsDisabledState() }:
			if props, ok := node.Props.(map[string]any); ok && props["disabled"] != nil {
				// A custom Node can return the same props on every request.
				props = maps.Clone(props)
				node.Props = props
				props["disabled"] = here.where.disabled || flags.disabled
				delete(node.Expressions, "disabled")
				if !here.where.locked && (!flags.disabled || flags.disabledWhen != nil) {
					node.Expressions = disabledExpressions(node.Expressions, here.where.disabledWhen, flags.disabledWhen)
				}
			}
		}
	default:
		if node, err = renderNode(component, at(here, here.where, copyState(state))); err != nil {
			return wireNode{}, err
		}
	}

	node.Key = entry.key

	if hiddenWhen != nil {
		node.HiddenWhen = hiddenWhen
	}

	if node.Hidden {
		return node, nil
	}

	var growth *Prop[bool]
	if entry.field != nil {
		growth = entry.field.grow
		node.wireGridPlacement, err = entry.field.placement.resolve(here)
	} else if settings := settingsOf(entry.component); settings != nil {
		growth = settings.grow
		node.wireGridPlacement, err = settings.placement.resolve(layoutContext)
	}
	if err != nil {
		return wireNode{}, err
	}
	if err := node.resolveGrowth(here, growth); err != nil {
		return wireNode{}, err
	}
	// Actions keep their natural width in a flex layout unless they opt in to growth.
	_, action := entry.component.(actionComponent)
	_, group := entry.component.(interface{ actionGroup() })
	if growth == nil && (action || group) {
		node.Grow = new(bool)
	}

	node.Realtime = updates
	node.LazyLoaded = loading
	node.PollingInterval = pollingInterval
	if node.SchemaLayout, err = entry.schemaLayout.resolve(layoutContext); err != nil {
		return wireNode{}, err
	}
	if len(itemColumns) > 0 {
		node.SchemaLayout.Columns = itemColumns
	}

	surfaces := entry.surfaces
	if provider, ok := entry.component.(HasDefaultActions); ok {
		if surfaces, err = fieldSurfaces(here, provider); err != nil {
			return wireNode{}, err
		}
	}
	if node.Surfaces, err = surfaces.render(here); err != nil {
		return wireNode{}, err
	}
	indexes := entry.children
	if loading != nil {
		indexes = slices.Concat(entry.buttons, t.namedSlots(index))
	} else if len(entry.slots) > 0 || len(entry.buttons) > 0 {
		indexes = slices.Concat(entry.slots, entry.buttons, indexes)
	}
	children, err := t.renderAll(ctx, indexes, state)
	if err != nil {
		return wireNode{}, err
	}

	node.Schema = append(children, rows...)

	return node, nil
}

func (t *tree) namedSlots(index int) []int {
	var slots []int
	for _, child := range t.entries[index].children {
		if _, named := t.entries[child].component.(*slot); named {
			slots = append(slots, child)
		}
	}

	return slots
}

func (n *wireNode) resolveGrowth(ctx *Context, setting *Prop[bool]) error {
	if setting == nil {
		return nil
	}
	value, err := setting.Resolve(ctx)
	if err != nil {
		return err
	}
	n.Grow = &value
	n.GrowWhen = setting.exprAt(ctx.where.container)

	return nil
}

// renderNode returns component as the frontend receives it, for ctx: its
// [Renderer]'s node, with each [Prop] in the map of props it returns replaced
// by its value and its [Expression] sent to the browser, or the node its Node
// returns.
func renderNode(component Component, ctx *Context) (wireNode, error) {
	if participant, ok := component.(presenceComponent); ok {
		session, err := presenceFor(ctx, participant.PresenceAudience())
		props := map[string]any{}
		if session != nil && session.identity != "" {
			props["subscription"] = session.subscription
		}

		return wireNode{Type: component.Node().Type, Props: props}, err
	}
	renderer, ok := component.(Renderer)
	if !ok {
		node := component.Node()

		return wireNode{Type: node.Type, Props: propsOrEmpty(node.Props)}, nil
	}

	node, err := renderer.Render(ctx)
	if err != nil {
		return wireNode{}, err
	}

	settings, ok := node.Props.(map[string]any)
	if !ok || settings == nil {
		return wireNode{Type: node.Type, Props: propsOrEmpty(node.Props)}, nil
	}

	props, exprs, err := resolveProps(ctx, settings)
	if err != nil {
		return wireNode{}, err
	}

	return wireNode{Type: node.Type, Props: props, Expressions: exprs}, nil
}

// withProp returns a copy of props with the named value added, or props
// unchanged for an empty value, leaving the map a Node or Render returned
// as it was.
func withProp(props any, name string, value map[string]any) (any, error) {
	if len(value) == 0 {
		return props, nil
	}

	object, ok := props.(map[string]any)
	if ok {
		object = maps.Clone(object)
	} else {
		var err error
		if object, err = wire.Object(props); err != nil {
			return nil, err
		}
	}
	if object == nil {
		object = map[string]any{}
	}
	object[name] = value

	return object, nil
}

// propsOrEmpty returns props, or an empty object for none, such as a nil
// map, since the frontend's props are always an object.
func propsOrEmpty(props any) any {
	if props == nil {
		return struct{}{}
	}

	if value := reflect.ValueOf(props); (value.Kind() == reflect.Map || value.Kind() == reflect.Pointer) && value.IsNil() {
		return struct{}{}
	}

	return props
}

// render returns the field as the frontend receives it, for the values
// ctx.State, at the place in the form that ctx is for: its own props from
// Props, and those every field has.
func (f *formField) render(ctx *Context) (wireNode, error) {
	resolved, err := f.resolve(ctx, ctx.State)
	if err != nil {
		return hiddenNode(f.kind), err
	}

	where := ctx.where
	hiddenWhen := f.hidden.exprAt(where.container)

	// Its own settings, apart from those of the components around it.
	ownHidden, ownDisabled := resolved.hidden, resolved.disabled
	if where.hidden {
		if ownHidden, err = f.ownHidden(ctx, ctx.State); err != nil {
			return wireNode{}, err
		}
	}

	if where.disabled {
		if ownDisabled, err = f.disabled.resolve(ctx, ctx.State); err != nil {
			return wireNode{}, err
		}
	}

	// The browser hides and shows a field that an Expression hides, so it needs
	// its props, unless its attribute refuses the value.
	if where.rendersHidden || resolved.viewDenied || ownHidden && hiddenWhen == nil {
		return hiddenNode(f.kind), nil
	}

	if err := validateFixedItemSchema(f.Field, f.ItemSchema()); err != nil {
		return wireNode{}, err
	}

	// Settings isolate their callbacks; only visible custom props need a copy.
	ctx = newContext(ctx, ctx.State)

	wrapper, err := f.wrapperProps(ctx)
	if err != nil {
		return wireNode{}, err
	}
	if err := f.hints.hintProps(ctx, wrapper); err != nil {
		return wireNode{}, err
	}
	wrapperProps, wrapperExprs, err := resolveProps(ctx, wrapper)
	if err != nil {
		return wireNode{}, err
	}
	resolved.fixedInlineLabel = wrapperProps["inlineLabel"] == true && wrapperExprs["inlineLabel"] == nil
	resolved.locked = where.locked || resolved.updateDenied || ownDisabled && f.disabled.expr == nil

	own, err := f.Props(ctx, resolved)
	if err != nil {
		return wireNode{}, err
	}

	var exprs map[string]*expressionNode

	if settings, ok := own.(map[string]any); ok {
		if own, exprs, err = resolveProps(ctx, settings); err != nil {
			return wireNode{}, err
		}
	}

	props, err := wire.Object(own)
	if err != nil {
		return wireNode{}, fmt.Errorf("filament: the props of the field %q aren't a JSON object: %w", resolved.path, err)
	}

	if props == nil {
		props = map[string]any{}
	}

	var live *liveProps

	if !resolved.locked {
		isLive, err := f.IsLive(ctx)
		if err != nil {
			return wireNode{}, err
		}

		if isLive {
			onBlur, err := f.liveOnBlur.resolve(ctx, ctx.State)
			if err != nil {
				return wireNode{}, err
			}

			debounce, err := f.liveDebounce.resolve(ctx, ctx.State)
			if err != nil {
				return wireNode{}, err
			}

			if debounce < 0 || debounce > 0 && debounce < time.Millisecond {
				return wireNode{}, fmt.Errorf("filament: live debounce for field %q must be zero or at least one millisecond", resolved.path)
			}
			live = &liveProps{OnBlur: onBlur}

			if debounce > 0 {
				milliseconds := debounce.Milliseconds()
				live.Debounce = &milliseconds
			}
		}
	}

	props["name"] = resolved.path
	props["label"] = resolved.label
	props["helperText"] = wire.TextOrNull(resolved.helperText)
	props["required"] = resolved.required
	props["disabled"] = resolved.disabled
	props["live"] = live
	if identity := f.ItemIdentity(); identity != "" {
		props["itemIdentity"] = identity
	}

	input, err := resolveAttributesWithID(ctx, f.extraInput, f.id)
	if err != nil {
		return wireNode{}, err
	}
	if len(input) > 0 {
		props["extraInputAttributes"] = input
	}
	for name, settings := range map[string][]Prop[map[string]string]{"extraAttributes": f.extraAttributes, "extraFieldWrapperAttributes": f.extraWrapper} {
		attributes, err := resolveAttributes(ctx, settings)
		if err != nil {
			return wireNode{}, err
		}
		if len(attributes) > 0 {
			props[name] = attributes
		}
	}

	maps.Copy(props, wrapperProps)
	for name, expr := range wrapperExprs {
		exprs = withExpr(exprs, name, expr)
	}

	allowHtml, err := f.allowHtmlMessages.resolve(ctx, ctx.State)
	if err != nil {
		return wireNode{}, err
	}
	if allowHtml {
		props["allowHtmlValidationMessages"] = true
	}

	for name, setting := range map[string]Prop[string]{"label": f.label, "helperText": f.helperText} {
		if expr := setting.localized(ctx).exprAt(where.container); expr != nil {
			exprs = withExpr(exprs, name, expr)
		}
	}

	if expr := f.required.exprAt(where.container); expr != nil {
		exprs = withExpr(exprs, "required", expr)
	}

	// A field is disabled while any component around it is, so its
	// expression is any of theirs.
	if !resolved.locked {
		exprs = disabledExpressions(exprs, where.disabledWhen, f.disabled.exprAt(where.container))
	}

	return wireNode{Type: f.kind, Props: props, Expressions: exprs, HiddenWhen: hiddenWhen}, nil
}

func disabledExpressions(exprs map[string]*expressionNode, ancestors []*expressionNode, own *expressionNode) map[string]*expressionNode {
	expressions := slices.Clip(ancestors)
	if own != nil {
		expressions = append(expressions, own)
	}
	switch len(expressions) {
	case 0:
		return exprs
	case 1:
		return withExpr(exprs, "disabled", expressions[0])
	default:
		return withExpr(exprs, "disabled", &expressionNode{op: "any", args: expressions})
	}
}
