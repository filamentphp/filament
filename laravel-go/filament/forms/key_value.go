package forms

import (
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// KeyValue edits named values, such as metadata, as rows of a key and its
// value.
//
// It fills from a map, in key order since Go maps have none, or from a list
// of rows with "key" and "value", in their order. The submit handler receives
// a map[string]any of keys to values, without the blank rows, or a list of
// rows with [KeyValue.SubmitAsList]. A number, bool or nil the user leaves
// alone keeps its type, an edited value is text, and an emptied one is nil.
// Every row with a value needs a key, and no two rows can have the same key.
type KeyValue struct {
	filament.ItemsBase[*KeyValue]

	name               string
	rows               *filament.Prop[*filament.Schema]
	keyLabel           filament.Prop[string]
	valueLabel         filament.Prop[string]
	keyPlaceholder     filament.Prop[string]
	valuePlaceholder   filament.Prop[string]
	editableKeys       filament.Prop[bool]
	editableValues     filament.Prop[bool]
	addActionLabel     filament.Prop[string]
	deleteActionLabel  filament.Prop[string]
	reorderActionLabel filament.Prop[string]
	addable            filament.Prop[bool]
	deletable          filament.Prop[bool]
	reorderable        filament.Prop[bool]
	submitAsList       bool
	defaults           defaultItems
	invalidActions     invalidActions
}

var _ filament.Field = (*KeyValue)(nil)

// NewKeyValue returns a key-value field for the form value name, which starts
// with one blank row. Until [KeyValue.Label] sets one, its label comes from
// the name.
func NewKeyValue(name string) *KeyValue {
	field := &KeyValue{
		name:               name,
		keyLabel:           orTranslated(filament.Prop[string]{}, "filament-forms::components.key_value.fields.key.label"),
		valueLabel:         orTranslated(filament.Prop[string]{}, "filament-forms::components.key_value.fields.value.label"),
		editableKeys:       filament.NewProp[bool](true),
		editableValues:     filament.NewProp[bool](true),
		addActionLabel:     orTranslated(filament.Prop[string]{}, "filament-forms::components.key_value.actions.add.label"),
		deleteActionLabel:  orTranslated(filament.Prop[string]{}, "filament-forms::components.key_value.actions.delete.label"),
		reorderActionLabel: orTranslated(filament.Prop[string]{}, "filament-forms::components.key_value.actions.reorder.label"),
		addable:            filament.NewProp[bool](true),
		deletable:          filament.NewProp[bool](true),
	}
	field.ItemsBase = filament.NewItemsBase(field, "key-value", name)

	return field.buildRows()
}

// NewKeyValueFromAttribute returns a key-value field named after the case,
// with its attribute's label and rules.
func NewKeyValueFromAttribute(attributeCase filament.HasAttribute) *KeyValue {
	return filament.FromAttribute(attributeCase, NewKeyValue)
}

// buildRows runs in each setter the rows use, since requests share the field.
func (k *KeyValue) buildRows() *KeyValue {
	k.rows = fields.KeyValueSchema(fields.KeyValueSettings{
		KeyLabel: k.keyLabel, ValueLabel: k.valueLabel,
		KeyPlaceholder: k.keyPlaceholder, ValuePlaceholder: k.valuePlaceholder,
		EditableKeys: k.editableKeys, EditableValues: k.editableValues,
	}).(*filament.Prop[*filament.Schema])

	return k
}

// Default sets the values the field starts with when the form has none: a
// map, a list of rows, or a func(ctx *filament.Context) (any, error).
func (k *KeyValue) Default[V map[string]any | map[string]string | []any | []map[string]any | func(ctx *filament.Context) (any, error)](values V) *KeyValue {
	k.defaults = newDefaultItems(k, values)

	return k
}

// KeyLabel sets the heading of the keys, which also labels each key input: a
// string, a callback, or an [filament.Expression] the browser follows. It's
// "Key" until it's set, or while it's blank.
func (k *KeyValue) KeyLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *KeyValue {
	k.keyLabel = orTranslated(filament.NewProp[string](label), "filament-forms::components.key_value.fields.key.label")

	return k.buildRows()
}

// ValueLabel sets the heading of the values, which also labels each value
// input, as [KeyValue.KeyLabel] takes it. It's "Value" until it's set, or
// while it's blank.
func (k *KeyValue) ValueLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *KeyValue {
	k.valueLabel = orTranslated(filament.NewProp[string](label), "filament-forms::components.key_value.fields.value.label")

	return k.buildRows()
}

// KeyPlaceholder sets the text shown in an empty key input: a string, a
// callback, or an [filament.Expression] the browser follows. An empty text
// shows none.
func (k *KeyValue) KeyPlaceholder[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](placeholder V) *KeyValue {
	k.keyPlaceholder = filament.NewProp[string](placeholder)

	return k.buildRows()
}

// ValuePlaceholder sets the text shown in an empty value input, as
// [KeyValue.KeyPlaceholder] takes it.
func (k *KeyValue) ValuePlaceholder[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](placeholder V) *KeyValue {
	k.valuePlaceholder = filament.NewProp[string](placeholder)

	return k.buildRows()
}

// EditableKeys sets whether the user can edit the keys, true until it's set: a
// bool, a callback, or an [filament.Expression] the browser follows. It only
// makes the inputs read-only: the server accepts any key a request sends, so
// check the submitted values when a user must not change them.
func (k *KeyValue) EditableKeys[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](editable V) *KeyValue {
	k.editableKeys = filament.NewProp[bool](editable)

	return k.buildRows()
}

// EditableValues sets whether the user can edit the values, as
// [KeyValue.EditableKeys] does for the keys.
func (k *KeyValue) EditableValues[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](editable V) *KeyValue {
	k.editableValues = filament.NewProp[bool](editable)

	return k.buildRows()
}

// Addable sets whether the user can add rows, true until it's set: a bool, a
// callback, or an [filament.Expression] the browser follows. The server checks
// it again before adding, not when the form submits the rows.
func (k *KeyValue) Addable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](addable V) *KeyValue {
	k.addable = filament.NewProp[bool](addable)

	return k
}

// Deletable sets whether the user can delete a row, true until it's set: a
// bool, a callback, or an [filament.Expression] the browser follows. It's
// worked out for each row, inside it, so ctx.Get("key") reads the row's key.
// The server checks it again before deleting, not when the form submits the
// rows.
func (k *KeyValue) Deletable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](deletable V) *KeyValue {
	k.deletable = filament.NewProp[bool](deletable)

	return k
}

// Reorderable sets whether the user can reorder the rows, false until it's
// set: a bool, a callback, or an [filament.Expression] the browser follows. The
// server checks it again before reordering, not when the form submits the rows.
func (k *KeyValue) Reorderable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](reorderable V) *KeyValue {
	k.reorderable = filament.NewProp[bool](reorderable)

	return k
}

// SubmitAsList submits a list of rows with "key" and "value" in their order,
// instead of a map, which has none.
func (k *KeyValue) SubmitAsList(condition bool) *KeyValue {
	k.submitAsList = condition

	return k
}

// AddActionLabel sets the label of the add button: a string, a callback, or an
// [filament.Expression] the browser follows. It's "Add row" until it's set, or
// while it's blank. [KeyValue.AddAction]'s own label wins over it.
func (k *KeyValue) AddActionLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *KeyValue {
	k.addActionLabel = orTranslated(filament.NewProp[string](label), "filament-forms::components.key_value.actions.add.label")

	return k
}

// DeleteActionLabel sets the label of each row's delete button, as
// [KeyValue.AddActionLabel] takes it. It's "Delete row" until it's set, or
// while it's blank.
func (k *KeyValue) DeleteActionLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *KeyValue {
	k.deleteActionLabel = orTranslated(filament.NewProp[string](label), "filament-forms::components.key_value.actions.delete.label")

	return k
}

// ReorderActionLabel sets the label of each row's reorder button, as
// [KeyValue.AddActionLabel] takes it. It's "Reorder row" until it's set, or
// while it's blank.
func (k *KeyValue) ReorderActionLabel[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](label V) *KeyValue {
	k.reorderActionLabel = orTranslated(filament.NewProp[string](label), "filament-forms::components.key_value.actions.reorder.label")

	return k
}

// AddAction customizes the button beneath the rows with a callback, or
// restores the default with true. The other button customizers take the same.
func (k *KeyValue) AddAction[V actionCustomizer](configure V) *KeyValue {
	customizeItemAction(k, &k.invalidActions, "AddAction", addOperation, &k.addActionLabel, configure)

	return k
}

// DeleteAction customizes the button that deletes a row, in the row's scope.
func (k *KeyValue) DeleteAction[V actionCustomizer](configure V) *KeyValue {
	customizeItemAction(k, &k.invalidActions, "DeleteAction", deleteOperation, &k.deleteActionLabel, configure)

	return k
}

// ReorderAction customizes the drag handle, which sends the new order as
// `{ "items": [keys] }`.
func (k *KeyValue) ReorderAction[V actionCustomizer](configure V) *KeyValue {
	customizeItemAction(k, &k.invalidActions, "ReorderAction", reorderOperation, &k.reorderActionLabel, configure)

	return k
}

// Validate reports a Relationship, which the field doesn't support, and a
// button customizer given false or a nil callback.
func (k *KeyValue) Validate() error {
	problems := k.invalidActions.problems()
	if k.ItemIdentity() != "" {
		problems = append(problems, "it has Relationship, which it doesn't support; use a Repeater to edit related records")
	}

	return errors.Join(k.ItemsBase.Validate(), joinProblems(problems))
}

// ItemSchema returns the inputs of each row.
func (k *KeyValue) ItemSchema() *filament.Prop[*filament.Schema] { return k.rows }

// ItemType selects the renderer for the rows' actions.
func (k *KeyValue) ItemType() string { return "repeater-item" }

// ShouldRenderWithItem keeps the headings and the inputs they label together
// on partial renders.
func (k *KeyValue) ShouldRenderWithItem() bool { return true }

// DefaultState returns the values of [KeyValue.Default], or one blank row.
func (k *KeyValue) DefaultState(ctx *filament.Context) (any, error) {
	if k.defaults.set {
		return k.defaults.resolve(ctx, k)
	}

	return []any{map[string]any{}}, k.CheckDefaultItems(ctx, 1)
}

// LocalDefaultItemCount lets the browser start a new surrounding item with a
// blank row.
func (k *KeyValue) LocalDefaultItemCount() (int, bool) {
	if k.defaults.set || k.HasFillUsing() {
		return 0, false
	}

	return 1, true
}

// LocalItemSupport requires the browser to follow every permission.
func (k *KeyValue) LocalItemSupport() filament.LocalItemSupport {
	if filament.HasCallbacks(k.addable, k.deletable, k.reorderable) {
		return filament.LocalItemSupport{}
	}

	return filament.LocalItemSupport{
		Component:    k,
		ExistingOnly: k.defaults.set || filament.HasCallbacks(k.keyLabel, k.valueLabel, k.addActionLabel, k.deleteActionLabel, k.reorderActionLabel),
	}
}

// FilledItems turns a map of keys to values, or a list of rows, into rows.
// Without any, the field shows a blank row.
func (k *KeyValue) FilledItems(value any) (any, error) {
	var rows []any
	switch values := value.(type) {
	case nil:
	case map[string]any:
		for _, key := range slices.Sorted(maps.Keys(values)) {
			rows = append(rows, map[string]any{"key": key, "value": values[key]})
		}
	case []any:
		isListOfRows := !slices.ContainsFunc(values, func(item any) bool {
			_, isRow := item.(map[string]any)

			return !isRow
		})
		for index, item := range values {
			if !isListOfRows {
				rows = append(rows, map[string]any{"key": strconv.Itoa(index), "value": item})

				continue
			}
			// A missing key or value starts with its input's default.
			row := maps.Clone(item.(map[string]any))
			maps.DeleteFunc(row, func(name string, _ any) bool { return name != "key" && name != "value" })
			rows = append(rows, row)
		}
	default:
		return nil, fmt.Errorf("filament: key-value field %q requires a map of keys to values or a list of rows, got %T", k.name, value)
	}
	if len(rows) == 0 {
		rows = []any{map[string]any{}}
	}

	return rows, nil
}

// CallbackState returns a map of keys to values, without rows that have a
// blank key. The last row with a key wins. A value that isn't a map or a list
// stays as it is.
func (k *KeyValue) CallbackState(value any) any {
	items, isItems := value.(filament.Items)
	if !isItems {
		// A callback just set this value.
		normalized, err := wire.Normalize(value)
		if err != nil {
			return value
		}

		isRow := func(row any) bool { _, ok := row.(map[string]any); return ok }
		switch rows := normalized.(type) {
		case map[string]any:
			if len(rows) == 0 || slices.ContainsFunc(slices.Collect(maps.Values(rows)), func(row any) bool { return !isRow(row) }) {
				return rows
			}
			for _, key := range slices.Sorted(maps.Keys(rows)) {
				items = append(items, filament.Item{Key: key, Values: rows[key].(map[string]any)})
			}
		case []any:
			if len(rows) > 0 && !slices.ContainsFunc(rows, func(key any) bool { _, ok := key.(string); return !ok }) {
				// The items' keys.
				return value
			}
			if slices.ContainsFunc(rows, func(row any) bool { return !isRow(row) }) {
				values := make(map[string]any, len(rows))
				for index, row := range rows {
					values[strconv.Itoa(index)] = row
				}

				return values
			}
			for index, row := range rows {
				items = append(items, filament.Item{Key: strconv.Itoa(index), Values: row.(map[string]any)})
			}
		case nil:
		default:
			return value
		}
	}

	values := make(map[string]any, len(items))
	for _, item := range items {
		if !hasKey(item.Values) {
			continue
		}
		// An unvalidated key can hold anything.
		switch key := item.Values["key"].(type) {
		case string:
			values[key] = item.Values["value"]
		case json.Number:
			values[key.String()] = item.Values["value"]
		}
	}

	return values
}

// MapItem submits the rows as a map of their keys to their values, unless
// [KeyValue.SubmitAsList] keeps them as a list.
func (k *KeyValue) MapItem() (key, value string) {
	if k.submitAsList {
		return "", ""
	}

	return "key", "value"
}

// ShouldSubmitItem leaves out fully blank rows, such as the one a new field
// starts with. 0, false and spaces are values.
func (k *KeyValue) ShouldSubmitItem(item map[string]any) bool {
	return hasKey(item) || (item["value"] != nil && item["value"] != "")
}

// ValidateState requires a row with a key when the field is required.
func (k *KeyValue) ValidateState(_ *filament.Context, value any, field filament.ResolvedField) (string, error) {
	items, _ := value.(filament.Items)
	if slices.ContainsFunc(items, func(item filament.Item) bool { return hasKey(item.Values) }) {
		return "", nil
	}

	return field.RequiredError(nil), nil
}

func hasKey(row map[string]any) bool {
	key, isText := row["key"].(string)

	return row["key"] != nil && (!isText || strings.TrimSpace(key) != "")
}

// Methods returns the add, delete and reorder methods, which [Repeater.Methods]
// describes.
func (k *KeyValue) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		addOperation:     addItemMethod(k, k.addable, filament.NewProp[bool](false), k.ItemsFull),
		deleteOperation:  deleteItemMethod(k, k.deletable, true),
		reorderOperation: reorderItemsMethod(k, k.reorderable),
	}
}

// Props returns the field's labels and permissions.
func (k *KeyValue) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{
		"keyLabel":           k.keyLabel,
		"valueLabel":         k.valueLabel,
		"addActionLabel":     k.addActionLabel,
		"deleteActionLabel":  k.deleteActionLabel,
		"reorderActionLabel": k.reorderActionLabel,
		"addable":            k.addable,
		"reorderable":        k.reorderable,
	}, nil
}

// ItemProps returns whether the row can be deleted, unless it always can.
func (k *KeyValue) ItemProps(*filament.Context) (map[string]any, error) {
	if allowed, fixed := k.deletable.Value(); fixed && allowed {
		return nil, nil
	}

	return map[string]any{"deletable": k.deletable}, nil
}
