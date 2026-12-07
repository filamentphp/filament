package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"reflect"
	"slices"
	"strconv"
	"strings"
	"unsafe"
)

// A tree is a schema resolved for one request: each component with its
// absolute key, its state path and the components inside it, including those
// that a [ComponentBase.SchemaUsing] callback returns and each repeater
// item's. Rendering, method calls, hooks, validation and the startup checks
// all walk it, so they agree on where every component is.
type tree struct {
	entries []entry
	// rootKeys is the levels of the absolute key that the tree's keys start
	// from, which a relative key with a leading `/` starts from.
	rootKeys []string
	// roots are the components at the top, outside the others.
	roots []int
	// values are the values the components were resolved for.
	values FormState
	// flags are whether each field is hidden, and whether it's disabled, by
	// its own settings, for values, once worked out.
	flags map[int]ownFlags
	// byKey is the first component with each absolute key, and byPath the
	// fields at each state path, in definition order. Lookups run once per
	// field in a request, so they don't scan the entries each time.
	byKey  map[string]int
	byPath map[string][]int
	// checked is the state map last compared with values, and same whether
	// it held them, so a sweep over every field compares the state once.
	// [Form.tree] forgets it each time it hands the tree out, as the state
	// changes only between those.
	checked unsafe.Pointer
	same    bool
}

// holds reports whether state holds the values the tree was resolved for.
func (t *tree) holds(state FormState) bool {
	if t.values == nil {
		return false
	}

	pointer := reflect.ValueOf(state).UnsafePointer()
	if pointer != t.checked || pointer == nil {
		t.checked, t.same = pointer, reflect.DeepEqual(state, t.values)
	}

	return t.same
}

// forget forgets which state [tree.holds] last compared.
func (t *tree) forget() { t.checked = nil }

// entry is one component of a [tree], or one repeater item.
type entry struct {
	// component is nil for a repeater item.
	component Component
	// item is a repeater item's key.
	item string
	// key is the absolute key, or "" for a component without one.
	key string
	// keys is the levels of the absolute key of the keyed components around
	// it, which its relative keys start from.
	keys []string
	// container is the levels of the state path of its container, which its
	// callbacks' relative paths start from.
	container []string
	// path is the state path of a field or a repeater item, or that a
	// component's StatePath nests the components inside it under.
	path string
	// location is where it is among the components, such as `0/2/k3f9/1`,
	// which finds it again in a tree resolved after the values change.
	location string
	parent   int
	children []int
	// dynamic is whether the components inside it come from a
	// [ComponentBase.SchemaUsing] callback.
	dynamic bool
}

func (e *entry) field() *formField {
	return asField(e.component)
}

func (e *entry) form() *Form {
	form, _ := e.component.(*Form)

	return form
}

func (e *entry) itemSchema() []Component {
	if field := e.field(); field != nil {
		return field.ItemSchema()
	}

	return nil
}

// hook returns the component's after-state-updated hook: a field's, or one
// of a component that runs when a field inside it changes.
func (e *entry) hook() func(ctx *Context) error {
	if field := e.field(); field != nil {
		return field.afterUpdated
	}

	if settings := settingsOf(e.component); settings != nil {
		return settings.afterUpdated
	}

	return nil
}

// methods returns the methods the component's React component calls, by
// name. A form's are afterStateUpdated and submit, which send the user's
// changes, and which the form runs itself.
func (e *entry) methods() map[string]Method {
	switch component := e.component.(type) {
	case *Form:
		nothing := Method{call: func(*Context, map[string]any) (any, error) { return nil, nil }, writes: true}

		return map[string]Method{afterStateUpdated: nothing, submit: nothing}
	case MethodComponent:
		return component.Methods()
	}

	return nil
}

// kind returns the frontend type of the component, which problems name it by.
func (e *entry) kind() string {
	if e.component == nil {
		return "repeater-item"
	}

	return e.component.Node().Type
}

// resolveMode is how a walk finds the components inside others: for the
// startup checks, when live is false, dynamic components aren't resolved,
// each repeater has one item, `*`, and forms are entered; for a request, with
// the values state of the form being walked, forms aren't entered, since each
// holds its own values.
type resolveMode struct {
	live  bool
	ctx   context.Context
	state FormState
}

// resolveTree resolves components, inside components whose absolute key has
// the levels keys.
func resolveTree(components []Component, keys []string, mode resolveMode) (*tree, error) {
	resolved := &tree{rootKeys: keys, flags: map[int]ownFlags{}}

	if err := resolved.settle(components, keys, mode); err != nil {
		return nil, err
	}

	resolved.byKey = map[string]int{}
	resolved.byPath = map[string][]int{}

	for index, entry := range resolved.entries {
		if entry.parent < 0 {
			resolved.roots = append(resolved.roots, index)
		}

		if _, ok := resolved.byKey[entry.key]; entry.key != "" && !ok {
			resolved.byKey[entry.key] = index
		}

		if entry.field() != nil {
			resolved.byPath[entry.path] = append(resolved.byPath[entry.path], index)
		}
	}

	return resolved, nil
}

// settle walks components and keeps the values they were walked for. A walk
// keys items a callback set, which a dynamic component before them read
// unkeyed, so the components are walked again until the values stop
// changing, as keyed items can show components that hold more. Values are
// compared as copies, which turn a nil map into an empty one.
func (t *tree) settle(components []Component, keys []string, mode resolveMode) error {
	if !mode.live {
		return t.walk(components, keys, nil, -1, mode)
	}

	before := copyState(mode.state)

	for range resolveLimit {
		t.entries = nil
		if err := t.walk(components, keys, nil, -1, mode); err != nil {
			return err
		}

		after := copyState(mode.state)
		if reflect.DeepEqual(before, after) {
			t.values = after

			return nil
		}

		before = after
	}

	return errors.New("filament: the components kept changing as their items were keyed")
}

func (t *tree) push(entry entry) int {
	index := len(t.entries)
	if entry.parent >= 0 {
		t.entries[entry.parent].children = append(t.entries[entry.parent].children, index)
	}

	t.entries = append(t.entries, entry)

	return index
}

func (t *tree) walk(components []Component, keys, statePath []string, parent int, mode resolveMode) error {
	for position, component := range components {
		location := strconv.Itoa(position)
		if parent >= 0 {
			location = t.entries[parent].location + "/" + location
		}

		here := entry{component: component, keys: keys, container: statePath, location: location, parent: parent}

		switch component := component.(type) {
		case *Form:
			innerKeys := keys
			if component.key != "" {
				innerKeys = with(keys, component.key)
				here.key = strings.Join(innerKeys, ".")
			}

			index := t.push(here)

			if !mode.live {
				if err := t.walk(component.schema, innerKeys, nil, index, mode); err != nil {
					return err
				}
			}
		case Field:
			fieldKeys := with(keys, component.base().fieldKey())
			fieldState := with(statePath, component.base().name)
			here.key = strings.Join(fieldKeys, ".")
			here.path = strings.Join(fieldState, ".")
			index := t.push(here)

			itemSchema := component.ItemSchema()
			if itemSchema == nil {
				continue
			}

			items := []string{"*"}
			if mode.live {
				// Items a callback set as a list or an object of their values
				// get keys, so their fields find their values.
				if set, ok := setItems(mode.state.Get(here.path)); ok {
					mode.state.Set(here.path, set)
				}

				items = itemKeys(mode.state.Get(here.path))
			}

			for _, item := range items {
				itemKeys := with(fieldKeys, item)
				itemState := with(fieldState, item)
				itemIndex := t.push(entry{
					item:      item,
					key:       strings.Join(itemKeys, "."),
					keys:      fieldKeys,
					container: fieldState,
					path:      strings.Join(itemState, "."),
					location:  location + "/" + item,
					parent:    index,
				})

				if err := t.walk(itemSchema, itemKeys, itemState, itemIndex, mode); err != nil {
					return err
				}
			}
		default:
			settings := settingsOf(component)
			if settings == nil && reflect.PointerTo(reflect.TypeOf(component)).Implements(reflect.TypeFor[baseComponent]()) {
				return fmt.Errorf("filament: a %q component embeds ComponentBase but isn't a pointer, so its settings would be lost; pass a %T", component.Node().Type, reflect.New(reflect.TypeOf(component)).Interface())
			}

			if settings == nil {
				t.push(here)

				continue
			}

			innerKeys := keys
			if settings.key != "" {
				innerKeys = with(keys, settings.key)
				here.key = strings.Join(innerKeys, ".")
			}

			innerState := statePath
			if settings.statePath != "" {
				innerState = with(statePath, settings.statePath)
				here.path = strings.Join(innerState, ".")
			}

			here.dynamic = settings.schemaUsing != nil
			index := t.push(here)

			children := settings.schema

			if here.dynamic {
				children = nil

				if mode.live {
					resolved, err := settings.schemaUsing(at(mode.ctx, where{container: statePath}, copyState(mode.state)))
					if err != nil {
						return err
					}

					children = resolved
				}
			}

			if err := t.walk(children, innerKeys, innerState, index, mode); err != nil {
				return err
			}
		}
	}

	return nil
}

// with returns levels with one more level, name, in a slice of its own.
func with(levels []string, name string) []string {
	return append(slices.Clip(levels), name)
}

func (t *tree) indexOf(key string) int {
	if index, ok := t.byKey[key]; ok {
		return index
	}

	return -1
}

func (t *tree) fields() []int {
	var fields []int

	for index := range t.entries {
		if t.entries[index].field() != nil {
			fields = append(fields, index)
		}
	}

	return fields
}

func (t *tree) fieldsAt(path string) []int {
	return t.byPath[path]
}

// ancestors returns the components around the entry index, innermost first.
func (t *tree) ancestors(index int) []int {
	var ancestors []int

	for parent := t.entries[index].parent; parent >= 0; parent = t.entries[parent].parent {
		ancestors = append(ancestors, parent)
	}

	return ancestors
}

// hasHooks reports whether a change to the entry index runs a hook: its
// own, or one of the components around it, to which hooks bubble.
func (t *tree) hasHooks(index int) bool {
	for _, at := range append([]int{index}, t.ancestors(index)...) {
		if t.entries[at].hook() != nil {
			return true
		}
	}

	return false
}

// contextFor returns the context of the entry index for state, as it is,
// without a copy: where it is, whether a field around it, such as a
// repeater, hides or disables it, and whether it has hooks.
func (t *tree) contextFor(ctx context.Context, index int, state FormState) (*Context, error) {
	entry := &t.entries[index]
	disabledOutside, _ := ctx.Value(disabledKey{}).(bool)
	here := where{container: entry.container, path: entry.path, hooks: t.hasHooks(index), disabled: disabledOutside, locked: disabledOutside}

	for _, ancestor := range t.ancestors(index) {
		flags, err := t.own(ctx, ancestor, state)
		if err != nil {
			return nil, err
		}

		here.hidden = here.hidden || flags.hidden
		here.rendersHidden = here.rendersHidden || flags.hidden && flags.hiddenWhen == nil
		here.disabled = here.disabled || flags.disabled

		if flags.disabledWhen != nil {
			here.disabledWhen = append(here.disabledWhen, flags.disabledWhen)
		} else if flags.disabled {
			here.locked = true
		}
	}

	return at(ctx, here, state), nil
}

// placeFor returns the context for the entry index's place in the form, with
// state as it is, without working out whether the components around it hide
// or disable it, for callbacks that only read the form's state.
func (t *tree) placeFor(ctx context.Context, index int, state FormState) *Context {
	entry := &t.entries[index]
	disabledOutside, _ := ctx.Value(disabledKey{}).(bool)

	return at(ctx, where{container: entry.container, path: entry.path, disabled: disabledOutside}, state)
}

// ownFlags is whether a component is hidden, and whether it's disabled, by
// its own settings, and the Exprs of those the browser follows, with
// absolute state paths.
type ownFlags struct {
	hidden, disabled         bool
	hiddenWhen, disabledWhen *exprNode
}

// own returns whether the entry index is hidden, and whether it's disabled,
// by its own settings, for state: a field's or a [ComponentBase]'s, worked
// out once for the values the tree was resolved for, or neither for a form or
// a repeater item.
func (t *tree) own(ctx context.Context, index int, state FormState) (ownFlags, error) {
	entry := &t.entries[index]

	var hidden, disabled prop[bool]

	if field := entry.field(); field != nil {
		hidden, disabled = field.hidden, field.disabled
	} else if settings := settingsOf(entry.component); settings != nil {
		hidden, disabled = settings.hidden, settings.disabled
	}

	// Fixed settings need no callback, so no comparison of the state.
	if !hidden.dynamic() && !disabled.dynamic() {
		return ownFlags{hidden: hidden.value, disabled: disabled.value}, nil
	}

	remembered := t.holds(state)
	if flags, ok := t.flags[index]; ok && remembered {
		return flags, nil
	}

	around := at(ctx, where{container: entry.container, path: entry.path}, state)

	var (
		flags ownFlags
		err   error
	)

	if flags.hidden, err = hidden.resolve(around, state); err != nil {
		return ownFlags{}, err
	}

	if flags.disabled, err = disabled.resolve(around, state); err != nil {
		return ownFlags{}, err
	}

	flags.hiddenWhen, flags.disabledWhen = hidden.exprAt(entry.container), disabled.exprAt(entry.container)

	if remembered {
		t.flags[index] = flags
	}

	return flags, nil
}

// hiddenDisabled reports whether the component at index is hidden, and
// whether it's disabled, for state: by its own settings, or those of a
// component around it.
func (t *tree) hiddenDisabled(ctx context.Context, index int, state FormState) (hidden, disabled bool, err error) {
	here, err := t.contextFor(ctx, index, state)
	if err != nil {
		return false, false, err
	}

	flags, err := t.own(ctx, index, state)
	if err != nil {
		return false, false, err
	}

	return here.where.hidden || flags.hidden, here.where.disabled || flags.disabled, nil
}

// pathDisabled reports whether the user can't change the value at the state
// path path for state: whether every field there that's shown is disabled,
// or every field there when none is. Fields share a state path when only one
// of them shows at a time.
func (t *tree) pathDisabled(ctx context.Context, path string, state FormState) (bool, error) {
	var all, shown []bool

	indexes := t.fieldsAt(path)

	for _, index := range indexes {
		hidden, disabled, err := t.hiddenDisabled(ctx, index, state)
		if err != nil {
			return false, err
		}

		all = append(all, disabled)

		// A field alone at its path is disabled or not, whether it shows.
		if len(indexes) > 1 && !hidden {
			shown = append(shown, disabled)
		}
	}

	if len(shown) > 0 {
		all = shown
	}

	return len(all) > 0 && !slices.Contains(all, false), nil
}

// submittedAnyway reports whether the field at index, hidden or disabled as
// fieldResolved says, is submitted anyway: for each, whether it or a field
// around it, such as a repeater, opts in.
func (t *tree) submittedAnyway(ctx context.Context, index int, state FormState, fieldResolved ResolvedField) (bool, error) {
	hidden, disabled := !fieldResolved.hidden, !fieldResolved.disabled

	for _, at := range append([]int{index}, t.ancestors(index)...) {
		field := t.entries[at].field()
		if field == nil {
			continue
		}

		here := t.placeFor(ctx, at, state)

		var err error

		if !hidden {
			if hidden, err = field.submittedHidden.resolve(here, state); err != nil {
				return false, err
			}
		}

		if !disabled {
			if disabled, err = field.submittedDisabled.resolve(here, state); err != nil {
				return false, err
			}
		}

		if hidden && disabled {
			return true, nil
		}
	}

	return false, nil
}

// duplicateKeys returns the absolute keys that more than one component has,
// once each, without those inside a component that is already reported,
// whose keys repeat with it.
func (t *tree) duplicateKeys() []string {
	seen := map[string]bool{}

	var repeated []string

	for _, entry := range t.entries {
		key := entry.key
		if key == "" {
			continue
		}

		inside := slices.ContainsFunc(repeated, func(parent string) bool {
			return key == parent || strings.HasPrefix(key, parent+".")
		})

		if seen[key] && !inside {
			repeated = append(repeated, key)
		}

		seen[key] = true
	}

	return repeated
}

// mayBeDynamic reports whether a component with the absolute key key may be
// among those that a [ComponentBase.SchemaUsing] callback returns, which a
// static tree doesn't hold.
func (t *tree) mayBeDynamic(key string) bool {
	for _, entry := range t.entries {
		if !entry.dynamic {
			continue
		}

		scope := cmp.Or(entry.key, strings.Join(entry.keys, "."))

		if scope == "" || strings.HasPrefix(key, scope+".") {
			return true
		}
	}

	return false
}

func (t *tree) renderRoots(ctx context.Context, state FormState) ([]Node, error) {
	return t.renderAll(ctx, t.roots, state)
}

func (t *tree) renderAll(ctx context.Context, indexes []int, state FormState) ([]Node, error) {
	nodes := make([]Node, 0, len(indexes))

	for _, index := range indexes {
		node, err := t.render(ctx, index, state)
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
func (t *tree) renderKeys(ctx context.Context, keys []string, state FormState) (map[string]Node, error) {
	nodes := map[string]Node{}

	for _, key := range keys {
		index := t.indexOf(key)
		if index < 0 {
			return nil, fmt.Errorf("filament: no component has the key %q to render again", key)
		}

		node, err := t.render(ctx, index, state)
		if err != nil {
			return nil, err
		}

		nodes[key] = node
	}

	return nodes, nil
}

// render returns the entry index as the frontend receives it, with the
// values state.
func (t *tree) render(ctx context.Context, index int, state FormState) (Node, error) {
	entry := &t.entries[index]

	here, err := t.contextFor(ctx, index, state)
	if err != nil {
		return Node{}, err
	}

	if form := entry.form(); form != nil {
		return form.render(disabledAround(ctx, here.where.disabled), entry.key)
	}

	var (
		node       Node
		hiddenWhen *exprNode
	)

	switch component := entry.component.(type) {
	case nil:
		node = Node{Type: "repeater-item", Props: repeaterItemProps{Item: entry.item}}
	case Field:
		if node, err = entry.field().render(at(here, here.where, copyState(state))); err != nil {
			return Node{}, err
		}
	case baseComponent:
		flags, err := t.own(ctx, index, state)
		if err != nil {
			return Node{}, err
		}

		// The browser hides and shows a component an Expr hides, so it
		// needs its props and those of the components inside it.
		if here.where.rendersHidden || flags.hidden && flags.hiddenWhen == nil {
			node = hiddenNode(component.Node().Type)

			break
		}

		hiddenWhen = flags.hiddenWhen

		if renderer, ok := component.(Renderer); ok {
			if node, err = renderNode(renderer, at(here, here.where, copyState(state))); err != nil {
				return Node{}, err
			}

			break
		}

		node = component.Node()
	case Renderer:
		if node, err = renderNode(component, at(here, here.where, copyState(state))); err != nil {
			return Node{}, err
		}
	default:
		node = component.Node()
	}

	if entry.key != "" {
		node.Key = entry.key
	}

	if hiddenWhen != nil {
		node.HiddenWhen = hiddenWhen
	}

	if node.Hidden {
		return node, nil
	}

	children, err := t.renderAll(ctx, entry.children, state)
	if err != nil {
		return Node{}, err
	}

	if len(children) > 0 {
		node.Schema = children
	}

	return node, nil
}

// repeaterItemProps are the props of a repeater item, as `RepeaterItemProps`
// in `ui/core/contract.ts` types them.
type repeaterItemProps struct {
	Item string `json:"item"`
}

// memo is what one request worked out about its forms, which it reuses
// rather than run their callbacks again, as they may query the database:
// each form's filled values, and its components resolved for each set of
// values. A submit that succeeded forgets it, since the handler may
// change what the callbacks find.
type memo struct {
	fills map[string]FormState
	trees []memoTree
}

type memoTree struct {
	form string
	tree *tree
}

type memoKey struct{}

// disabledKey marks a context for a form inside a disabled component, which
// disables the form's fields.
type disabledKey struct{}

// disabledAround returns ctx for a form inside a component that's disabled,
// when disabled.
func disabledAround(ctx context.Context, disabled bool) context.Context {
	if !disabled {
		return ctx
	}

	if parent, ok := ctx.(*Context); ok {
		ctx = parent.Context
	}

	return context.WithValue(ctx, disabledKey{}, true)
}

func withMemo(ctx context.Context) context.Context {
	return context.WithValue(ctx, memoKey{}, &memo{fills: map[string]FormState{}})
}

// memoOf returns the memo of the request ctx is for, or nil outside one,
// which remembers nothing.
func memoOf(ctx context.Context) *memo {
	found, _ := ctx.Value(memoKey{}).(*memo)

	return found
}

// tree returns the components of the form whose absolute key is form, once
// resolved for state, or nil.
func (m *memo) tree(form string, state FormState) *tree {
	if m == nil {
		return nil
	}

	for _, kept := range m.trees {
		if kept.form == form && reflect.DeepEqual(state, kept.tree.values) {
			return kept.tree
		}
	}

	return nil
}

func (m *memo) keepTree(form string, resolved *tree) {
	if m != nil {
		m.trees = append(m.trees, memoTree{form: form, tree: resolved})
	}
}

// fill returns the filled values of the form whose absolute key is form,
// once loaded.
func (m *memo) fill(form string) (FormState, bool) {
	if m == nil {
		return nil, false
	}

	values, ok := m.fills[form]

	return values, ok
}

func (m *memo) keepFill(form string, values FormState) {
	if m != nil {
		m.fills[form] = values
	}
}

func (m *memo) forget() {
	if m != nil {
		m.fills = map[string]FormState{}
		m.trees = nil
	}
}

// renderNode renders component for ctx, replacing each [Prop] in the map of
// props it returns with its value, and sending the browser its [Expr].
func renderNode(component Renderer, ctx *Context) (Node, error) {
	node, err := component.Render(ctx)
	if err != nil {
		return Node{}, err
	}

	settings, ok := node.Props.(map[string]any)
	if !ok {
		return node, nil
	}

	props, exprs, err := resolveProps(ctx, settings)
	if err != nil {
		return Node{}, err
	}

	node.Props = props
	for name, expr := range exprs {
		node.Expressions = withExpr(node.Expressions, name, expr)
	}

	return node, nil
}
