package filament

import (
	"crypto/sha256"
	"fmt"
	"reflect"
	"slices"
	"strconv"
	"strings"
)

// RepeatableEntryBase gives a read-only collection an item schema and entry labels.
// Implement TableColumnCount to require a fixed number of cells, or return zero for lists.
type RepeatableEntryBase[Self any] struct {
	entryLabel[Self]
	settings repeatableSettings
}

// RepeatableEntry is a read-only collection that embeds [RepeatableEntryBase].
type RepeatableEntry interface {
	baseComponent
	TableColumnCount() int
	repeatableBase() *repeatableSettings
}

type repeatableSettings struct {
	name      string
	state     *Prop[any]
	fallback  Prop[any]
	itemLimit Prop[int]
	grid      Columns
}

// NewRepeatableEntryBase uses the same paths and labels as [NewEntryBase].
func NewRepeatableEntryBase[Self any](self Self, name string) RepeatableEntryBase[Self] {
	return RepeatableEntryBase[Self]{
		entryLabel: newEntryLabel(self, name),
		settings:   repeatableSettings{name: name, itemLimit: fixed(DefaultItemLimit)},
	}
}

// State overrides the inherited source with a list, string-keyed map, nil or
// a callback returning (any, error). Native records remain typed subjects.
func (e *RepeatableEntryBase[Self]) State(state any) Self {
	setting := collectionProp(state)
	e.repeatableBase().state = &setting

	return e.self
}

// Default supplies the items for a missing or empty collection.
func (e *RepeatableEntryBase[Self]) Default(value any) Self {
	e.repeatableBase().fallback = collectionProp(value)

	return e.self
}

// Grid arranges the items themselves. Columns and Gap arrange each item's children.
func (e *RepeatableEntryBase[Self]) Grid[V int | Columns](columns V) Self {
	e.repeatableBase().grid = columnCounts(columns)

	return e.self
}

// ItemLimit bounds the number of rows before resolving their schemas. The
// callback runs without browser state. The default is [DefaultItemLimit].
func (e *RepeatableEntryBase[Self]) ItemLimit[V int | func(ctx *Context) (int, error)](limit V) Self {
	e.repeatableBase().itemLimit = NewProp[int](limit)

	return e.self
}

// RepeatableEntryProps returns the label and placeholder settings for Render.
func (e *RepeatableEntryBase[Self]) RepeatableEntryProps(ctx *Context) map[string]any {
	return e.labelProps(ctx)
}

func (e *RepeatableEntryBase[Self]) repeatableBase() *repeatableSettings { return &e.settings }

func collectionProp(value any) Prop[any] {
	if callback, ok := value.(func(*Context) (any, error)); ok {
		return Prop[any]{using: callback}
	}

	return fixed(value)
}

func checkRepeatableColumns(component RepeatableEntry, schema *Schema) error {
	if count := component.TableColumnCount(); count > 0 && count != len(schema.children()) {
		return fmt.Errorf("filament: repeatable entry %q has %d columns but %d item components", component.repeatableBase().name, count, len(schema.children()))
	}

	return nil
}

func (t *tree) hasRepeatableEntries() bool {
	// A subject-backed item can contain a preview that only resolves at render time.
	for index := range t.entries {
		if _, ok := t.entries[index].component.(RepeatableEntry); ok {
			return true
		}
	}

	return false
}

// A preview takes the keys of a rendered collection, not arbitrary lists from
// form input. Its descendants preview the declared fields at those same paths.
func (s *repeatableSettings) source(ctx *Context) (any, bool, error) {
	if s.state != nil {
		value, err := s.state.Resolve(ctx)

		return value, false, err
	}
	if ctx.where.entryScope.fromState {
		tree := ctx.where.tree
		path := relative(ctx.where.container, nil, s.name)
		for _, index := range tree.fieldsAt(path) {
			field := &tree.entries[index]
			if field.itemSchema() == nil {
				continue
			}
			hidden, err := tree.schemaHidden(ctx, index, ctx.State)
			if err != nil {
				return nil, false, err
			}
			if !hidden {
				keys := make([]string, len(field.children))
				for position, child := range field.children {
					keys[position] = tree.entries[child].item
				}

				return keys, true, nil
			}
		}
	} else if subject, ok := ctx.subjectInstance().(*map[string]any); ok {
		return entrySubjectState(*subject, join(ctx.where.entryScope.subjectPath, s.name)), false, nil
	}

	return nil, false, nil
}

func (s *repeatableSettings) items(ctx *Context) (reflect.Value, bool, error) {
	value, preview, err := s.source(ctx)
	if err != nil {
		return reflect.Value{}, false, err
	}
	items, err := s.collection(value)
	if err != nil {
		return reflect.Value{}, false, err
	}
	if items.Len() == 0 && (s.fallback.value != nil || s.fallback.using != nil) {
		preview = false
		value, err = s.fallback.Resolve(ctx)
		if err != nil {
			return reflect.Value{}, false, err
		}
		items, err = s.collection(value)
		if err != nil {
			return reflect.Value{}, false, err
		}
	}
	limit, err := s.itemLimit.resolve(ctx, nil)
	if err != nil {
		return reflect.Value{}, false, err
	}
	if items.Len() > limit {
		return reflect.Value{}, false, fmt.Errorf("filament: repeatable entry %q holds %d items, more than its ItemLimit of %d", s.name, items.Len(), limit)
	}
	ctx.where.entryState = value

	return items, preview, nil
}

func (s *repeatableSettings) collection(value any) (reflect.Value, error) {
	items := reflect.ValueOf(value)
	switch items.Kind() {
	case reflect.Invalid:
		return reflect.ValueOf([]any{}), nil
	case reflect.Slice, reflect.Array:
		return items, nil
	case reflect.Map:
		if items.Type().Key().Kind() == reflect.String {
			return items, nil
		}
	}

	return reflect.Value{}, fmt.Errorf("filament: repeatable entry %q requires a list, string-keyed map or nil, got %T", s.name, value)
}

func renderRepeatableItems(ctx *Context, owner *entry, component RepeatableEntry) ([]wireNode, error) {
	settings := component.repeatableBase()
	items, preview, err := settings.items(ctx)
	if err != nil {
		return nil, err
	}
	var keys []reflect.Value
	if items.Kind() == reflect.Map {
		keys = items.MapKeys()
		slices.SortFunc(keys, func(left, right reflect.Value) int { return strings.Compare(left.String(), right.String()) })
	}
	base := component.componentBase()
	address, parentKeys := "location:"+owner.location, owner.keys
	if base.key != "" {
		address, parentKeys = "key:"+owner.key, with(owner.keys, base.key)
	}
	rows := make([]wireNode, 0, items.Len())
	for index := range items.Len() {
		key := strconv.Itoa(index)
		var item any
		switch {
		case preview:
			key = items.Index(index).String()
		case keys != nil:
			key, item = keys[index].String(), items.MapIndex(keys[index]).Interface()
		default:
			item = items.Index(index).Interface()
		}
		inside := at(ctx, where{container: ctx.where.container, entryScope: ctx.where.entryScope}, ctx.State)
		inside.itemKey, inside.itemIndex = key, index
		inside.where.entryScope.displayItem = true
		if preview {
			if path, absolute := strings.CutPrefix(settings.name, "/"); absolute {
				inside.where.container = []string{path, key}
			} else {
				inside.where.container = with(with(inside.where.container, settings.name), key)
			}
		} else {
			inside.where.entryScope.fromState = false
			inside.where.entryScope.subjectPath = ""
			inside.subject = itemSubject(item, ctx.subject)
			if inside.subject == nil {
				return nil, fmt.Errorf("filament: repeatable entry %q requires map or struct items, got %T", settings.name, item)
			}
		}
		schema, err := base.schema.Resolve(inside)
		if err != nil {
			return nil, err
		}
		if err := checkRepeatableColumns(component, schema); err != nil {
			return nil, err
		}

		// Keep arbitrary map keys out of component paths, including dotted and
		// private keys. Unkeyed entries sharing a source still own distinct rows.
		segment := fmt.Sprintf("repeatable-%x", sha256.Sum256([]byte(address+"\x00"+key)))
		rowKeys := with(parentKeys, segment)
		// Resolve only at render time, outside form discovery and persistence.
		// Expressions still use the enclosing form's browser-visible fields.
		row := &tree{source: ctx.where.tree, flags: map[int]ownFlags{}, hiddenUsing: map[int]bool{}, values: ctx.State, stale: true}
		mode := resolveMode{live: true, dynamic: true, ctx: inside, state: ctx.State, entryScope: inside.where.entryScope}
		if err := row.walk(schema, rowKeys, inside.where.container, -1, mode); err != nil {
			return nil, err
		}
		if repeated := row.duplicateKeys(); len(repeated) > 0 {
			return nil, fmt.Errorf("filament: more than one component has the key %q", repeated[0])
		}
		row.index()
		children, err := row.renderRoots(inside, ctx.State)
		if err != nil {
			return nil, err
		}
		rows = append(rows, wireNode{
			Type: "repeatable-item", Key: strings.Join(rowKeys, "."), Props: struct{}{},
			SchemaLayout: base.childLayout.apply(schema.wireLayout()), Schema: children,
		})
	}

	return rows, nil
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
