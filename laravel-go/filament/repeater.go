package filament

import (
	"crypto/rand"
	"encoding/json"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/web"
)

// Alignment is where a [Repeater]'s add button sits under its items.
type Alignment string

const (
	// AlignmentStart is the start of the line, as by default.
	AlignmentStart Alignment = "start"
	// AlignmentCenter is the middle.
	AlignmentCenter Alignment = "center"
	// AlignmentEnd is the end of the line.
	AlignmentEnd Alignment = "end"
)

// Repeater is a list of items that each hold the same fields, which the user
// adds, deletes, duplicates and reorders, unless [Repeater.Addable],
// [Repeater.Deletable], [Repeater.Duplicable] or [Repeater.Reorderable]
// prevent it. Their fields stay editable either way.
//
// Each item has a key, which the server makes when the form fills or the
// user adds the item, and which follows the repeater's key and state path: a
// `name` field in the item `k3f9` of a `members` repeater has the state path
// `members.k3f9.name`. Callbacks inside an item read its fields with
// [Context.Get], such as ctx.Get("name"), and the fields beside the repeater
// with `../../`. In ctx.State, the repeater's value is its [Items]. The submit
// handler receives the items as a list in order, without their keys, and
// [Form.FillUsing] fills them from a list.
type Repeater struct {
	FieldBase[*Repeater]
	actions map[string]func(*Context, *Action) (Component, error)

	schema                Prop[*Schema]
	addActionLabel        Prop[string]
	addBetweenActionLabel Prop[string]
	addActionAlignment    Prop[Alignment]
	addable               Prop[bool]
	addBetween            Prop[bool]
	deletable             Prop[bool]
	duplicable            Prop[bool]
	reorderable           Prop[bool]
	recordIdentity        bool
	// simpleItem is the name of the one field each item holds, while
	// [Repeater.Simple] sets it.
	simpleItem string
}

// The method names of a repeater, which change its items.
const (
	repeaterAdd        = "add"
	repeaterDelete     = "delete"
	repeaterDuplicate  = "duplicate"
	repeaterReorder    = "reorder"
	repeaterAddBetween = "addBetween"
	repeaterMoveUp     = "moveUp"
	repeaterMoveDown   = "moveDown"
)

// NewRepeater returns a repeater for the form value name. Until
// [Repeater.Label] sets one, its label comes from the name.
func NewRepeater(name string) *Repeater {
	repeater := &Repeater{
		schema:             fixed(NewSchema(nil)),
		addActionAlignment: fixed(AlignmentStart),
		addable:            fixed(true),
		deletable:          fixed(true),
		duplicable:         fixed(true),
		reorderable:        fixed(true),
	}
	repeater.FieldBase = NewFieldBase(repeater, "repeater", name)

	return repeater
}

// A simple customizer can chain settings. Use the contextual form to inspect
// item state, return another component or report a configuration error.
type actionCustomizer interface {
	func(*Action) *Action | func(*Context, *Action) (Component, error)
}

// AddActionUsing customizes the button beneath the collection.
func (r *Repeater) AddActionUsing[V actionCustomizer](configure V) *Repeater {
	return configureButton(r, repeaterAdd, configure)
}

// AddBetweenActionUsing customizes insertion after the current item.
func (r *Repeater) AddBetweenActionUsing[V actionCustomizer](configure V) *Repeater {
	return configureButton(r, repeaterAddBetween, configure)
}

// MoveUpActionUsing customizes the move button disabled on the first item.
func (r *Repeater) MoveUpActionUsing[V actionCustomizer](configure V) *Repeater {
	return configureButton(r, repeaterMoveUp, configure)
}

// MoveDownActionUsing customizes the move button disabled on the last item.
func (r *Repeater) MoveDownActionUsing[V actionCustomizer](configure V) *Repeater {
	return configureButton(r, repeaterMoveDown, configure)
}

// DuplicateActionUsing customizes the copy button on duplicable items.
func (r *Repeater) DuplicateActionUsing[V actionCustomizer](configure V) *Repeater {
	return configureButton(r, repeaterDuplicate, configure)
}

// DeleteActionUsing customizes removal in each item's own state scope.
func (r *Repeater) DeleteActionUsing[V actionCustomizer](configure V) *Repeater {
	return configureButton(r, repeaterDelete, configure)
}

// Columns overrides [Schema.Columns] inside each item, even when Schema is
// set later or returns a schema from a callback.
func (r *Repeater) Columns[V int | Columns](columns V) *Repeater {
	r.itemLayout.columns = new(columnCounts(columns))

	return r
}

// Gap overrides [Schema.Gap] inside each item, independently of Columns.
func (r *Repeater) Gap(gap Gap) *Repeater {
	r.itemLayout.gap = new(checkedGap(gap))

	return r
}

// Schema sets each item's components, fixed or resolved inside that item from
// its current state. Callbacks never run during startup checks. It replaces
// [Repeater.Simple].
func (r *Repeater) Schema[V []Component | *Schema | func(*Context) ([]Component, error) | func(*Context) (*Schema, error)](components V) *Repeater {
	r.schema = schemaSetting(components)
	r.simpleItem = ""

	return r
}

// Simple makes each item hold only field, shown beside its actions where
// space allows without its label, so its value is a flat list of the field's values, such
// as a list of email addresses. The form fills the items from that list and
// submits them as one. Inside an item, the value is still under the field's
// name, so ctx.Get("email") reads it and a hook sets the items as maps, such
// as []any{map[string]any{"email": "dan@example.com"}}. It replaces
// [Repeater.Schema].
func (r *Repeater) Simple(field Field) *Repeater {
	r.schema = fixed(NewSchema([]Component{field}))
	r.simpleItem = field.base().name

	return r
}

// AddActionLabel sets the label of the button that adds an item, which is
// "Add to" and the repeater's label until it's set: a string, a callback that
// works it out from ctx each time the form renders, such as from how many
// items there are, or an [Expression] the browser follows.
func (r *Repeater) AddActionLabel[V string | func(ctx *Context) (string, error) | Expression[string]](label V) *Repeater {
	r.addActionLabel = NewProp[string](label)

	return r
}

// AddActionAlignment sets where the add button sits under the items,
// [AlignmentStart] until it's set: an Alignment, a callback, or an
// [Expression] the browser follows.
func (r *Repeater) AddActionAlignment[V Alignment | func(ctx *Context) (Alignment, error) | Expression[Alignment]](alignment V) *Repeater {
	r.addActionAlignment = NewProp[Alignment](alignment)

	return r
}

// Addable sets whether the user can add items, true until it's set: a bool,
// a callback that works it out from ctx each time, such as from how many
// items there are, or an [Expression] the browser follows. The server checks
// it again before adding, so a request that adds anyway changes nothing.
func (r *Repeater) Addable[V bool | func(ctx *Context) (bool, error) | Expression[bool]](addable V) *Repeater {
	r.addable = NewProp[bool](addable)

	return r
}

// AddBetween sets whether the user can add an item between two others, false
// until it's set: a bool, a callback, or an [Expression] the browser
// follows. It needs [Repeater.Addable] too.
func (r *Repeater) AddBetween[V bool | func(ctx *Context) (bool, error) | Expression[bool]](addBetween V) *Repeater {
	r.addBetween = NewProp[bool](addBetween)

	return r
}

// AddBetweenActionLabel sets the label of the buttons that add an item between two
// others, which is "Insert between" until it's set to text that isn't
// empty: a string, a callback, or an [Expression] the browser follows.
func (r *Repeater) AddBetweenActionLabel[V string | func(ctx *Context) (string, error) | Expression[string]](label V) *Repeater {
	r.addBetweenActionLabel = NewProp[string](label)

	return r
}

// Deletable sets whether the user can delete an item, true until it's set:
// a bool, a callback, or an [Expression] the browser follows. It's worked
// out for each item, inside it, so ctx.Get("status") reads the item's
// status. The server checks it again before deleting.
func (r *Repeater) Deletable[V bool | func(ctx *Context) (bool, error) | Expression[bool]](deletable V) *Repeater {
	r.deletable = NewProp[bool](deletable)

	return r
}

// Duplicable sets whether the user can duplicate an item, true until it's
// set, for each item as [Repeater.Deletable] is. A repeater with
// [Repeater.RecordIdentity] never duplicates.
func (r *Repeater) Duplicable[V bool | func(ctx *Context) (bool, error) | Expression[bool]](duplicable V) *Repeater {
	r.duplicable = NewProp[bool](duplicable)

	return r
}

// Reorderable sets whether the user can reorder the items, true until it's
// set: a bool, a callback, or an [Expression] the browser follows. The
// server checks it again before reordering.
func (r *Repeater) Reorderable[V bool | func(ctx *Context) (bool, error) | Expression[bool]](reorderable V) *Repeater {
	r.reorderable = NewProp[bool](reorderable)

	return r
}

// ItemSchema returns the presentation schema inside each item, empty until
// Schema sets it.
func (r *Repeater) ItemSchema() *Prop[*Schema] { return &r.schema }

// SimpleItem returns the name of the one field each item holds, which
// [Repeater.Simple] sets, or "".
func (r *Repeater) SimpleItem() string { return r.simpleItem }

// Problems reports a simple repeater that also maps records, whose items
// need to be maps.
func (r *Repeater) Problems() []string {
	if r.simpleItem != "" && r.ItemIdentity() != "" {
		return []string{"it has Simple with Relationship or RecordIdentity, which need items that are maps"}
	}

	return nil
}

// RecordIdentity carries each item's untrusted _record selector for an owned
// collection mapping. It does not load or save records. Record copying is disabled.
func (r *Repeater) RecordIdentity(enabled bool) *Repeater {
	r.recordIdentity = enabled
	return r
}

// ItemIdentity exposes the reserved selector for Relationship or RecordIdentity.
func (r *Repeater) ItemIdentity() string {
	if r.recordIdentity || r.relationship != nil {
		return "_record"
	}

	return ""
}

// Methods returns the methods that change the repeater's items, which the
// browser sends in turn with the form's other changes: add with `{}`, or
// `{ "after": key }` to add the item after that one, delete and duplicate
// with `{ "item": key }`, and reorder with `{ "items": [keys] }`. An item
// that's gone, such as one deleted in another request, changes nothing,
// reorder puts the items it names first, in that order, and the others after
// them, as they were, and add and duplicate change nothing once the repeater
// holds its most items. Each checks the setting that allows it again, for
// the state the request holds, and changes nothing when it doesn't.
func (r *Repeater) Methods() map[string]Method {
	type item struct {
		Item string `json:"item"`
	}

	path := func(ctx *Context) string { return join(strings.Join(ctx.where.container, "."), r.name) }

	return map[string]Method{
		repeaterAdd: NewWriteMethod(func(ctx *Context, arguments struct {
			After *string `json:"after"`
		},
		) (any, error) {
			items := itemsAt(ctx, path(ctx))

			if allowed, err := r.addable.Resolve(ctx); !allowed || err != nil {
				return nil, err
			}

			if arguments.After != nil {
				if allowed, err := r.addBetween.Resolve(ctx); !allowed || err != nil {
					return nil, err
				}
			}

			if full, err := itemsFull(ctx, items); full || err != nil {
				return nil, err
			}

			added := Item{Key: newItemKey(items), Values: map[string]any{}}

			if arguments.After == nil {
				ctx.State.Set(path(ctx), append(items, added))

				return nil, nil
			}

			if index := itemIndex(items, *arguments.After); index >= 0 {
				ctx.State.Set(path(ctx), slices.Insert(items, index+1, added))
			}

			return nil, nil
		}),
		repeaterDelete: NewWriteMethod(func(ctx *Context, arguments struct {
			Item     string          `json:"item"`
			Identity json.RawMessage `json:"identity,omitempty"`
		},
		) (any, error) {
			items := itemsAt(ctx, path(ctx))

			index := itemIndex(items, arguments.Item)
			if index < 0 {
				return nil, nil
			}

			if identity := r.ItemIdentity(); identity != "" && arguments.Identity != nil {
				current, err := json.Marshal(items[index].Values[identity])
				if err != nil {
					return nil, err
				}
				if !slices.Equal(current, arguments.Identity) {
					return nil, changedItem()
				}
			}
			if allowed, err := r.deletable.Resolve(inside(ctx, r.name, arguments.Item, index)); !allowed || err != nil {
				return nil, err
			}

			ctx.State.Set(path(ctx), slices.Delete(items, index, index+1))

			return nil, nil
		}),
		repeaterDuplicate: NewWriteMethod(func(ctx *Context, arguments item) (any, error) {
			if r.ItemIdentity() != "" {
				return nil, web.Errorf(403, "Forbidden")
			}
			items := itemsAt(ctx, path(ctx))

			index := itemIndex(items, arguments.Item)
			if index < 0 {
				return nil, nil
			}

			if full, err := itemsFull(ctx, items); full || err != nil {
				return nil, err
			}

			if allowed, err := r.duplicable.Resolve(inside(ctx, r.name, arguments.Item, index)); !allowed || err != nil {
				return nil, err
			}

			values, _ := cloneValue(items[index].Values).(map[string]any)
			copied := Item{Key: newItemKey(items), Values: values}
			ctx.State.Set(path(ctx), slices.Insert(items, index+1, copied))

			return nil, nil
		}),
		repeaterReorder: NewWriteMethod(func(ctx *Context, arguments struct {
			Items []string `json:"items"`
		},
		) (any, error) {
			if allowed, err := r.reorderable.Resolve(ctx); !allowed || err != nil {
				return nil, err
			}

			// One pass, since the browser decides how many keys it sends.
			items := itemsAt(ctx, path(ctx))
			reordered := make(Items, 0, len(items))
			positions := make(map[string]int, len(items))
			placed := make(map[string]bool, len(items))

			for index, item := range items {
				positions[item.Key] = index
			}

			for _, key := range arguments.Items {
				if index, ok := positions[key]; ok && !placed[key] {
					reordered = append(reordered, items[index])
					placed[key] = true
				}
			}

			for _, item := range items {
				if !placed[item.Key] {
					reordered = append(reordered, item)
				}
			}

			ctx.State.Set(path(ctx), reordered)

			return nil, nil
		}),
	}
}

// Props returns the label of the button that adds an item and which changes
// to the items the user can make.
func (r *Repeater) Props(_ *Context, field ResolvedField) (any, error) {
	return map[string]any{
		"addActionLabel":        OrIfBlank(r.addActionLabel, "Add to "+field.ValidationLabel()),
		"addable":               r.addable,
		"reorderable":           r.reorderable,
		"addBetween":            r.addBetween,
		"addBetweenActionLabel": OrIfBlank(r.addBetweenActionLabel, "Insert between"),
		"addActionAlignment":    r.addActionAlignment,
		"simple":                r.simpleItem != "",
	}, nil
}

// ItemProps returns whether the item can be deleted and duplicated, each
// only when it's not always allowed. Record-backed items are never
// duplicated, whatever Duplicable says.
func (r *Repeater) ItemProps(*Context) (map[string]any, error) {
	props := map[string]any{}

	if allowed, always := r.deletable.Value(); !always || !allowed {
		props["deletable"] = r.deletable
	}

	if allowed, always := r.duplicable.Value(); !always || !allowed {
		props["duplicable"] = r.duplicable
	}

	return props, nil
}

func configureButton[V actionCustomizer](repeater *Repeater, operation string, configure V) *Repeater {
	if configure == nil {
		delete(repeater.actions, operation)
		if len(repeater.actions) == 0 {
			repeater.buttons = nil
		}

		return repeater
	}
	if repeater.actions == nil {
		repeater.actions = map[string]func(*Context, *Action) (Component, error){}
	}
	repeater.buttons = repeater.actionSlots
	switch callback := any(configure).(type) {
	case func(*Action) *Action:
		repeater.actions[operation] = func(_ *Context, action *Action) (Component, error) {
			if replacement := callback(action); replacement != nil {
				return replacement, nil
			}

			return action, nil
		}
	case func(*Context, *Action) (Component, error):
		repeater.actions[operation] = callback
	}

	return repeater
}

func (r *Repeater) actionSlots(owner int, item string, position, count int) []Component {
	operations := []string{repeaterMoveUp, repeaterMoveDown, repeaterDuplicate, repeaterDelete, repeaterAddBetween}
	if item == "" {
		operations = []string{repeaterAdd}
	}
	var slots []Component
	for _, operation := range operations {
		configure := r.actions[operation]
		if configure == nil {
			continue
		}
		button := &slot{name: operation + "Button"}
		button.ComponentBase = NewComponentBase(button)
		// A browser item can be named `addButton`, but cannot contain `@`.
		button.Key("@" + button.name).Schema(func(ctx *Context) ([]Component, error) {
			action := NewAction("button").Label(defaultLabel(operation))
			if operation == repeaterAdd || operation == repeaterAddBetween {
				action.label = buttonLabel{repeater: r, owner: owner, between: operation == repeaterAddBetween}
			} else {
				action.Link()
			}
			action.Disabled(operation == repeaterMoveUp && position == 0 || operation == repeaterMoveDown && position == count-1)
			action.Action(Method{writes: true, repeaterOperation: operation, call: func(ctx *Context, arguments map[string]any) (any, error) {
				if action.actionSchema != nil {
					arguments = ctx.mount
				}
				if identity := r.ItemIdentity(); identity != "" && item != "" {
					if captured, ok := arguments["identity"]; ok && !reflect.DeepEqual(captured, ctx.Get(identity)) {
						return nil, changedItem()
					}
				}

				return r.runButton(ctx.where.tree.contextFor(ctx, owner, ctx.State), operation, item)
			}})
			component, err := configure(ctx, action)
			if component == nil {
				component = action
			}

			return []Component{component}, err
		})
		slots = append(slots, button)
	}

	return slots
}

// Labels configured on a repeater read its container, not the item's.
type buttonLabel struct {
	repeater *Repeater
	owner    int
	between  bool
}

func (b buttonLabel) resolveProp(ctx *Context) (any, *expressionNode, error) {
	scope := ctx.where.tree.contextFor(ctx, b.owner, ctx.State)
	if b.between {
		return OrIfBlank(b.repeater.addBetweenActionLabel, "Insert between").resolveProp(scope)
	}
	text, err := b.repeater.label.Resolve(scope)
	if err != nil {
		return nil, nil, err
	}

	return OrIfBlank(b.repeater.addActionLabel, "Add to "+validationLabel(text)).resolveProp(scope)
}

func (r *Repeater) runButton(ctx *Context, operation, item string) (bool, error) {
	before := ctx.Get(r.name)
	arguments := map[string]any{}
	switch operation {
	case repeaterDelete, repeaterDuplicate:
		arguments["item"] = item
	case repeaterAddBetween:
		operation = repeaterAdd
		arguments["after"] = item
	case repeaterMoveUp, repeaterMoveDown:
		keys := itemKeys(before)
		position := slices.Index(keys, item)
		destination := position - 1
		if operation == repeaterMoveDown {
			destination = position + 1
		}
		if position < 0 || destination < 0 || destination >= len(keys) {
			return false, nil
		}
		keys[position], keys[destination] = keys[destination], keys[position]
		operation = repeaterReorder
		arguments["items"] = keys
	}
	_, err := r.Methods()[operation].call(ctx, arguments)

	return !reflect.DeepEqual(before, ctx.Get(r.name)), err
}

func changedItem() error {
	return invalidArguments("arguments", "The item has changed. Open the confirmation again.")
}

func itemsFull(ctx *Context, items Items) (bool, error) {
	itemLimit, err := ctx.where.tree.itemLimitAt(ctx, ctx.where.path)

	return len(items) >= itemLimit, err
}

// itemIndex returns the index of the item key in items, or -1.
func itemIndex(items Items, key string) int {
	return slices.IndexFunc(items, func(found Item) bool { return found.Key == key })
}

// inside returns the context inside the item key of the repeater name in a
// method's ctx, for its per-item settings, keeping a dotted name as one level
// as rendering does.
func inside(ctx *Context, name, key string, index int) *Context {
	here := ctx.where
	here.container = with(with(ctx.where.container, name), key)

	inside := at(ctx, here, ctx.State)
	inside.itemKey, inside.itemIndex = key, index
	if subject, exists := ctx.itemSubjects[key]; exists {
		inside.subject = subject
	}

	return inside
}

// itemsAt returns a copy of the items of the repeater at the state path path.
func itemsAt(ctx *Context, path string) Items {
	items, _ := ctx.State.Get(path).(Items)

	return slices.Clone(items)
}

// newItemKey returns a key for a new item that none of items has: eight
// random letters and digits.
func newItemKey(items Items) string {
	const digits = "0123456789abcdefghijklmnopqrstuvwxyz"

	for {
		key := []byte(rand.Text()[:8])
		for index, character := range key {
			key[index] = digits[int(character)%len(digits)]
		}

		if !slices.ContainsFunc(items, func(item Item) bool { return item.Key == string(key) }) {
			return string(key)
		}
	}
}

// validItemKey reports whether key can key a repeater's item: it can't hold
// a `.`, which would nest the item's state path.
func validItemKey(key string) bool {
	if key == "" || len(key) > 64 {
		return false
	}

	return !strings.ContainsFunc(key, func(character rune) bool {
		return (character < 'a' || character > 'z') && (character < 'A' || character > 'Z') &&
			(character < '0' || character > '9') && character != '-' && character != '_'
	})
}

// browserItems returns the skeleton of the items whose keys are in value,
// which their fields fill.
func browserItems(value any) any {
	seen := map[string]bool{}
	keys := slices.DeleteFunc(itemKeys(value), func(key string) bool {
		repeated := seen[key]
		seen[key] = true

		return repeated || !validItemKey(key)
	})

	return skeleton(keys)
}
