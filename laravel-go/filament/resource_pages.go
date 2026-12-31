package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"regexp"
	"slices"
	"strings"

	"go.laravel.com/auth"
	"go.laravel.com/model"
	"go.laravel.com/str"
)

var resourcePagePath = regexp.MustCompile(`^[\w-]+(?:/(?:[\w-]+|\{record\}))*$`)

// NewResourcePage starts a page at a path relative to its resource slug.
func NewResourcePage(path string) *Page {
	page := NewPage(path)
	page.resourcePage = true

	return page.RelationManagerTabsInQueryString("relation", false)
}

// NewListRecords starts a resource page with the resource's table as its content.
func NewListRecords(path string) *Page {
	page := NewResourcePage(path)
	page.listRecords = true

	return page
}

// NewManageRecords starts a list page for a resource that manages its records
// in dialogs. It shows no breadcrumbs unless the page sets its own.
func NewManageRecords(path string) *Page {
	page := NewListRecords(path)
	page.manageRecords = true

	return page
}

type listTabs struct {
	tabs             []*ListTab
	defaultActiveTab string
}

// Tabs replaces the tabs above the list page's resource table, in display order.
func (p *Page) Tabs(tabs ...*ListTab) *Page {
	p.requireListRecords()
	seen := map[string]bool{}
	for _, tab := range tabs {
		if tab == nil || strings.TrimSpace(tab.key) == "" || seen[tab.key] {
			panic("filament: list tabs need unique, non-empty keys")
		}
		seen[tab.key] = true
	}
	p.tabs = slices.Clone(tabs)

	return p
}

// DefaultActiveTab selects a tab by key when the URL doesn't specify one.
func (p *Page) DefaultActiveTab(key string) *Page {
	p.requireListRecords()
	p.defaultActiveTab = key

	return p
}

// WithoutDefaultActiveTab restores the first tab as the default.
func (p *Page) WithoutDefaultActiveTab() *Page {
	return p.DefaultActiveTab("")
}

// GetTable returns the resource table with this page's tabs for use in [Page.Content].
func (p *Page) GetTable[T any](resource *Resource[T]) *Table {
	p.requireListRecords()
	table, err := resource.listPageTable(p.listTabs)
	if err != nil {
		panic(err)
	}

	return table
}

// NewCreateRecord starts a resource page with the create form.
func NewCreateRecord(path string) *Page {
	page := NewResourcePage(path)
	page.createRecord = true

	return page
}

// NewRecordPage starts a resource page about the record in its path, which must include {record}.
func NewRecordPage(path string) *Page {
	page := NewResourcePage(path)
	page.recordPage = true

	return page
}

// NewEditRecord starts a record page with the edit form.
func NewEditRecord(path string) *Page {
	page := NewRecordPage(path)
	page.editRecord = true

	return page
}

// Form replaces the edit action's fields on this edit page, so saving writes only these.
func (p *Page) Form(form *Schema) *Page {
	if !p.editRecord {
		panic("filament: Form requires a NewEditRecord page")
	}
	p.form = form

	return p
}

// WithoutForm restores the edit action's form.
func (p *Page) WithoutForm() *Page { return p.Form(nil) }

// ResourcePage returns the resource and registered page name, or nil and "" outside a resource page.
func (c *Context) ResourcePage() (ResourceReader, string) {
	memo := memoOf(c)
	for memo != nil && memo.owner != nil {
		memo = memoOf(memo.owner)
	}
	if memo == nil || memo.page == nil {
		return nil, ""
	}

	return memo.page.resource, memo.page.name
}

// Pages replaces the resource's named pages. Only index appears in navigation.
func (r *Resource[T]) Pages(pages map[string]*Page) *Resource[T] {
	if len(r.panels) > 0 {
		panic("filament: set the resource pages before registering it on a panel")
	}
	r.pages = maps.Clone(pages)

	return r
}

// HasPage reports whether the resource offers a page by this name.
func (r *Resource[T]) HasPage(name string) bool { return r.pages[name] != nil }

// CanAccessRecordPage checks the destination route, resource and record before linking to it.
func (r *Resource[T]) CanAccessRecordPage(ctx *Context, name string, record *T) (bool, error) {
	if record == nil || !r.HasPage(name) {
		return false, nil
	}
	key, err := r.recordPageKey(recordContext(ctx, record), name)

	return key != "", err
}

// ProtectAgainstConflicts checks eligible forms on this resource's pages for concurrent edits by default.
func (r *Resource[T]) ProtectAgainstConflicts(condition bool) *Resource[T] {
	r.protectsEditors = condition

	return r
}

// ModelLabel sets the singular name used to infer the plural label.
func (r *Resource[T]) ModelLabel(label string) *Resource[T] {
	r.modelLabel = label

	return r
}

// PluralModelLabel sets the default list title, navigation label and table
// empty state heading.
func (r *Resource[T]) PluralModelLabel(label string) *Resource[T] {
	r.pluralModelLabel = label

	return r
}

// Breadcrumb overrides the plural model label in resource page breadcrumbs.
func (r *Resource[T]) Breadcrumb(label string) *Resource[T] {
	r.breadcrumb = label

	return r
}

// TitleCaseModelLabel sets whether to capitalize the words in the model label.
func (r *Resource[T]) TitleCaseModelLabel(condition bool) *Resource[T] {
	r.titleCaseModelLabel = condition

	return r
}

// NavigationLabel sets the resource's navigation label independently of its list title.
func (r *Resource[T]) NavigationLabel(label string) *Resource[T] {
	r.navigation.navigationLabel = label

	return r
}

// NavigationIcon sets the icon of the resource's navigation item.
func (r *Resource[T]) NavigationIcon(icon string) *Resource[T] {
	r.navigation.navigationIcon = icon

	return r
}

// ActiveNavigationIcon sets the navigation icon while any resource page is open.
func (r *Resource[T]) ActiveNavigationIcon(icon string) *Resource[T] {
	r.navigation.activeNavigationIcon = icon

	return r
}

// NavigationGroup puts the resource's navigation item in this group.
func (r *Resource[T]) NavigationGroup(group string) *Resource[T] {
	r.navigation.navigationGroup = group

	return r
}

// NavigationSort sets the position of the resource's navigation item.
func (r *Resource[T]) NavigationSort(sort int) *Resource[T] {
	r.navigation.navigationSort = sort

	return r
}

// RegisterNavigation sets whether to show the index page in navigation.
func (r *Resource[T]) RegisterNavigation(condition bool) *Resource[T] {
	r.navigation.hiddenFromNavigation = !condition

	return r
}

// RecordSubNavigation links each of the resource's record pages to these
// entries for the same record: names of record pages in [Resource.Pages] and
// *[NavigationItem] links, such as RecordSubNavigation("view", "edit"). Pass a
// single func(ctx *Context, record *T) ([]any, error) to choose the entries
// for each record. Call it with none to remove the sub-navigation.
func (r *Resource[T]) RecordSubNavigation(entries ...any) *Resource[T] {
	// Go's type constraints can't describe a list that mixes names with items.
	if len(entries) == 1 {
		if using, ok := entries[0].(func(*Context, *T) ([]any, error)); ok {
			if using == nil {
				panic("filament: expected a record sub-navigation callback, not nil")
			}
			r.subNavigation, r.subNavigationUsing = nil, using

			return r
		}
	}
	if err := checkRecordSubNavigation(entries); err != nil {
		panic(err)
	}
	r.subNavigation, r.subNavigationUsing = slices.Clone(entries), nil

	return r
}

// SubNavigationPosition sets where wide screens show the sub-navigation of
// the resource's pages, instead of the panel's position.
func (r *Resource[T]) SubNavigationPosition(position SubNavigationPosition) *Resource[T] {
	r.navigation.subNavigationPosition = position

	return r
}

func (p *Page) requireListRecords() {
	if !p.listRecords {
		panic("filament: list tabs and the resource table require a NewListRecords page")
	}
}

func (r *Resource[T]) singularLabel() string {
	if r.source != nil {
		return cmp.Or(r.modelLabel, str.Singular(strings.NewReplacer("-", " ", "_", " ").Replace(r.source.name)))
	}

	return cmp.Or(r.modelLabel, strings.ReplaceAll(str.Kebab(reflect.TypeFor[T]().Name()), "-", " "))
}

func (r *Resource[T]) titleCaseSingularLabel() string {
	label := r.singularLabel()
	if r.titleCaseModelLabel {
		return str.Title(label)
	}

	return label
}

func (r *Resource[T]) pluralLabel() string {
	return cmp.Or(r.pluralModelLabel, str.Plural(r.singularLabel()))
}

func (r *Resource[T]) titleCasePluralLabel() string {
	if r.titleCaseModelLabel {
		return str.Title(r.pluralLabel())
	}

	return r.pluralLabel()
}

func (p *Page) authorizeResource(ctx context.Context) error {
	if err := p.resource.AuthorizeViewAny(ctx); err != nil {
		return err
	}
	if (p.createRecord || p.editRecord) && auth.ID(ctx) == "" {
		return auth.ErrUnauthenticated
	}
	if (p.viewRecord != nil || p.manageRelated != nil) && auth.ID(ctx) == "" {
		return auth.DenyAsNotFound()
	}
	if p.createRecord {
		return p.resource.AuthorizeCreate(ctx)
	}

	return nil
}

func (r *Resource[T]) routeKeyAttribute(record *T) string {
	if route, ok := any(record).(interface{ RouteKeyName() string }); ok && route.RouteKeyName() != r.key.Column {
		return route.RouteKeyName()
	}

	return ""
}

func (r *Resource[T]) canOpenRecordPage(ctx context.Context, panel *Panel, record *T, routeName, key string, parents map[string]string, rawQuery string) (bool, error) {
	// A scoped list row is sufficient for a primary-key view unless the resource
	// query can change with the destination. Custom route keys may be ambiguous.
	var scopedRecord any
	if len(r.modifiers) == 0 && r.routeKeyAttribute(record) == "" && routeName == resourceRouteName(panel.id, r.slug, "view") {
		scopedRecord = record
	}
	ctx, page, err := bindPageWithRecord(ctx, panel, routeName, key, parents, rawQuery, true, scopedRecord)
	if errors.Is(err, auth.ErrUnauthenticated) {
		return false, nil
	}
	if err != nil || page == nil {
		return false, err
	}
	if page.resource == r && key != "" {
		if page.bindsRecord() {
			bound, err := page.recordContext(ctx).Subject[T]()

			return err == nil && bound != nil && persistenceKey(bound) == persistenceKey(record), err
		}
		if allowed, err := r.CanView(ctx, record); err != nil || !allowed {
			return false, err
		}
		if page.name == "edit" {
			return r.CanEdit(ctx, record)
		}
	}

	return true, nil
}

// A custom record page treats a record the caller can't view as missing.
func (r *Resource[T]) authorizeRecordPage(ctx *Context) error {
	if allowed, err := r.CanView(ctx, ctx.subjectInstance().(*T)); err != nil || !allowed {
		return cmp.Or(err, auth.DenyAsNotFound())
	}

	return nil
}

func (r *Resource[T]) resourcePages() ([]*Page, error) {
	if len(r.pages) == 0 {
		return nil, nil
	}

	plural := r.pluralLabel()
	if r.titleCaseModelLabel {
		plural = str.Title(plural)
	}

	var index *Page
	pages := make([]*Page, 0, len(r.pages))
	for _, name := range slices.Sorted(maps.Keys(r.pages)) {
		declaration := r.pages[name]
		if !apiSegment.MatchString(name) || declaration == nil || !declaration.resourcePage {
			return nil, fmt.Errorf("filament: invalid page %q on resource %q", name, r.slug)
		}
		page := *declaration
		page.name, page.resource = name, r
		page.resourceBreadcrumb = cmp.Or(r.breadcrumb, plural)
		if name == "index" {
			index = &page
		}
		page.protectsEditors = r.protectsEditors
		page.errorNotifications.enabled = cmp.Or(page.errorNotifications.enabled, r.errorNotifications.enabled)
		if len(r.errorNotifications.entries) > 0 {
			page.errorNotifications.entries = maps.Clone(r.errorNotifications.entries)
			maps.Copy(page.errorNotifications.entries, declaration.errorNotifications.entries)
		}
		own := strings.TrimRight(r.slug+"/"+strings.TrimLeft(page.slug, "/"), "/")
		records := strings.Count(own, "{record}")
		if page.recordPage && records == 0 {
			return nil, fmt.Errorf("filament: record page path %q must include {record}", own)
		}
		if !resourcePagePath.MatchString(own) || records > 1 || name == "index" && records != 0 {
			return nil, fmt.Errorf("filament: invalid resource page path %q", own)
		}
		if page.bindsRecord() {
			page.recordTitle = r.recordTitle
		}
		if (page.editRecord || page.viewRecord != nil) && page.managers == nil {
			page.managers = r.relations
		}
		// A nested resource's pages follow each ancestor's slug and record.
		page.slug = routePath(r) + strings.TrimPrefix(own, r.slug)
		page.parentTitle = r.parent != nil && declaration.title == ""

		switch {
		case page.manageRelated != nil:
			if page.manageRelated.ownerType != r.resourceModel() {
				return nil, fmt.Errorf("filament: related records page %q requires a relationship on its resource model", page.slug)
			}
			relationship := page.manageRelated.relationshipTitle()
			page.titleKey = "filament-panels::resources/pages/manage-related-records.title"
			page.titleReplacements = []any{"label", r.titleCaseSingularLabel(), "relationship", relationship}
			page.breadcrumb = cmp.Or(page.breadcrumb, relationship)
		case page.listRecords:
			page.title = cmp.Or(page.title, plural)
			if page.content == nil {
				table, err := r.listPageTable(page.listTabs)
				if err != nil {
					return nil, err
				}
				page.content = NewSchema(table)
			}
		case page.createRecord:
			page.titleKey = "filament-panels::resources/pages/create-record.title"
			page.titleReplacements = []any{"label", r.titleCaseSingularLabel()}
			if page.content == nil {
				form, err := r.GetCreateFormContentComponent()
				if err != nil {
					return nil, err
				}
				page.content = NewSchema(form)
			}
		case page.editRecord:
			page.titleKey = "filament-panels::resources/pages/edit-record.title"
			page.titleReplacements = []any{"label", r.titleCaseSingularLabel()}
			if page.content != nil && page.form != nil {
				return nil, fmt.Errorf("filament: edit page %q can't combine Content with Form", name)
			}
			action, err := r.editPageAction()
			if err != nil {
				return nil, err
			}
			if page.form != nil {
				action.Schema(page.form)
			}
			page.editAction = action
			if page.content == nil {
				page.content = NewSchema(r.editForm(action))
			}
		case page.viewRecord != nil:
			r.configureViewPage(&page)
		default:
			page.title = cmp.Or(page.title, str.Headline(name))
		}

		defaults := r.navigation
		page.subNavigationPosition = cmp.Or(page.subNavigationPosition, defaults.subNavigationPosition)
		// Other pages appear only in their record's sub-navigation, with icons for what they do.
		if name == "index" {
			page.hiddenFromNavigation = r.parent != nil || page.hiddenFromNavigation || defaults.hiddenFromNavigation
			page.navigationLabel = cmp.Or(page.navigationLabel, defaults.navigationLabel, plural)
			page.navigationGroup = cmp.Or(page.navigationGroup, defaults.navigationGroup)
			if page.navigationIcon == "" {
				page.navigationIcon = defaults.navigationIcon
				page.activeNavigationIcon = cmp.Or(page.activeNavigationIcon, defaults.activeNavigationIcon)
			}
			if !page.navigationSortSet {
				page.navigationSort = defaults.navigationSort
			}
		} else if page.navigationIcon == "" {
			switch {
			case page.editRecord:
				page.navigationIcon = "panels::resources.pages.edit-record.navigation-item"
			case page.viewRecord != nil:
				page.navigationIcon = "panels::resources.pages.view-record.navigation-item"
			case page.manageRelated != nil:
				page.navigationIcon = "panels::resources.pages.manage-related-records.navigation-item"
				if related := page.manageRelated.related; related != nil {
					page.navigationIcon = cmp.Or(related.navigationIcon(), page.navigationIcon)
				}
			}
		}
		pages = append(pages, &page)
	}
	for _, page := range pages {
		page.resourceIndex = index
	}
	for _, entry := range r.subNavigation {
		if name, ok := entry.(string); ok && (r.pages[name] == nil || !r.pages[name].recordPage) {
			return nil, fmt.Errorf("filament: record sub-navigation page %q on resource %q must be a record page", name, r.slug)
		}
	}

	return pages, nil
}

func (r *Resource[T]) navigationIcon() string { return r.navigation.navigationIcon }

func (r *Resource[T]) recordSubNavigation(ctx *Context, current *Page) ([]*navigationItem, error) {
	record := ctx.subjectInstance().(*T)
	entries := r.subNavigation
	if r.subNavigationUsing != nil {
		var err error
		entries, err = r.subNavigationUsing(ctx, record)
		if err != nil {
			return nil, err
		}
		if err := checkRecordSubNavigation(entries); err != nil {
			return nil, err
		}
	}

	panel := memoOf(ctx).panel
	items := make([]*navigationItem, 0, len(entries))
	for _, entry := range entries {
		name, ok := entry.(string)
		if !ok {
			item, err := entry.(*NavigationItem).resolvePlaced(ctx)
			if err != nil {
				return nil, err
			}
			if item != nil {
				items = append(items, item)
			}

			continue
		}

		index := slices.IndexFunc(panel.pages, func(page *Page) bool { return page.resource == ResourceReader(r) && page.name == name })
		if index < 0 || !panel.pages[index].bindsRecord() {
			return nil, fmt.Errorf("filament: record sub-navigation page %q on resource %q must be a record page", name, r.slug)
		}
		page := panel.pages[index]
		listed, err := page.registerNavigation.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if !listed {
			continue
		}
		allowed, err := r.CanAccessRecordPage(ctx, name, record)
		if err != nil {
			return nil, err
		}
		if !allowed {
			continue
		}
		url, err := r.URL().Page(name).Record(record).Absolute(false).Build(ctx)
		if err != nil {
			return nil, err
		}
		item, err := page.navigationItem(ctx, url)
		if err != nil {
			return nil, err
		}
		item.pageKey, item.Active = name, name == current.name
		items = append(items, item)
	}

	return items, nil
}

func checkRecordSubNavigation(entries []any) error {
	for _, entry := range entries {
		switch entry := entry.(type) {
		case string:
			continue
		case *NavigationItem:
			if entry != nil {
				continue
			}
		}

		return errors.New("filament: record sub-navigation entries must be page names or *filament.NavigationItem links")
	}

	return nil
}

func (r *Resource[T]) listPageTable(settings listTabs) (*Table, error) {
	if len(settings.tabs) == 0 {
		table := r.GetTable()
		table.defaultsToRecordDialogs = true

		return table, nil
	}
	settings.defaultActiveTab = cmp.Or(settings.defaultActiveTab, settings.tabs[0].key)
	var active *ListTab
	for _, tab := range settings.tabs {
		if r.listDefinition(tab.list) == nil {
			return nil, fmt.Errorf("filament: tab %q names an unknown list %q on resource %q", tab.key, tab.list, r.slug)
		}
		if _, ok := tab.modify.(func(context.Context, *model.Builder[T]) *model.Builder[T]); tab.modify != nil && !ok {
			return nil, fmt.Errorf("filament: query for tab %q must use the resource model for %q", tab.key, r.slug)
		}
		if tab.key == settings.defaultActiveTab {
			active = tab
		}
	}
	if active == nil {
		return nil, fmt.Errorf("filament: unknown default tab %q on resource %q", settings.defaultActiveTab, r.slug)
	}
	table := r.GetTableForList(active.list)
	table.listTabs = settings
	table.defaultsToRecordDialogs = true
	// Only keep page overrides here. The selected list supplies the defaults at read time.
	table.defaults = RecordList{}

	return table, nil
}

func resourceRouteName(panel, slug, name string) string {
	return "filament." + panel + ".resources." + slug + "." + name
}

// recordPageURL links to the record's view page, or else its edit page, when the current user may open it.
func (r *Resource[T]) recordPageURL(ctx context.Context, record *T) (string, error) {
	panel, err := r.URL().targetPanel(ctx)
	if err != nil {
		return "", err
	}
	routeKey, err := resourceRouteKey(record, "")
	if errors.Is(err, errInvalidResourceRouteKey) {
		return "", nil
	}
	if err != nil {
		return "", err
	}
	// Outside its parent's pages, a nested record has no parent to open under.
	if r.parent != nil && !hasCurrentParent(ctx, r) {
		return "", nil
	}
	parents, err := parentRouteKeys(ctx, r)
	if err != nil {
		return "", err
	}
	for _, name := range []string{"view", "edit"} {
		page := r.pages[name]
		if page == nil || !strings.Contains(page.slug, "{record}") {
			continue
		}
		allowed, err := r.canOpenRecordPage(ctx, panel, record, resourceRouteName(panel.id, r.slug, name), routeKey, parents, "")
		if err != nil {
			return "", err
		}
		if allowed {
			return r.URL().Page(name).Record(record).Absolute(false).Build(ctx)
		}
	}

	return "", nil
}
