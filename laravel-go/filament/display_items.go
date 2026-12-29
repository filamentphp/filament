package filament

import (
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"reflect"
	"slices"
	"strconv"
	"strings"
)

// DisplayItemComponent renders its [ComponentBase.Schema] once per read-only
// item. Slots still render once outside the items. DisplayItems runs only
// when rendering a visible component, before [Renderer.Render].
type DisplayItemComponent interface {
	baseComponent
	// ItemType selects the renderer for each item's read-only wrapper.
	ItemType() string
	DisplayItems(ctx *Context) (DisplayItems, error)
}

// DisplayItems supplies subjects or scoped previews without sending their
// source data to the browser. Columns arranges the items, not their children.
type DisplayItems struct {
	Columns Columns
	values  reflect.Value
	preview []string
}

// NewDisplayItems makes each map or struct in a list or string-keyed map
// the subject of its item schema. Maps render in sorted key order.
func NewDisplayItems(value any) (DisplayItems, error) {
	items := reflect.ValueOf(value)
	switch items.Kind() {
	case reflect.Invalid, reflect.Slice, reflect.Array:
		return DisplayItems{values: items}, nil
	case reflect.Map:
		if items.Type().Key().Kind() == reflect.String {
			return DisplayItems{values: items}, nil
		}
	}

	return DisplayItems{}, fmt.Errorf("filament: display items require a list, string-keyed map or nil, got %T", value)
}

// EntryState returns the items as the owner's presentation callbacks read them
// from [Context.EntryState]: the resolved collection, or the item keys of a
// form state preview.
func (i DisplayItems) EntryState() any {
	if !i.values.IsValid() {
		return nil
	}

	return i.values.Interface()
}

// Len reports the number of items before resolving any child schemas.
func (i DisplayItems) Len() int {
	if !i.values.IsValid() {
		return 0
	}

	return i.values.Len()
}

// DisplayItemsFromState previews the ordered items of a browser-visible
// collection field. The path follows the same rules as [Context.Get].
// Callbacks without form state, such as item limits, get an empty preview.
func (c *Context) DisplayItemsFromState(path string) (DisplayItems, error) {
	tree := c.where.tree
	// An explicit example key would resolve here but wouldn't follow the
	// enclosing row once a real key replaces it.
	if tree == nil || tree.template != nil && hasTemplateItem(path) {
		return DisplayItems{}, nil
	}

	// Keep the declared path as one level, even if it contains dots.
	container, name := relativeScope(c.where.container, nil, path)
	for _, index := range tree.fieldsAt(join(strings.Join(container, "."), name)) {
		field := &tree.entries[index]
		if field.itemSchema() == nil {
			continue
		}
		hidden, err := tree.schemaHidden(c, index, c.State)
		if err != nil {
			return DisplayItems{}, err
		}
		if !hidden {
			keys := make([]string, len(field.children))
			for position, child := range field.children {
				keys[position] = tree.entries[child].item
			}

			return DisplayItems{values: reflect.ValueOf(keys), preview: with(container, name)}, nil
		}
	}

	return DisplayItems{}, nil
}

func (t *tree) hasDisplayItems() bool {
	// A subject-backed item can contain a preview that only resolves at render time.
	for index := range t.entries {
		if _, ok := t.entries[index].component.(DisplayItemComponent); ok {
			return true
		}
	}

	return false
}

func (t *tree) renderDisplayItems(ctx *Context, ownerIndex int, component DisplayItemComponent, items DisplayItems) ([]wireNode, error) {
	resolved, err := t.displayRows(ctx, ownerIndex, component, items, nil)
	if err != nil {
		return nil, err
	}
	base := component.componentBase()
	kind := component.ItemType()
	rows := make([]wireNode, 0, len(resolved))
	for _, row := range resolved {
		children, err := row.tree.renderRoots(row.ctx, ctx.State)
		if err != nil {
			return nil, err
		}
		row.ctx.where.entryState = items.EntryState()
		layout, err := base.childLayout.apply(row.schema).resolve(row.ctx)
		if err != nil {
			return nil, err
		}
		rows = append(rows, wireNode{
			Type: kind, Key: row.key, Props: struct{}{},
			SchemaLayout: layout, Schema: children,
		})
	}

	return rows, nil
}

type displayRow struct {
	id     string
	key    string
	tree   *tree
	ctx    *Context
	schema *Schema
}

// displayPrefix returns the levels around the rows of the display items at
// index and the start of each row's own level, which its ID completes.
// Unkeyed components sharing a source still own distinct rows.
func (t *tree) displayPrefix(index int, component DisplayItemComponent) (parentKeys []string, segment string) {
	owner := &t.entries[index]
	// A callback can put another collection in the same place.
	address, parentKeys := "location:"+owner.location+"\x00"+owner.kind(), owner.keys
	if named, ok := component.(interface{ EntryName() string }); ok {
		address += "\x00" + named.EntryName()
	}
	if key := component.componentBase().ownKey(); key != "" {
		address, parentKeys = "key:"+owner.key, with(owner.keys, key)
	}
	sum := sha256.Sum256([]byte(address))

	return parentKeys, "display-" + hex.EncodeToString(sum[:])[:16]
}

// displayRowID keeps arbitrary map keys out of component paths, including
// dotted and private keys. It includes the item's ID, so a later request
// can't reach a different record that moved into the same position, or for a
// list without IDs, the list's length.
func displayRowID(key string, item any, length int) string {
	identity := ""
	if length >= 0 {
		identity = "length:" + strconv.Itoa(length)
	}
	value := reflect.Indirect(reflect.ValueOf(item))
	switch value.Kind() {
	case reflect.Map:
		if value.Type().Key().Kind() == reflect.String {
			value = value.MapIndex(reflect.ValueOf("id").Convert(value.Type().Key()))
		}
	case reflect.Struct:
		value = value.FieldByName("ID")
	default:
		value = reflect.Value{}
	}
	if value.IsValid() && value.Kind() == reflect.Interface {
		value = value.Elem()
	}
	switch value.Kind() {
	case reflect.String, reflect.Bool, reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64,
		reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64, reflect.Float32, reflect.Float64:
		identity = "id:" + fmt.Sprint(value)
	}
	sum := sha256.Sum256([]byte(key + "\x00" + identity))

	return hex.EncodeToString(sum[:])[:48]
}

// displayRows resolves the rows of the display items, or only those whose
// IDs only holds, such as for a load of a few of their entries.
func (t *tree) displayRows(ctx *Context, ownerIndex int, component DisplayItemComponent, items DisplayItems, only map[string][]string) ([]displayRow, error) {
	owner := &t.entries[ownerIndex]
	requiresReadOnly := t.requiresReadOnly
	for ancestor := ownerIndex; ancestor >= 0 && !requiresReadOnly; ancestor = t.entries[ancestor].parent {
		settings := settingsOf(t.entries[ancestor].component)
		requiresReadOnly = settings.hasPollingConfiguration() || settings.hasRealtimeConfiguration() || settings.hasLazyLoadingConfiguration()
	}

	var keys []reflect.Value
	if items.values.Kind() == reflect.Map {
		keys = items.values.MapKeys()
		slices.SortFunc(keys, func(left, right reflect.Value) int { return strings.Compare(left.String(), right.String()) })
	}
	base := component.componentBase()
	parentKeys, segment := t.displayPrefix(ownerIndex, component)
	length := -1
	if keys == nil && items.preview == nil {
		length = items.Len()
	}
	rows := make([]displayRow, 0, items.Len())
	for index := range items.Len() {
		key := strconv.Itoa(index)
		inside := at(ctx, where{container: ctx.where.container, entryScope: ctx.where.entryScope}, ctx.State)
		inside.where.entryScope.displayItem = true
		var item any
		if items.preview != nil {
			key = items.values.Index(index).String()
			item = key
			inside.where.container = with(items.preview, key)
			inside.where.entryScope.fromState = true
		} else {
			if keys != nil {
				key, item = keys[index].String(), items.values.MapIndex(keys[index]).Interface()
			} else {
				item = items.values.Index(index).Interface()
			}
			inside.where.entryScope.fromState = false
			inside.where.entryScope.subjectPath = ""
			inside.subject = itemSubject(item, ctx.subject)
			if inside.subject == nil {
				return nil, fmt.Errorf("filament: display items must be maps or structs, got %T", item)
			}
		}
		id := displayRowID(key, item, length)
		if only != nil && only[id] == nil {
			continue
		}
		inside.itemKey, inside.itemIndex = key, index
		schema, err := base.schema.Resolve(inside)
		if err != nil {
			return nil, err
		}
		if owner.dynamic {
			if err := validateItemSchema(component, len(schema.children())); err != nil {
				return nil, err
			}
		}
		if validator, ok := component.(RequestItemSchemaValidator); ok {
			if err := validator.ValidateRequestItemSchema(ctx, len(schema.children())); err != nil {
				return nil, err
			}
		}

		rowKeys := with(parentKeys, segment+id)
		// Resolve only at render time, outside form discovery and persistence.
		// Expressions still use the enclosing form's browser-visible fields.
		row := &tree{source: ctx.where.tree, requiresReadOnly: requiresReadOnly, flags: map[int]ownFlags{}, hiddenUsing: map[int]bool{}, values: ctx.State, stale: true}
		mode := resolveMode{live: true, dynamic: true, direct: owner.direct, ctx: inside, state: ctx.State, entryScope: inside.where.entryScope}
		if err := row.walk(schema, rowKeys, inside.where.container, -1, mode); err != nil {
			return nil, err
		}
		row.index()
		if requiresReadOnly {
			for _, root := range row.roots {
				if !row.readOnlyBranch(root) {
					return nil, errors.New("filament: automatic refresh requires read-only display items")
				}
			}
		}
		if repeated := row.duplicateKeys(); len(repeated) > 0 {
			return nil, fmt.Errorf("filament: more than one component has the key %q", repeated[0])
		}
		rows = append(rows, displayRow{id: id, key: strings.Join(rowKeys, "."), tree: row, ctx: inside, schema: schema})
	}

	return rows, nil
}

// readDisplay scopes a resource record to the attributes the entry reads.
func readDisplay(here *Context, entry *entry, component Component) error {
	source := here.subject.display()
	reader, reads := component.(displayReader)
	if source == nil || !reads {
		return nil
	}
	values, err := source.read(here, entry, reader)
	if err != nil {
		return err
	}
	if here.subject.view != nil {
		here.where.displayValues = values

		return nil
	}
	here.subject = &subjectScope{subjectType: reflect.TypeFor[map[string]any](), instance: &values, parent: here.subject.parent, modelType: source.modelType}

	return nil
}

func displayItemsAt(here *Context, display DisplayItemComponent) (DisplayItems, error) {
	if err := validateFixedItemSchema(display, &display.componentBase().schema); err != nil {
		return DisplayItems{}, err
	}
	items, err := display.DisplayItems(here.Clone())
	if err != nil {
		return DisplayItems{}, err
	}
	if state := items.EntryState(); state != nil {
		here.where.entryState = state
	}

	return items, nil
}

// Keep record types and parent scopes without projecting whole records to JSON.
func itemSubject(item any, parent *subjectScope) *subjectScope {
	value := reflect.ValueOf(item)
	record := reflect.Indirect(value)
	if record.Kind() != reflect.Map && record.Kind() != reflect.Struct {
		return nil
	}
	if value.Kind() != reflect.Pointer {
		pointer := reflect.New(value.Type())
		pointer.Elem().Set(value)
		item = pointer.Interface()
	}

	return &subjectScope{subjectType: record.Type(), instance: item, parent: parent}
}
