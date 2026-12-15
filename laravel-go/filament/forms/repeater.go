package forms

import (
	"encoding/json"
	"slices"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/web"
)

// Repeater is a list of items that each hold the same fields, which the user
// adds, deletes, duplicates and reorders, unless [Repeater.Addable],
// [Repeater.Deletable], [Repeater.Duplicable] or [Repeater.Reorderable]
// prevent it. Their fields stay editable either way.
//
// Each item gets a key when the form fills or the user adds it. The key follows
// the repeater's key and state path: a `name` field in the item `k3f9` of a
// `members` repeater has the state path
// `members.k3f9.name`. Callbacks inside an item read its fields with
// [filament.Context.Get], such as ctx.Get("name"), and the fields beside the repeater
// with `../../`. In ctx.State, the repeater's value is its [filament.Items]. The submit
// handler receives the items as a list in order, without their keys, and
// [Form.FillUsing] fills them from a list.
type Repeater struct {
	filament.CollectionBase[*Repeater]

	addActionLabel        filament.Prop[string]
	addBetweenActionLabel filament.Prop[string]
	addActionAlignment    filament.Prop[filament.Alignment]
	addable               filament.Prop[bool]
	addBetween            filament.Prop[bool]
	deletable             filament.Prop[bool]
	duplicable            filament.Prop[bool]
	reorderable           filament.Prop[bool]
	recordIdentity        bool
	table                 schemas.TableColumns
}

// The method names of a repeater, which change its items.
const (
	repeaterAdd       = "add"
	repeaterDelete    = "delete"
	repeaterDuplicate = "duplicate"
	repeaterReorder   = "reorder"
)

var (
	_ filament.Field               = (*Repeater)(nil)
	_ filament.ItemSchemaValidator = (*Repeater)(nil)
)

// NewRepeater returns a repeater for the form value name. Until
// [Repeater.Label] sets one, its label comes from the name.
func NewRepeater(name string) *Repeater {
	repeater := &Repeater{
		addActionAlignment: filament.NewProp[filament.Alignment](filament.AlignmentStart),
		addable:            filament.NewProp[bool](true),
		deletable:          filament.NewProp[bool](true),
		duplicable:         filament.NewProp[bool](true),
		reorderable:        filament.NewProp[bool](true),
	}
	repeater.CollectionBase = filament.NewCollectionBase(repeater, "repeater", name)

	return repeater
}

type actionCustomizer interface {
	func(*actions.Action) *actions.Action | func(ctx *filament.Context, action *actions.Action) (filament.Component, error)
}

// ModifyAddActionUsing customizes the button beneath the collection.
func (r *Repeater) ModifyAddActionUsing[V actionCustomizer](configure V) *Repeater {
	return r.ModifyCollectionActionUsing(repeaterAdd, &r.addActionLabel, actions.NewAction, configure)
}

// ModifyAddBetweenActionUsing customizes insertion after the current item.
func (r *Repeater) ModifyAddBetweenActionUsing[V actionCustomizer](configure V) *Repeater {
	return r.ModifyCollectionActionUsing("addBetween", &r.addBetweenActionLabel, actions.NewAction, configure)
}

// ModifyMoveUpActionUsing customizes the move button disabled on the first item.
func (r *Repeater) ModifyMoveUpActionUsing[V actionCustomizer](configure V) *Repeater {
	return r.ModifyCollectionActionUsing("moveUp", nil, actions.NewAction, configure)
}

// ModifyMoveDownActionUsing customizes the move button disabled on the last item.
func (r *Repeater) ModifyMoveDownActionUsing[V actionCustomizer](configure V) *Repeater {
	return r.ModifyCollectionActionUsing("moveDown", nil, actions.NewAction, configure)
}

// ModifyDuplicateActionUsing customizes the copy button on duplicable items.
func (r *Repeater) ModifyDuplicateActionUsing[V actionCustomizer](configure V) *Repeater {
	return r.ModifyCollectionActionUsing(repeaterDuplicate, nil, actions.NewAction, configure)
}

// ModifyDeleteActionUsing customizes removal in each item's own state scope.
func (r *Repeater) ModifyDeleteActionUsing[V actionCustomizer](configure V) *Repeater {
	return r.ModifyCollectionActionUsing(repeaterDelete, nil, actions.NewAction, configure)
}

// Table displays one column per immediate item component, including hidden ones.
// A nonempty table replaces Simple, keeping its field as an ordinary schema.
func (r *Repeater) Table(columns []schemas.TableColumn) *Repeater {
	r.table = schemas.NewTableColumns(columns)
	if len(r.table) > 0 && r.SimpleItem() != "" {
		schema, _ := r.ItemSchema().Value()
		r.Schema(schema)
	}

	return r
}

// Simple replaces the table and schema with a flat list of field values.
func (r *Repeater) Simple(field filament.Field) *Repeater {
	r.table = nil

	return r.CollectionBase.Simple(field)
}

// ValidateItemSchema checks table headings against the item schema.
func (r *Repeater) ValidateItemSchema(componentCount int) error {
	return r.table.ValidateItemSchema(componentCount)
}

// AddActionLabel sets the label of the button that adds an item, which is
// "Add to" and the repeater's label until it's set: a string, a callback that
// works it out from ctx each time the form renders, such as from how many
// items there are, or an [filament.Expression] the browser follows.
func (r *Repeater) AddActionLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *Repeater {
	r.addActionLabel = filament.NewProp[string](label)

	return r
}

// AddActionAlignment sets where the add button sits under the items,
// [filament.AlignmentStart] until it's set: an Alignment, a callback, or an
// [filament.Expression] the browser follows.
func (r *Repeater) AddActionAlignment[V filament.Alignment | func(ctx *filament.Context) (filament.Alignment, error) | filament.Expression[filament.Alignment]](alignment V) *Repeater {
	r.addActionAlignment = filament.NewProp[filament.Alignment](alignment)

	return r
}

// Addable sets whether the user can add items, true until it's set: a bool,
// a callback that works it out from ctx each time, such as from how many
// items there are, or an [filament.Expression] the browser follows. The server checks
// it again before adding, so a request that adds anyway changes nothing.
func (r *Repeater) Addable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](addable V) *Repeater {
	r.addable = filament.NewProp[bool](addable)

	return r
}

// AddBetween sets whether the user can add an item between two others, false
// until it's set: a bool, a callback, or an [filament.Expression] the browser
// follows. It needs [Repeater.Addable] too.
func (r *Repeater) AddBetween[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](addBetween V) *Repeater {
	r.addBetween = filament.NewProp[bool](addBetween)

	return r
}

// AddBetweenActionLabel sets the label of the buttons that add an item between two
// others, which is "Insert between" until it's set to text that isn't
// empty: a string, a callback, or an [filament.Expression] the browser follows.
func (r *Repeater) AddBetweenActionLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *Repeater {
	r.addBetweenActionLabel = filament.NewProp[string](label)

	return r
}

// Deletable sets whether the user can delete an item, true until it's set:
// a bool, a callback, or an [filament.Expression] the browser follows. It's worked
// out for each item, inside it, so ctx.Get("status") reads the item's
// status. The server checks it again before deleting.
func (r *Repeater) Deletable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](deletable V) *Repeater {
	r.deletable = filament.NewProp[bool](deletable)

	return r
}

// Duplicable sets whether the user can duplicate an item, true until it's
// set, for each item as [Repeater.Deletable] is. A repeater with
// [Repeater.RecordIdentity] never duplicates.
func (r *Repeater) Duplicable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](duplicable V) *Repeater {
	r.duplicable = filament.NewProp[bool](duplicable)

	return r
}

// OrderColumn stores each item's position, starting at 1, in an integer
// column of the related model, such as "position", when Relationship saves,
// and loads the items in that order. It makes the items reorderable, or not
// when the column is empty. No field is needed for the column.
func (r *Repeater) OrderColumn(column string) *Repeater {
	r.CollectionBase.OrderColumn(column)

	return r.Reorderable(column != "")
}

// Reorderable sets whether the user can reorder the items, true until it's
// set: a bool, a callback, or an [filament.Expression] the browser follows. The
// server checks it again before reordering.
func (r *Repeater) Reorderable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](reorderable V) *Repeater {
	r.reorderable = filament.NewProp[bool](reorderable)

	return r
}

// RecordIdentity carries each item's untrusted _record selector for an owned
// collection mapping. It does not load or save records. Record copying is disabled.
func (r *Repeater) RecordIdentity(enabled bool) *Repeater {
	r.recordIdentity = enabled
	return r
}

// ItemIdentity exposes the reserved selector for Relationship or RecordIdentity.
func (r *Repeater) ItemIdentity() string {
	if r.recordIdentity {
		return "_record"
	}

	return r.FieldBase.ItemIdentity()
}

// LocalItemSupport requires the browser to follow every permission. Even a
// deletion can change whether another item may be added or moved.
func (r *Repeater) LocalItemSupport() filament.LocalItemSupport {
	if filament.HasCallbacks(r.addable, r.addBetween, r.deletable, r.duplicable, r.reorderable) {
		return filament.LocalItemSupport{}
	}

	return filament.LocalItemSupport{
		Component:    r,
		ExistingOnly: filament.HasCallbacks(r.addActionLabel, r.addBetweenActionLabel, r.addActionAlignment),
	}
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
func (r *Repeater) Methods() map[string]filament.Method {
	type item struct {
		Item string `json:"item"`
	}

	return map[string]filament.Method{
		repeaterAdd: filament.NewWriteMethod(func(ctx *filament.Context, arguments struct {
			After *string `json:"after"`
		},
		) (any, error) {
			items := r.Items(ctx)

			if allowed, err := r.addable.Resolve(ctx); !allowed || err != nil {
				return nil, err
			}

			if arguments.After != nil {
				if allowed, err := r.addBetween.Resolve(ctx); !allowed || err != nil {
					return nil, err
				}
			}

			if full, err := r.ItemsFull(ctx, items); full || err != nil {
				return nil, err
			}

			added := filament.Item{Key: items.NewKey(), Values: map[string]any{}}

			if arguments.After == nil {
				r.SetItems(ctx, append(items, added))

				return nil, nil
			}

			if index := itemIndex(items, *arguments.After); index >= 0 {
				r.SetItems(ctx, slices.Insert(items, index+1, added))
			}

			return nil, nil
		}),
		repeaterDelete: filament.NewWriteMethod(func(ctx *filament.Context, arguments struct {
			Item     string          `json:"item"`
			Identity json.RawMessage `json:"identity,omitempty"`
		},
		) (any, error) {
			items := r.Items(ctx)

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
					return nil, wire.InvalidArguments("arguments", "The item has changed. Open the confirmation again.")
				}
			}
			if allowed, err := r.deletable.Resolve(r.ItemContext(ctx, arguments.Item)); !allowed || err != nil {
				return nil, err
			}

			r.SetItems(ctx, slices.Delete(items, index, index+1))

			return nil, nil
		}),
		repeaterDuplicate: filament.NewWriteMethod(func(ctx *filament.Context, arguments item) (any, error) {
			if r.ItemIdentity() != "" {
				return nil, web.Errorf(403, "Forbidden")
			}
			items := r.Items(ctx)

			index := itemIndex(items, arguments.Item)
			if index < 0 {
				return nil, nil
			}

			if full, err := r.ItemsFull(ctx, items); full || err != nil {
				return nil, err
			}

			if allowed, err := r.duplicable.Resolve(r.ItemContext(ctx, arguments.Item)); !allowed || err != nil {
				return nil, err
			}

			copied := items[index].Clone(items.NewKey())
			r.SetItems(ctx, slices.Insert(items, index+1, copied))

			return nil, nil
		}),
		repeaterReorder: filament.NewWriteMethod(func(ctx *filament.Context, arguments struct {
			Items []string `json:"items"`
		},
		) (any, error) {
			if allowed, err := r.reorderable.Resolve(ctx); !allowed || err != nil {
				return nil, err
			}

			// One pass, since the browser decides how many keys it sends.
			items := r.Items(ctx)
			reordered := make(filament.Items, 0, len(items))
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

			r.SetItems(ctx, reordered)

			return nil, nil
		}),
	}
}

// Props returns the label of the button that adds an item and which changes
// to the items the user can make.
func (r *Repeater) Props(ctx *filament.Context, field filament.ResolvedField) (any, error) {
	alignment, err := filament.AlignmentProp(ctx, r.addActionAlignment)
	if err != nil {
		return nil, err
	}

	fallback := ""
	if !r.HasLabelExpression() {
		fallback = "Add to " + field.ValidationLabel()
	}
	props := map[string]any{
		"addActionLabel":        filament.OrIfBlank(r.addActionLabel, fallback),
		"addable":               r.addable,
		"reorderable":           r.reorderable,
		"addBetween":            r.addBetween,
		"addBetweenActionLabel": filament.OrIfBlank(r.addBetweenActionLabel, "Insert between"),
		"addActionAlignment":    alignment,
		"simple":                r.SimpleItem() != "",
	}
	if len(r.table) > 0 {
		props["table"] = r.table
	}

	return props, nil
}

// ItemType selects the renderer for the repeater's item actions.
func (r *Repeater) ItemType() string { return "repeater-item" }

// ShouldRenderWithItem keeps table headings and cells together on partial renders.
func (r *Repeater) ShouldRenderWithItem() bool { return len(r.table) > 0 }

// ItemProps returns whether the item can be deleted and duplicated, each
// only when it's not always allowed. Record-backed items are never
// duplicated, whatever Duplicable says.
func (r *Repeater) ItemProps(*filament.Context) (map[string]any, error) {
	props := map[string]any{}

	if allowed, always := r.deletable.Value(); !always || !allowed {
		props["deletable"] = r.deletable
	}

	if r.ItemIdentity() != "" {
		props["duplicable"] = false
	} else if allowed, always := r.duplicable.Value(); !always || !allowed {
		props["duplicable"] = r.duplicable
	}

	return props, nil
}

// itemIndex returns the index of the item key in items, or -1.
func itemIndex(items filament.Items, key string) int {
	return slices.IndexFunc(items, func(found filament.Item) bool { return found.Key == key })
}
