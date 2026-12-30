package filament

import (
	"context"
	"errors"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
)

// ItemSchemaValidator checks the number of immediate components, including
// hidden ones, in a collection or display item. Fixed schemas are checked at
// startup when available and when rendering the collection, even if empty.
// Dynamic schemas are checked when each item renders.
type ItemSchemaValidator interface {
	ValidateItemSchema(componentCount int) error
}

// RequestItemSchemaValidator checks each displayed item's schema against
// settings resolved for the request, such as table columns from a callback.
type RequestItemSchemaValidator interface {
	ValidateRequestItemSchema(ctx *Context, componentCount int) error
}

func validateFixedItemSchema(component Component, setting *Prop[*Schema]) error {
	if setting != nil {
		if schema, fixed := setting.Value(); fixed {
			return validateItemSchema(component, len(schema.children()))
		}
	}

	return nil
}

func validateItemSchema(component Component, componentCount int) error {
	if validator, ok := component.(ItemSchemaValidator); ok {
		return validator.ValidateItemSchema(componentCount)
	}

	return nil
}

// ItemsBase gives a field with an ItemSchema of its own the methods to read
// and change the keyed items in its state. [CollectionBase] adds setters for
// the schema.
type ItemsBase[Self any] struct {
	FieldBase[Self]
	guards collectionGuards
}

// NewItemsBase creates the shared part of a field with items, whose
// ItemSchema method returns their schema.
func NewItemsBase[Self any](self Self, kind, name string) ItemsBase[Self] {
	return ItemsBase[Self]{FieldBase: NewFieldBase(self, kind, name)}
}

// CollectionBase gives a field a schema for each keyed item in its state.
type CollectionBase[Self any] struct {
	ItemsBase[Self]
	schema     Prop[*Schema]
	simpleItem string
}

// collectionGuards are the checks a collection's own methods make before
// deleting an item or reordering items. Saving its relationship applies them
// to the submitted items, so a submission can't do what the methods refuse.
type collectionGuards struct {
	canDeleteItem   func(itemContext *Context) (bool, error)
	canReorderItems func(ctx *Context) (bool, error)
}

func (r *ItemsBase[Self]) collectionGuards() *collectionGuards { return &r.guards }

func init() {
	fields.CollectionGuards = func(collection any, canDeleteItem func(context.Context) (bool, error), canReorderItems func(context.Context) (bool, error)) {
		guards := collection.(interface{ collectionGuards() *collectionGuards }).collectionGuards()
		guards.canDeleteItem = func(itemContext *Context) (bool, error) { return canDeleteItem(itemContext) }
		guards.canReorderItems = func(ctx *Context) (bool, error) { return canReorderItems(ctx) }
	}
}

// NewCollectionBase creates a collection field with an empty item schema.
func NewCollectionBase[Self any](self Self, kind, name string) CollectionBase[Self] {
	return CollectionBase[Self]{ItemsBase: NewItemsBase(self, kind, name), schema: fixed(NewSchema())}
}

// ItemLayout overrides the layout of a collection's selected item schema.
type ItemLayout struct{ layoutSettings }

// Columns updates the overrides for individual breakpoints.
func (l *ItemLayout) Columns[V columnSetting](columns V) {
	l.columns = l.columns.add("columns", columns)
}

// Gap sets the spacing override. A nil callback result inherits the schema's gap.
func (l *ItemLayout) Gap[V spacingSetting](gap V) { l.gap = newSpacing(gap) }

// WithoutGap restores the schema's gap.
func (l *ItemLayout) WithoutGap() { l.gap = nil }

// Dense overrides the schema's density unless the callback returns nil.
func (l *ItemLayout) Dense[V spacingSetting](dense V) { l.dense = newSpacing(dense) }

// WithoutDense restores the schema's density.
func (l *ItemLayout) WithoutDense() { l.dense = nil }

// Apply returns a copy, since several item types may share the same schema.
func (l *ItemLayout) Apply(schema *Schema) *Schema {
	item := schema.snapshot()
	item.layout = l.apply(schema)

	return item
}

// Columns overrides [Schema.Columns] inside each item, even when Schema is
// set later or returns a schema from a callback.
func (r *CollectionBase[Self]) Columns[V columnSetting](columns V) Self {
	r.itemLayout.Columns(columns)

	return r.self
}

// Gap overrides [Schema.Gap] inside each item, independently of Columns.
func (r *CollectionBase[Self]) Gap[V spacingSetting](gap V) Self {
	r.itemLayout.Gap(gap)

	return r.self
}

// WithoutGap restores the item schema's gap setting.
func (r *CollectionBase[Self]) WithoutGap() Self {
	r.itemLayout.WithoutGap()

	return r.self
}

// Dense overrides [Schema.Dense] inside each item.
func (r *CollectionBase[Self]) Dense[V spacingSetting](dense V) Self {
	r.itemLayout.Dense(dense)

	return r.self
}

// WithoutDense restores the item schema's density setting.
func (r *CollectionBase[Self]) WithoutDense() Self {
	r.itemLayout.WithoutDense()

	return r.self
}

// Schema sets each item's components, fixed or resolved inside that item from
// its current state. Callbacks never run during startup checks. It replaces
// [CollectionBase.Simple].
func (r *CollectionBase[Self]) Schema[V SchemaContent](components V) Self {
	r.schema = schemaSetting(components)
	r.simpleItem = ""

	return r.self
}

// OrderColumn stores each item's position, starting at 1, in an integer
// column of the related model, such as "position", when [FieldBase.Relationship]
// saves, and loads the items in that order. No field is needed for the column.
// An empty string clears it.
func (r *CollectionBase[Self]) OrderColumn(column string) Self {
	r.orderColumn = column
	if r.relationship != nil {
		r.relationship.orderColumn = column
	}

	return r.self
}

// Validate reports an OrderColumn without a Relationship to save it, and a
// RelationshipPersistence that doesn't fit the Relationship.
func (r *CollectionBase[Self]) Validate() error {
	var orderColumn error
	if r.orderColumn != "" && r.relationship == nil {
		orderColumn = errors.New("it has OrderColumn without Relationship")
	}

	return errors.Join(orderColumn, r.FieldBase.Validate())
}

// Simple makes each item hold one field, so the collection's value is a flat
// list, such as a list of email addresses. The form fills the items from that list and
// submits them as one. Inside an item, the value is still under the field's
// name, so ctx.Get("email") reads it and a hook sets the items as maps, such
// as []any{map[string]any{"email": "dan@example.com"}}. It replaces
// [CollectionBase.Schema].
func (r *CollectionBase[Self]) Simple(field Field) Self {
	r.schema = fixed(NewSchema(field))
	r.simpleItem = field.base().name

	return r.self
}

// ItemSchema returns the presentation schema inside each item, empty until
// Schema sets it.
func (r *CollectionBase[Self]) ItemSchema() *Prop[*Schema] { return &r.schema }

// SimpleItem returns the name of the one field each item holds, which
// [CollectionBase.Simple] sets, or "".
func (r *CollectionBase[Self]) SimpleItem() string { return r.simpleItem }

// Items returns a detached copy of the collection in a field method.
func (r *ItemsBase[Self]) Items(ctx *Context) Items {
	items, _ := ctx.State.Get(ctx.where.path).(Items)

	return items
}

// SetItems replaces the collection in a field's write method. Preserve existing
// keys and use [Items.NewKey] for each added item.
func (r *ItemsBase[Self]) SetItems(ctx *Context, items Items) {
	ctx.State.Set(ctx.where.path, items)
}

// CopyItem clones a row under a new key. Record-backed copies and their
// descendants start with new item keys and no record selectors.
func (r *ItemsBase[Self]) CopyItem(ctx *Context, item Item, key string) Item {
	copied := item.Clone(key)
	resolved := ctx.where.tree
	identified := false
	for _, index := range resolved.fieldsAt(ctx.where.path) {
		if selector := resolved.entries[index].field.ItemIdentity(); selector != "" {
			if selector != "type" {
				copied.Values[selector] = nil
			}
			identified = true
		}
	}

	// Find every nested collection while paths still use the original keys.
	prefix := join(ctx.where.path, item.Key) + "."
	collections := map[string]Items{}
	typed := map[string]bool{}
	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		path, nested := strings.CutPrefix(entry.path, prefix)
		if !nested || entry.itemSchema() == nil {
			continue
		}
		selector := entry.field.ItemIdentity()
		if selector == "type" {
			typed[path] = true
		}
		if !identified && selector == "" && !insidePaths(path, typed) {
			continue
		}
		value, _ := getPath(copied.Values, path)
		items, _ := value.(Items)
		collections[path] = items
		if selector != "" && selector != "type" {
			for _, child := range items {
				child.Values[selector] = nil
			}
		}
	}
	for _, items := range collections {
		taken := make(map[string]bool, len(items)*2)
		for _, child := range items {
			taken[child.Key] = true
		}
		for position := range items {
			items[position].Key = newItemKey(func(key string) bool { return taken[key] })
			taken[items[position].Key] = true
		}
	}

	return copied
}

// ItemsFull checks the item limit in a collection's write method.
func (r *ItemsBase[Self]) ItemsFull(ctx *Context, items Items) (bool, error) {
	maxItemsForProcessing, err := ctx.where.tree.maxItemsForProcessingAt(ctx, ctx.where.path)

	return len(items) >= maxItemsForProcessing, err
}

// CollectionContext returns the owning field's scope from an item schema,
// item props or a built-in button. Writes still reach the same form state.
func (r *ItemsBase[Self]) CollectionContext(ctx *Context) *Context {
	container := ctx.where.container
	if ctx.ItemKey() != "" {
		container = container[:len(container)-1]
	}
	path := strings.Join(container, ".")
	if resolved := ctx.where.tree; resolved != nil {
		for _, index := range resolved.fieldsAt(path) {
			if resolved.entries[index].field.base() == r.base() {
				return resolved.contextFor(ctx, index, ctx.State)
			}
		}
	}
	// A schema can resolve before the field index is complete.
	owner := at(ctx, where{container: container[:len(container)-1], path: path}, ctx.State)
	owner.itemKey, owner.itemIndex = "", 0

	return owner
}

// ItemContext scopes settings to an item present when the method started.
// A newly added item inherits the collection's subject until the next schema resolution.
func (r *ItemsBase[Self]) ItemContext(ctx *Context, key string) *Context {
	here := ctx.where
	here.container = with(with(ctx.where.container, r.base().name), key)

	inside := at(ctx, here, ctx.State)
	if index, exists := ctx.itemIndexes[key]; exists {
		item := &ctx.where.tree.entries[index]
		inside.itemKey, inside.itemIndex = key, item.position
		inside.subject = item.subject
		inside.where.entryScope = item.entryScope
	}

	return inside
}
