package filament

import (
	"cmp"
	"errors"
	"fmt"
	"reflect"
	"slices"
	"strconv"
	"strings"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/str"
)

// Relation is a manager or a group of managers on an Edit or View page.
type Relation interface {
	relationKey(int) string
	relationTab(*Context, string, bool) (*Tab, error)
}

// RelationManager displays records reached through one of the owner's relationships.
type RelationManager struct {
	key, name    string
	ownerType    reflect.Type
	related      ResourceReader
	relatedType  reflect.Type
	relatedTitle func() string
	relatedTable func() *Table
	bind         func(*Context, *Table) error
	table        func(*Context, *Table) (*Table, error)
	title        *Prop[string]
	visible      Prop[bool]
	schema       *Schema
	readOnly     *Prop[bool]
	tab          func(*Context, *Tab) (*Tab, error)
}

// NewRelationManager names a collection relationship on Owner.
func NewRelationManager[Owner, Related any](name string) *RelationManager {
	manager := &RelationManager{visible: fixed(true), schema: NewSchema().LazyLoaded(true)}
	manager.relationship[Owner, Related](name)

	return manager
}

// Key sets the relation query parameter instead of the registration index.
func (m *RelationManager) Key(key string) *RelationManager {
	m.key = key

	return m
}

// RelatedResource reuses a registered resource's query, authorization, labels and table.
func (m *RelationManager) RelatedResource[T any](resource *Resource[T]) *RelationManager {
	if resource == nil {
		panic("filament: use WithoutRelatedResource to remove a related resource")
	}
	m.related = resource
	m.relatedTable = resource.GetTable
	m.relatedTitle = func() string {
		if resource.titleCaseModelLabel {
			return str.Title(resource.pluralLabel())
		}

		return resource.pluralLabel()
	}

	return m
}

// WithoutRelatedResource uses an independent table on the relationship again.
func (m *RelationManager) WithoutRelatedResource() *RelationManager {
	m.related, m.relatedTitle, m.relatedTable = nil, nil, nil

	return m
}

type relationshipTableSetting interface {
	*Table | func(*Table) *Table | func(*Context, *Table) (*Table, error)
}

// Table replaces the table or customizes a fresh copy for the current owner.
func (m *RelationManager) Table[V relationshipTableSetting](table V) *RelationManager {
	switch value := any(table).(type) {
	case *Table:
		m.table = func(*Context, *Table) (*Table, error) { return value, nil }
	case func(*Table) *Table:
		m.table = func(_ *Context, table *Table) (*Table, error) { return value(table), nil }
	case func(*Context, *Table) (*Table, error):
		m.table = value
	}

	return m
}

// Visible narrows access after the related resource's authorization check.
func (m *RelationManager) Visible[V bool | func(*Context) (bool, error)](condition V) *RelationManager {
	m.visible = NewProp[bool](condition)

	return m
}

// Title sets the tab label and default table heading.
func (m *RelationManager) Title[V string | func(*Context) (string, error)](title V) *RelationManager {
	m.title = new(NewProp[string](title))

	return m
}

type relationTabSetting interface {
	func(*Tab) *Tab | func(*Context, *Tab) (*Tab, error)
}

// Tab customizes the manager's tab without changing its table heading.
func (m *RelationManager) Tab[V relationTabSetting](configure V) *RelationManager {
	m.tab = relationTabCallback(configure)

	return m
}

// LazyLoaded defers reading the table until it is visible, by default.
func (m *RelationManager) LazyLoaded[V bool | func(*Context) (bool, error)](condition V) *RelationManager {
	m.schema.LazyLoaded(condition)

	return m
}

// LoadingPlaceholder replaces the manager's loading indicator with decorative HTML.
// A callback may return a nil *HTMLString to use the default indicator.
func (m *RelationManager) LoadingPlaceholder[V loadingPlaceholderContent](placeholder V) *RelationManager {
	m.schema.LoadingPlaceholder(placeholder)

	return m
}

// WithoutLoadingPlaceholder restores the default loading indicator.
func (m *RelationManager) WithoutLoadingPlaceholder() *RelationManager {
	m.schema.WithoutLoadingPlaceholder()

	return m
}

// ReadOnly overrides the page's default for actions, editable columns and reordering.
func (m *RelationManager) ReadOnly[V bool | func(*Context) (bool, error)](condition V) *RelationManager {
	m.readOnly = new(NewProp[bool](condition))

	return m
}

// WithoutReadOnly restores the page's default for this manager.
func (m *RelationManager) WithoutReadOnly() *RelationManager {
	m.readOnly = nil

	return m
}

// ReadOnlyRelationManagersOnResourceViewPagesByDefault controls the default for View pages.
func (p *Panel) ReadOnlyRelationManagersOnResourceViewPagesByDefault[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.readOnlyViewRelations = NewProp[bool](condition)

	return p
}

func (m *RelationManager) relationship[Owner, Related any](name string) {
	m.name = db.ColumnName(name)
	m.ownerType = reflect.TypeFor[Owner]()
	m.relatedType = reflect.TypeFor[Related]()
	m.bind = func(ctx *Context, table *Table) error {
		owner, err := ctx.Subject[Owner]()
		if err != nil || owner == nil {
			return cmp.Or(err, auth.DenyAsNotFound())
		}

		return bindRelationshipTable[Related](ctx, table, owner, m.name, m.related)
	}
}

func (m *RelationManager) authorize(ctx *Context) error {
	if m.related == nil {
		return nil
	}
	if m.related.resourceModel() != m.relatedType || memoOf(ctx).panel.resources[m.related.resourceSlug()] != m.related {
		return errors.New("filament: the related resource must match the registered resource and relationship model")
	}

	return m.related.AuthorizeViewAny(ctx)
}

func (m *RelationManager) relationshipTitle() string {
	if m.relatedTitle != nil {
		return m.relatedTitle()
	}

	return str.Headline(m.name)
}

func (m *RelationManager) forRecord(ctx *Context, title string, readOnly bool) (*Table, error) {
	var table *Table
	if m.relatedTable != nil {
		table = m.relatedTable()
	} else {
		table = NewTable()
	}
	if m.table != nil {
		source := *table
		configured, err := m.table(ctx.Clone(), table)
		if err != nil {
			return nil, err
		}
		if configured == nil {
			return nil, errors.New("filament: expected a relation manager table")
		}
		table = configured.clone()
		if m.related != nil {
			table.resource, table.query, table.checkFilters = source.resource, source.query, source.checkFilters
			table.actionSource, table.queryBadges = source.actionSource, source.queryBadges
			table.list, table.reorderPolicy = source.list, source.reorderPolicy
			table.pluralModelLabel = source.pluralModelLabel
			if !table.keySet {
				table.ComponentBase.Key(source.GetKey())
			}
		}
	}
	if err := m.bind(ctx, table); err != nil {
		return nil, err
	}
	if table.heading == nil {
		table.Heading(title)
	}
	table.pluralModelLabel = cmp.Or(table.pluralModelLabel, title)
	table.relationshipReadOnly = readOnly
	if readOnly || table.usesLinkKeys() {
		table.WithoutReordering()
	}

	return table, nil
}

func (m *RelationManager) component(ctx *Context, key string, readOnly bool) (*SchemaGroup, string, error) {
	if allowed, err := resourceAllowed(m.authorize(ctx)); err != nil || !allowed {
		return nil, "", err
	}
	if visible, err := m.visible.Resolve(ctx); err != nil || !visible {
		return nil, "", err
	}
	title := m.relationshipTitle()
	var err error
	if m.title != nil {
		title, err = m.title.Resolve(ctx)
		if err != nil {
			return nil, "", err
		}
	}
	if m.readOnly != nil {
		readOnly, err = m.readOnly.Resolve(ctx)
		if err != nil {
			return nil, "", err
		}
	}
	table, err := m.forRecord(ctx, title, readOnly)
	if err != nil {
		return nil, "", err
	}

	schema := m.schema.snapshot().Components([]Component{table})

	return NewSchemaGroup(schema).Key("relation-" + key), title, nil
}

func (m *RelationManager) relationKey(index int) string { return cmp.Or(m.key, strconv.Itoa(index)) }

func (m *RelationManager) relationTab(ctx *Context, key string, readOnly bool) (*Tab, error) {
	group, title, err := m.component(ctx, key, readOnly)
	if err != nil || group == nil {
		return nil, err
	}
	tab := NewTab(title)
	if m.tab != nil {
		tab, err = m.tab(ctx.Clone(), tab)
		if err != nil || tab == nil {
			return nil, err
		}
	}

	return tab.Key(key).Schema(NewSchema(group)), nil
}

func relationTabCallback[V relationTabSetting](configure V) func(*Context, *Tab) (*Tab, error) {
	if fixed, ok := any(configure).(func(*Tab) *Tab); ok {
		return func(_ *Context, tab *Tab) (*Tab, error) { return fixed(tab), nil }
	}

	return any(configure).(func(*Context, *Tab) (*Tab, error))
}

// RelationGroup places several authorized managers on the same tab.
type RelationGroup struct {
	key      string
	label    Prop[string]
	managers Prop[[]*RelationManager]
	tab      func(*Context, *Tab) (*Tab, error)
}

// NewRelationGroup accepts managers in display order or one callback returning them.
func NewRelationGroup[L string | func(*Context) (string, error), V *RelationManager | func(*Context) ([]*RelationManager, error)](label L, managers ...V) *RelationGroup {
	group := &RelationGroup{label: NewProp[string](label)}
	if values, ok := any(managers).([]*RelationManager); ok {
		group.managers = fixed(slices.Clone(values))
	} else if len(managers) == 1 {
		group.managers = NewProp[[]*RelationManager](any(managers[0]).(func(*Context) ([]*RelationManager, error)))
	} else {
		panic("filament: a relation group takes managers or one callback")
	}

	return group
}

// Key sets the relation query parameter for the group.
func (g *RelationGroup) Key(key string) *RelationGroup {
	g.key = key

	return g
}

// Tab customizes the group's tab.
func (g *RelationGroup) Tab[V relationTabSetting](configure V) *RelationGroup {
	g.tab = relationTabCallback(configure)

	return g
}

func (g *RelationGroup) relationKey(index int) string { return cmp.Or(g.key, strconv.Itoa(index)) }

func (g *RelationGroup) relationTab(ctx *Context, key string, readOnly bool) (*Tab, error) {
	managers, err := g.managers.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	var components []Component
	for index, manager := range managers {
		component, _, err := manager.component(ctx, key+"-"+manager.relationKey(index), readOnly)
		if err != nil {
			return nil, err
		}
		if component != nil {
			components = append(components, component)
		}
	}
	if len(components) == 0 {
		return nil, nil
	}
	label, err := g.label.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	tab := NewTab(label)
	if g.tab != nil {
		tab, err = g.tab(ctx.Clone(), tab)
		if err != nil || tab == nil {
			return nil, err
		}
	}

	return tab.Key(key).Schema(components), nil
}

func checkRelations(managers []Relation) []Relation {
	seen := map[string]bool{"_content": true}
	for index, manager := range managers {
		if nilResourceDefinition(manager) {
			panic("filament: expected a relation manager or group")
		}
		key := manager.relationKey(index)
		if seen[key] || strings.TrimSpace(key) == "" || strings.Contains(key, ".") {
			panic(fmt.Sprintf("filament: invalid or duplicate relation key %q", key))
		}
		seen[key] = true
	}

	return append([]Relation{}, managers...)
}
