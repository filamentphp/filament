package filament

import (
	"errors"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
)

// ContentTabPosition places the Edit or View content relative to the managers.
type ContentTabPosition string

// The content tab appears before the relation managers by default.
const (
	ContentTabPositionBefore ContentTabPosition = "before"
	ContentTabPositionAfter  ContentTabPosition = "after"
)

type relationManagers struct {
	managers           []Relation
	combined           Prop[bool]
	relationTabKey     string
	relationTabHistory bool
	position           ContentTabPosition
	contentTab         func(*Context, *Tab) (*Tab, error)
	tabComponents      func(*Context, []*Tab) ([]*Tab, error)
}

// Relations replaces the managers on the resource's Edit and View pages.
func (r *Resource[T]) Relations(managers ...Relation) *Resource[T] {
	r.relations = checkRelations(managers)

	return r
}

// RelationManagers replaces the resource's managers on this page. Pass none to hide all.
func (p *Page) RelationManagers(managers ...Relation) *Page {
	p.managers = checkRelations(managers)

	return p
}

// WithoutRelationManagers restores the managers configured on the resource.
func (p *Page) WithoutRelationManagers() *Page {
	p.managers = nil

	return p
}

// CombinedRelationManagerTabsWithContent puts the page's content in the same tab bar.
func (p *Page) CombinedRelationManagerTabsWithContent[V bool | func(*Context) (bool, error)](condition V) *Page {
	p.combined = NewProp[bool](condition)

	return p
}

// RelationManagerTabsInQueryString sets the selected tab's URL parameter and whether tab changes add browser history entries.
func (p *Page) RelationManagerTabsInQueryString(key string, history bool) *Page {
	p.relationTabKey, p.relationTabHistory = key, history

	return p
}

// WithoutRelationManagerTabsInQueryString keeps the selected tab out of the URL.
func (p *Page) WithoutRelationManagerTabsInQueryString() *Page {
	return p.RelationManagerTabsInQueryString("", false)
}

// ContentTabPosition sets where the page's own tab appears, first by default.
func (p *Page) ContentTabPosition(position ContentTabPosition) *Page {
	p.position = position

	return p
}

// ContentTabComponent customizes the page's own tab.
func (p *Page) ContentTabComponent[V relationTabSetting](configure V) *Page {
	p.contentTab = relationTabCallback(configure)

	return p
}

// TabComponents reorders the combined tabs or inserts custom content among authorized tabs.
func (p *Page) TabComponents(configure func(*Context, []*Tab) ([]*Tab, error)) *Page {
	p.tabComponents = configure

	return p
}

// NewManageRelatedRecords starts a page for one relationship of a route record.
func NewManageRelatedRecords(path string) *Page {
	page := NewRecordPage(path)
	page.manageRelated = &RelationManager{}

	return page
}

// Relationship names the owner model's relationship for a ManageRelatedRecords page.
func (p *Page) Relationship[Owner, Related any](name string) *Page {
	p.manageRelated.relationship[Owner, Related](name)

	return p
}

// RelatedResource uses the related resource on a ManageRelatedRecords page.
func (p *Page) RelatedResource[T any](resource *Resource[T]) *Page {
	p.manageRelated.RelatedResource(resource)

	return p
}

// Table replaces or customizes the table on a ManageRelatedRecords page.
func (p *Page) Table[V relationshipTableSetting](table V) *Page {
	p.manageRelated.Table(table)

	return p
}

func (p *Page) withRelationManagers(ctx *Context) error {
	if ctx == nil {
		return nil
	}
	if manager := p.manageRelated; manager != nil && p.content == nil {
		table, err := manager.forRecord(ctx, manager.relationshipTitle(), false)
		if err != nil {
			return err
		}
		p.content = NewSchema(table)

		return nil
	}
	combined, err := p.combined.Resolve(ctx)
	if err != nil {
		return err
	}
	var tabs []*Tab
	var readOnly bool
	if p.viewRecord != nil && len(p.managers) > 0 {
		readOnly, err = memoOf(ctx).panel.readOnlyViewRelations.Resolve(ctx)
		if err != nil {
			return err
		}
	}
	for index, manager := range p.managers {
		tab, err := manager.relationTab(ctx, manager.relationKey(index), readOnly)
		if err != nil {
			return err
		}
		if tab != nil {
			tabs = append(tabs, tab)
		}
	}
	if !combined && len(tabs) == 0 {
		return nil
	}
	p.content = p.content.snapshot()
	if !combined && len(tabs) == 1 {
		p.content.components = append(p.content.components, tabs[0].GetSchema().children()...)
		return nil
	}
	if combined {
		key := "filament-panels::resources/pages/edit-record.content.tab.label"
		if p.viewRecord != nil {
			key = "filament-panels::resources/pages/view-record.content.tab.label"
		}
		content := NewTab(localization.Get(ctx, key))
		if p.contentTab != nil {
			content, err = p.contentTab(ctx.Clone(), content)
			if err != nil {
				return err
			}
			if content == nil {
				return errors.New("filament: expected a content tab")
			}
		}
		// Wrapping the page in a tab must not change form or action targets.
		body := NewSchema(p.content.components...)
		body.usesPageKeys = true
		content.Key("_content").Schema(body)
		if p.position == ContentTabPositionAfter {
			tabs = append(tabs, content)
		} else {
			tabs = slices.Insert(tabs, 0, content)
		}
		if p.tabComponents != nil {
			tabs, err = p.tabComponents(ctx.Clone(), tabs)
			if err != nil {
				return err
			}
		}
		p.content.components = nil
	}
	bar := NewTabs().Key("relationManagerTabs").Contained(false).Tabs(tabs)
	if p.relationTabKey != "" {
		bar.PersistTabInQueryStringKey(p.relationTabKey).PersistTabInQueryStringHistory(p.relationTabHistory)
	}
	p.content.components = append(p.content.components, bar)

	return nil
}
