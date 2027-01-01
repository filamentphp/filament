package filament

import (
	"cmp"
	"context"
	"net/http"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/web"
)

// Page is a page of a panel, served at the panel's path followed by its slug,
// such as /admin/settings.
type Page struct {
	pageNavigation
	listTabs
	relationManagers
	manageRelated           *RelationManager
	authorizeAccess         func(*Context) error
	fixedAccess             *error
	registerNavigation      Prop[bool]
	navigationParentItem    Prop[string]
	navigationBadge         navigationBadge
	slug                    string
	resource                ResourceReader
	resourcePage            bool
	resourceBreadcrumb      string
	resourceIndex           *Page
	name                    string
	listRecords             bool
	manageRecords           bool
	createRecord            bool
	recordPage              bool
	editRecord              bool
	editAction              *Action
	form                    *Schema
	viewRecord              *viewRecord
	recordTitle             func(*Context) (string, error)
	parentTitle             bool
	breadcrumb              string
	breadcrumbs             *Prop[[]Breadcrumb]
	header                  *Schema
	headerActions           *Schema
	footer                  *Schema
	title                   string
	titleKey                string
	titleReplacements       []any
	simple                  bool
	unsavedDataChangesAlert *bool
	isLogin                 bool
	heading                 pageHeading
	subheading              pageHeading
	content                 *Schema
	filters                 pageFilters
	embedded                bool

	errorNotifications errorNotifications
	protectsEditors    bool
	agent              agentRegistration
	agentContext       *AgentContext
}

type pageNavigation struct {
	navigationLabel       string
	navigationIcon        string
	activeNavigationIcon  string
	navigationSort        int
	navigationSortSet     bool
	navigationGroup       string
	hiddenFromNavigation  bool
	subNavigationPosition SubNavigationPosition
}

// NewPage returns a page with this slug. Its title is the slug as a headline,
// such as "Site Settings" for site-settings, until [Page.Title] sets one.
func NewPage(slug string) *Page {
	return &Page{slug: slug, pageNavigation: pageNavigation{navigationSort: -1}, registerNavigation: fixed(true)}
}

// NewSimplePage returns a page without the panel navigation or page header.
// Use [Page.RegisterNavigation] to link to it from other pages.
func NewSimplePage(slug string) *Page {
	page := NewPage(slug)
	page.simple = true

	return page.RegisterNavigation(false)
}

// AuthorizeAccess sets the page's access decision: an error such as
// auth.DenyAsNotFound(), or a func(*Context) error. Return nil to allow,
// an *auth.Denial to deny, or another error to fail the request.
func (p *Page) AuthorizeAccess(authorization any) *Page {
	// Go doesn't permit error (an interface with methods) in a union constraint.
	switch decision := authorization.(type) {
	case func(*Context) error:
		if decision == nil {
			panic("filament: expected a page access callback, not nil")
		}
		p.authorizeAccess, p.fixedAccess = decision, nil
	case error, nil:
		err, _ := authorization.(error)
		p.authorizeAccess, p.fixedAccess = nil, &err
	default:
		panic("filament: AuthorizeAccess takes an error or a func(*filament.Context) error")
	}

	return p
}

// WithoutAuthorizeAccess removes the page's own restriction.
func (p *Page) WithoutAuthorizeAccess() *Page {
	p.authorizeAccess, p.fixedAccess = nil, nil

	return p
}

// AccessAuthorization returns the page's own decision, independently of
// panel, tenant and resource authorization.
func (p *Page) AccessAuthorization(ctx context.Context) error {
	if p.authorizeAccess != nil {
		return p.authorizeAccess(newContext(ctx, nil))
	}
	if p.fixedAccess != nil {
		return *p.fixedAccess
	}

	return nil
}

// CanAccess reports whether the page allows access. Only a failure other
// than a denial returns an error.
func (p *Page) CanAccess(ctx context.Context) (bool, error) {
	return resourceAllowed(p.AccessAuthorization(ctx))
}

// Title sets the title of the page, which is also its heading and navigation
// label unless [Page.Heading] or [Page.NavigationLabel] set them.
func (p *Page) Title(title string) *Page {
	p.title = title

	return p
}

type pageHeading struct {
	text   string
	schema *Schema
}

func headingContent[V fixedSlotContent](value V) pageHeading {
	if text, ok := any(value).(string); ok {
		if strings.TrimSpace(text) == "" {
			return pageHeading{}
		}

		return pageHeading{text: text}
	}

	return pageHeading{schema: fixedSchema(value)}
}

// Heading sets text or a schema above the page. An empty heading restores the title.
func (p *Page) Heading[V fixedSlotContent](heading V) *Page {
	p.heading = headingContent(heading)

	return p
}

// Subheading sets text or a schema below the page's heading.
func (p *Page) Subheading[V fixedSlotContent](subheading V) *Page {
	p.subheading = headingContent(subheading)

	return p
}

// Header replaces the breadcrumbs, heading, subheading and header actions with a schema.
func (p *Page) Header[V fixedSchemaContent](components V) *Page {
	p.header = fixedSchema(components)

	return p
}

type pageHeaderItem interface{ pageHeaderItem() }

func (*Schema) pageHeaderItem() {}

func (*ActionTriggerBase[Self]) pageHeaderItem() {}

// HeaderActions places actions, groups or a single schema beside the heading.
// Use a schema to mix different component types or set their alignment.
func (p *Page) HeaderActions(actions ...pageHeaderItem) *Page {
	components := make([]Component, len(actions))
	for index, action := range actions {
		switch item := action.(type) {
		case ActionGroupItem:
			components[index] = item
		case *Schema:
			if len(actions) != 1 {
				panic("filament: pass a single schema to HeaderActions")
			}
			p.headerActions = item.snapshot()

			return p
		default:
			panic("filament: HeaderActions takes actions or a single schema")
		}
	}
	p.headerActions = &Schema{components: components}

	return p
}

// Footer places a schema after the page content, including on simple pages.
func (p *Page) Footer[V fixedSchemaContent](components V) *Page {
	p.footer = fixedSchema(components)

	return p
}

// NavigationLabel sets the label of the page's item in the panel's
// navigation.
func (p *Page) NavigationLabel(label string) *Page {
	p.navigationLabel = label

	return p
}

// NavigationIcon sets the icon of the page's item in the panel's navigation,
// such as [HeroiconOutlinedHome].
func (p *Page) NavigationIcon(icon string) *Page {
	p.navigationIcon = icon

	return p
}

// ActiveNavigationIcon sets the icon of the page's navigation item while the
// page is open, instead of its [Page.NavigationIcon].
func (p *Page) ActiveNavigationIcon(icon string) *Page {
	p.activeNavigationIcon = icon

	return p
}

// NavigationSort sets the position of the page's item in the panel's
// navigation. Items sort from the lowest number, and pages without one sort
// as -1. Pages with the same number keep their order in [Panel.Pages].
func (p *Page) NavigationSort(sort int) *Page {
	p.navigationSort = sort
	p.navigationSortSet = true

	return p
}

// WithoutNavigationSort restores the resource's sort, or -1 for an ordinary page.
func (p *Page) WithoutNavigationSort() *Page {
	p.navigationSort = -1
	p.navigationSortSet = false

	return p
}

// NavigationGroup puts the page's navigation item in the group with this
// label.
func (p *Page) NavigationGroup(group string) *Page {
	p.navigationGroup = group

	return p
}

// NavigationParentItem nests this page under a key, label or page slug in the same group.
func (p *Page) NavigationParentItem[V navigationText](item V) *Page {
	p.navigationParentItem = NewProp[string](item)

	return p
}

// WithoutNavigationParentItem restores a top-level item.
func (p *Page) WithoutNavigationParentItem() *Page { return p.NavigationParentItem("") }

// NavigationBadge displays text or a count. Blank text hides the badge.
func (p *Page) NavigationBadge[V navigationBadgeValue](badge V) *Page {
	p.navigationBadge.value = badgeText(badge)

	return p
}

// WithoutNavigationBadge removes the badge without changing its color or tooltip.
func (p *Page) WithoutNavigationBadge() *Page { return p.NavigationBadge("") }

// NavigationBadgeColor sets the badge's named color.
func (p *Page) NavigationBadgeColor[V Color | func(*Context) (Color, error)](color V) *Page {
	p.navigationBadge.color = badgeDetail[Color](color)

	return p
}

// WithoutNavigationBadgeColor restores the default badge color.
func (p *Page) WithoutNavigationBadgeColor() *Page { return p.NavigationBadgeColor(Color("")) }

// NavigationBadgeTooltip sets the text explaining the badge.
func (p *Page) NavigationBadgeTooltip[V navigationText](tooltip V) *Page {
	p.navigationBadge.tooltip = badgeDetail[string](tooltip)

	return p
}

// WithoutNavigationBadgeTooltip removes the badge's tooltip.
func (p *Page) WithoutNavigationBadgeTooltip() *Page { return p.NavigationBadgeTooltip("") }

// RegisterNavigation sets whether the page appears in the panel's navigation,
// or for a record page, in its resource's record sub-navigation. A page left
// out with false is still served at its URL.
func (p *Page) RegisterNavigation[V bool | func(*Context) (bool, error)](condition V) *Page {
	p.registerNavigation = NewProp[bool](condition)

	return p
}

// SubNavigationPosition sets where wide screens show this page's
// sub-navigation, instead of its resource's or panel's position.
func (p *Page) SubNavigationPosition(position SubNavigationPosition) *Page {
	p.subNavigationPosition = position

	return p
}

// Content sets the components that make up the page's content.
func (p *Page) Content[V fixedSchemaContent](components V) *Page {
	p.content = fixedSchema(components)

	return p
}

// UnsavedDataChangesAlert sets whether the page's forms ask before navigation
// discards their edits. Create and edit record pages follow the panel's
// [Panel.UnsavedChangesAlerts] until this is called; other pages don't ask.
func (p *Page) UnsavedDataChangesAlert(condition bool) *Page {
	p.unsavedDataChangesAlert = &condition

	return p
}

func (p *Page) hasUnsavedDataChangesAlert(ctx context.Context, panel *Panel) (bool, error) {
	if p.unsavedDataChangesAlert != nil {
		return *p.unsavedDataChangesAlert, nil
	}
	if !p.createRecord && !p.editRecord {
		return false, nil
	}

	return panel.unsavedChangesAlerts.resolve(ctx, nil)
}

func (p *Page) authorize(ctx context.Context) error {
	if p.resource != nil {
		if err := p.authorizeResource(ctx); err != nil {
			return err
		}
	}
	if p.recordPage {
		// The page's own check receives the record, so it runs once the record is bound.
		return nil
	}

	return p.AccessAuthorization(ctx)
}

func (p *Page) displayTitle() string {
	if p.title != "" {
		return p.title
	}

	words := strings.Split(p.slug, "-")
	for index, word := range words {
		if word != "" && 'a' <= word[0] && word[0] <= 'z' {
			words[index] = string(word[0]-'a'+'A') + word[1:]
		}
	}

	return strings.Join(words, " ")
}

func (p *Page) localizedTitle(ctx context.Context) string {
	if p.title != "" {
		return p.title
	}
	if p.titleKey != "" {
		return localization.Get(ctx, p.titleKey, p.titleReplacements...)
	}
	if p.slug == "dashboard" {
		return localization.Get(ctx, "filament-panels::pages/dashboard.title")
	}

	return p.displayTitle()
}

// localizedNavigationLabel defaults a record page's label to what the page does.
func (p *Page) localizedNavigationLabel(ctx context.Context) string {
	switch {
	case p.navigationLabel != "":
		return p.navigationLabel
	case p.manageRelated != nil:
		return p.manageRelated.relationshipTitle()
	case p.editRecord:
		return localization.Get(ctx, "filament-panels::resources/pages/edit-record.navigation_label")
	case p.viewRecord != nil:
		return localization.Get(ctx, "filament-panels::resources/pages/view-record.navigation_label")
	}

	return p.localizedTitle(ctx)
}

func (p *Page) navigationItem(ctx *Context, url string) (*navigationItem, error) {
	parent, err := p.navigationParentItem.Resolve(ctx)
	if err != nil {
		return nil, err
	}

	return &navigationItem{
		page: p, sort: p.navigationSort, group: p.navigationGroup, parent: parent,
		Label: p.localizedNavigationLabel(ctx), URL: url,
	}, nil
}

type pageProps struct {
	Title                   string                `json:"title"`
	Simple                  bool                  `json:"simple,omitzero"`
	UnsavedDataChangesAlert bool                  `json:"unsavedDataChangesAlert,omitzero"`
	Breadcrumbs             []Breadcrumb          `json:"breadcrumbs,omitempty"`
	Heading                 string                `json:"heading"`
	HeadingSchema           []wireNode            `json:"headingSchema,omitempty"`
	HeadingLayout           schemaLayout          `json:"headingLayout,omitzero"`
	Subheading              string                `json:"subheading,omitempty"`
	SubheadingSchema        []wireNode            `json:"subheadingSchema,omitempty"`
	SubheadingLayout        schemaLayout          `json:"subheadingLayout,omitzero"`
	Header                  []wireNode            `json:"header,omitempty"`
	HeaderLayout            schemaLayout          `json:"headerLayout,omitzero"`
	HeaderActions           []wireNode            `json:"headerActions,omitempty"`
	HeaderActionsLayout     schemaLayout          `json:"headerActionsLayout,omitzero"`
	MethodsURL              string                `json:"methodsUrl"`
	Schema                  []wireNode            `json:"schema"`
	SchemaLayout            schemaLayout          `json:"schemaLayout,omitzero"`
	Footer                  []wireNode            `json:"footer,omitempty"`
	FooterLayout            schemaLayout          `json:"footerLayout,omitzero"`
	SubNavigation           []navigationGroup     `json:"subNavigation,omitempty"`
	SubNavigationPosition   SubNavigationPosition `json:"subNavigationPosition,omitempty"`

	Filters            *pageFiltersProps            `json:"filters,omitempty"`
	ErrorNotifications map[string]errorNotification `json:"errorNotifications,omitempty"`
}

func (p *Page) pageSchema() *Schema {
	// Append keyed areas so the content keeps its positions and keys.
	schema := p.content
	add := func(key string, area *Schema) {
		if len(area.children()) == 0 {
			return
		}
		if schema == p.content {
			schema = schema.snapshot()
		}
		schema.components = append(schema.components, NewFlex(area).Key(key))
	}
	if !p.simple {
		if len(p.header.children()) != 0 {
			add("header", p.header)
		} else {
			add("heading", p.heading.schema)
			add("subheading", p.subheading.schema)
			add("headerActions", p.headerActions)
		}
	}
	add("footer", p.footer)

	return schema
}

func (p *Page) bindsRecord() bool { return p.recordPage }

func (p *Page) recordContext(ctx context.Context) *Context {
	here := newContext(ctx, nil)
	here.subject, _ = ctx.Value(pageRecordKey{p}).(*subjectScope)

	return here
}

func (p *Page) tree(ctx context.Context, state *FormState) (*tree, error) {
	resolved, _, err := p.resolveContent(ctx, state)

	return resolved, err
}

func (p *Page) resolveContent(ctx context.Context, state *FormState) (*tree, *Schema, error) {
	var record *Context
	if p.bindsRecord() {
		record = p.recordContext(ctx)
		ctx = record
	}

	mode := resolveMode{live: true, page: true, actionPage: p, viewing: p.viewRecord != nil, protectsEditors: p.protectsEditors, ctx: ctx, state: state}
	page := *p
	if p.viewRecord == nil || !p.viewRecord.useForm {
		if err := page.withRelationManagers(record); err != nil {
			return nil, nil, err
		}
		resolved, err := resolveTree(page.pageSchema(), nil, mode)
		if err != nil || p.viewRecord == nil || len(resolved.fields()) == 0 {
			return resolved, page.content, err
		}
	}

	// A section callback may introduce the first field only after binding the record.
	page.content = p.viewRecord.form(record)
	if err := page.withRelationManagers(record); err != nil {
		return nil, nil, err
	}
	resolved, err := resolveTree(page.pageSchema(), nil, mode)

	return resolved, page.content, err
}

func (p *Page) props(ctx context.Context, url string) (pageProps, error) {
	title := p.localizedTitle(ctx)
	var recordTitle string
	if p.bindsRecord() {
		here := p.recordContext(ctx)
		ctx = here
		// View and custom record pages also show the record title in their breadcrumbs.
		if p.recordTitle != nil && (p.title == "" || !p.editRecord) {
			label, err := p.recordTitle(here)
			if err != nil {
				return pageProps{}, err
			}
			recordTitle = label
			if p.title == "" {
				replacements := []any{"label", label}
				if p.manageRelated != nil {
					replacements = append(replacements, "relationship", p.manageRelated.relationshipTitle())
				}
				title = localization.Get(ctx, p.titleKey, replacements...)
			}
		}
	}

	var filters *pageFiltersProps
	if !p.simple {
		var err error
		if filters, err = p.filtersProps(newContext(ctx, nil)); err != nil {
			return pageProps{}, err
		}
	}
	reads := pageStateOf(ctx)
	reads.takeUnclaimed()
	state := NewFormState(nil)
	resolved, content, err := p.resolveContent(ctx, state)
	if err != nil {
		return pageProps{}, err
	}
	schema, err := resolved.renderRoots(ctx, state)
	if err != nil {
		return pageProps{}, err
	}
	if len(reads.takeUnclaimed()) > 0 {
		return pageProps{}, errUnclaimedPageState
	}
	layout, err := content.wireLayout(at(ctx, where{tree: resolved}, state))
	if err != nil {
		return pageProps{}, err
	}
	count := len(content.children())

	props := pageProps{
		Title:        title,
		Simple:       p.simple,
		Heading:      cmp.Or(p.heading.text, title),
		Subheading:   p.subheading.text,
		MethodsURL:   url,
		Schema:       schema[:count],
		SchemaLayout: layout,
		Filters:      filters,
	}
	for _, area := range schema[count:] {
		switch area.Key {
		case "heading":
			props.HeadingSchema, props.HeadingLayout = area.Schema, area.SchemaLayout
		case "subheading":
			props.SubheadingSchema, props.SubheadingLayout = area.Schema, area.SchemaLayout
		case "header":
			props.Header, props.HeaderLayout = area.Schema, area.SchemaLayout
		case "headerActions":
			props.HeaderActions, props.HeaderActionsLayout = area.Schema, area.SchemaLayout
		case "footer":
			props.Footer, props.FooterLayout = area.Schema, area.SchemaLayout
		}
	}
	if !p.simple && len(p.header.children()) == 0 {
		props.Breadcrumbs, err = p.resolveBreadcrumbs(ctx, title, recordTitle)
		if err != nil {
			return pageProps{}, err
		}
	}
	if p.parentTitle {
		props.Title, err = parentTitle(ctx, p.resource, title)
		if err != nil {
			return pageProps{}, err
		}
	}
	if !p.simple && p.bindsRecord() && p.resource != nil {
		props.SubNavigation, props.SubNavigationPosition, err = memoOf(ctx).panel.subNavigation(p.recordContext(ctx), p)
		if err != nil {
			return pageProps{}, err
		}
	}

	return props, nil
}

func (p *Page) submitForm(ctx context.Context, key string, input map[string]any) error {
	state := NewFormState(nil)
	resolved, err := p.tree(ctx, state)
	if err != nil {
		return err
	}

	index := resolved.indexOf(key)
	if index < 0 {
		return web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	form := resolved.entries[index].form()
	if form == nil || !form.submitDirectly {
		return web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	usable, _, err := resolved.usable(ctx, index, state, true)
	if err != nil {
		return err
	}
	if !usable {
		return web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.not_found"))
	}
	if p.isLogin && !form.throttlesSubmission {
		r := memoOf(ctx).request
		email, _ := input["email"].(string)
		if err := throttleAccount(r, "filament.auth.login|"+r.IPNetwork()+"|"+strings.ToLower(email), 6); err != nil {
			return err
		}
	}

	return form.submitOnce(ctx, key, input)
}

// methodResponse is what a component's method sends back, as
// `MethodResponse` in `ui/core/contract.ts` types it.
type methodResponse struct {
	SavedWithoutReload bool                       `json:"savedWithoutReload,omitzero"`
	Notifications      []popup                    `json:"notifications,omitempty"`
	Outcome            string                     `json:"outcome,omitempty"`
	RequestID          string                     `json:"requestId,omitempty"`
	Message            string                     `json:"message,omitempty"`
	ActionSuccess      *actionSuccess             `json:"actionSuccess,omitempty"`
	Replacement        *actionReplacement         `json:"replacement,omitempty"`
	Feedback           map[string]any             `json:"feedback,omitempty"`
	Surfaces           map[string]modalDefinition `json:"surfaces,omitempty"`
	Completion         *completion                `json:"completion,omitempty"`
	Result             any                        `json:"result"`
	State              map[string]any             `json:"state,omitzero"`
	ValidatedPaths     []string                   `json:"validatedPaths,omitzero"`
	SavedPaths         []string                   `json:"savedPaths,omitzero"`
	EditBaseline       string                     `json:"editBaseline,omitempty"`
	*submissionErrors
	Conflict      *editConflict       `json:"conflict,omitempty"`
	Submitted     *submittedForm      `json:"submitted,omitempty"`
	Schema        []wireNode          `json:"schema,omitzero"`
	SchemaLayout  **schemaLayout      `json:"schemaLayout,omitzero"`
	GridPlacement **wireGridPlacement `json:"gridPlacement,omitzero"`
	Nodes         map[string]wireNode `json:"nodes,omitempty"`
}

type submissionErrors struct {
	Errors     map[string]any `json:"errors,omitzero"`
	FormErrors []string       `json:"formErrors,omitempty"`
}

func (r *methodResponse) setResult(result any, method string) {
	switch value := result.(type) {
	case actionResult:
		r.Result, r.Replacement = value.result, value.replacement
	case actionOutcome:
		r.RequestID = value.requestID
		r.Outcome, r.Message, r.submissionErrors = value.outcome, value.message, value.errors
	case *submissionErrors:
		r.submissionErrors = value
		// Parent errors belong to the owner, but the interruption belongs to the editor.
		if method == "applySurface" {
			r.Result = &methodResponse{Outcome: "halt"}
		} else {
			r.Outcome = "halt"
		}
	default:
		r.Result = result
	}
}

// submittedForm is a form after a submit succeeded: its values and
// components as they load again.
type submittedForm struct {
	State        map[string]any        `json:"state"`
	Schema       []wireNode            `json:"schema"`
	EditBaseline string                `json:"editBaseline,omitempty"`
	Realtime     *realtimeSubscription `json:"realtime,omitempty"`
}

// requestTarget selects the page component or the one form whose state may
// resolve the requested child. Never probe another form's dynamic schema.
func (t *tree) requestTarget(component, form string) int {
	index := t.requestOwner(component, form)
	if index >= 0 {
		if target := t.entries[index].form(); target != nil && target.submitDirectly {
			return -1
		}
	}

	return index
}

func (t *tree) requestOwner(component, form string) int {
	index := t.indexOf(component)
	if form != "" {
		index = t.indexOf(form)
		if index < 0 || t.entries[index].form() == nil || component != form && !strings.HasPrefix(component, form+".") {
			return -1
		}
	} else if index < 0 {
		for {
			separator := strings.LastIndexByte(component, '.')
			if separator < 0 {
				return -1
			}
			component = component[:separator]
			index = t.indexOf(component)
			if index >= 0 && t.entries[index].form() != nil {
				break
			}
		}
	}

	return index
}

// call runs a component's method for request and returns the response. A
// component in a form runs with the values the browser sent for it, as
// [formSettings.call] describes. Outside a form, it has no values, and only returns
// its Result. ok is false when the page has no such component or method, or
// the component is hidden.
func (p *Page) call(ctx context.Context, request *methodRequest) (response methodResponse, ok bool, err error) {
	if p.embedded {
		switch request.Method {
		case "action", "filament:notificationAction", "prepareSurface", "readSurface", "surface", "applySurface":
			return response, true, web.Errorf(http.StatusForbidden, "%s", localization.Get(ctx, "filament::errors.http.403"))
		}
	}
	if request.Component == "filament:pageFilters" {
		return p.callFilters(ctx, request)
	}
	resolved, err := p.tree(ctx, NewFormState(nil))
	if err != nil {
		return response, true, err
	}

	if request.Method == "filament:presence" {
		return resolved.callPresence(ctx, request)
	}
	if request.Method == "filament:authorizeRealtime" || request.Method == "filament:refreshSubject" {
		return resolved.callRealtime(ctx, request)
	}
	if request.Method == "filament:notificationAction" {
		return resolved.callNotificationAction(ctx, request)
	}

	return resolved.dispatch(ctx, request, nil)
}

// feedbackProps are the action props a notification button receives after
// running the action from another page.
var feedbackProps = []string{"successNotification", "successNotificationTitle", "successRedirectUrl", "failureNotification", "failureNotificationTitle", "failureRedirectUrl"}

// callNotificationAction runs the action a notification button names, as its
// own button on this page would. The button only names the action, so the
// page decides who may run it now.
func (t *tree) callNotificationAction(ctx context.Context, request *methodRequest) (response methodResponse, ok bool, err error) {
	index := t.findAction(request.Component)
	if index < 0 || request.Form != nil && *request.Form != "" {
		return response, false, nil
	}
	if slices.ContainsFunc(t.ancestors(index), func(ancestor int) bool { return t.entries[ancestor].form() != nil }) {
		return response, false, nil
	}
	action, _ := t.entries[index].component.(interface{ opensModal() bool })
	if _, runs := t.entries[index].method("action"); !runs || action == nil || action.opensModal() {
		return response, false, nil
	}
	state := NewFormState(nil)
	if hidden, _, _, err := t.hiddenDisabled(ctx, index, state); err != nil || hidden {
		return response, err != nil, err
	}

	node, err := t.render(ctx, index, state, nil)
	if err != nil {
		return response, true, err
	}
	props, _ := node.Props.(map[string]any)
	feedback := map[string]any{}
	for _, name := range feedbackProps {
		if value := props[name]; value != nil {
			feedback[name] = value
		}
	}

	request.Component, request.Method = t.entries[index].key, "action"
	request.Arguments, request.State, request.Updated, request.Old, request.Table = map[string]any{}, map[string]any{}, nil, map[string]any{}, nil
	response, ok, err = t.dispatch(ctx, request, nil)
	if ok && err == nil && len(feedback) > 0 {
		response.Feedback = feedback
	}

	return response, ok, err
}

// findAction returns the only action with this full key or, failing that,
// this local key, or -1.
func (t *tree) findAction(name string) int {
	if index := t.indexOf(name); index >= 0 {
		if _, isAction := t.entries[index].component.(actionComponent); isAction {
			return index
		}

		return -1
	}
	found := -1
	for index, entry := range t.entries {
		if action, isAction := entry.component.(actionComponent); isAction && action.componentBase().key == name {
			if found >= 0 {
				return -1
			}
			found = index
		}
	}

	return found
}

func (t *tree) dispatch(ctx context.Context, request *methodRequest, surface *surfaceCall) (response methodResponse, ok bool, err error) {
	memoOf(ctx).method = request

	form := ""
	if request.Form != nil {
		form = *request.Form
		// A removed page target must not move a read into a same-prefix form.
		if (request.Method == "filament:refresh" || request.Method == "filament:load") && form == "" {
			if surface != nil && surface.applying {
				return response, true, errForbiddenSurface(ctx)
			}
			if request.Method == "filament:load" {
				return t.load(ctx, request.Component, request.Arguments, NewFormState(nil))
			}

			return t.callPolling(ctx, request, NewFormState(nil))
		}
	}

	index := t.requestOwner(request.Component, form)
	if index < 0 && form == "" && request.Table != nil {
		if err := t.appendRecordActions(ctx, request, NewFormState(nil)); err != nil {
			return response, true, err
		}
		index = t.indexOf(request.Component)
	}
	if index < 0 {
		if _, batch := request.Arguments["components"]; batch && request.Method == "filament:refresh" && form == "" && (surface == nil || !surface.applying) {
			return t.callPolling(ctx, request, NewFormState(nil))
		}
		// Entries inside display items resolve with their rows.
		if request.Method == "filament:load" && form == "" && (surface == nil || !surface.applying) {
			return t.load(ctx, request.Component, request.Arguments, NewFormState(nil))
		}

		return response, false, nil
	}

	entry := &t.entries[index]
	if form := entry.form(); form != nil {
		if form.submitDirectly {
			return response, false, nil
		}

		// A disabled form can't submit: its handler would receive no fields.
		own := request.Method == submit || request.Method == afterStateUpdated
		usable, disabled, err := t.usable(ctx, index, NewFormState(nil), own && request.Component == entry.key)
		if !usable {
			return response, err != nil, err
		}

		if surface != nil {
			applying := request.Component == entry.key && request.Method == submit && entry.key == surface.modal.applyForm
			if applying != surface.applying {
				return response, true, errForbiddenSurface(ctx)
			}
			if entry.fromDynamicSchema {
				memoOf(ctx).dynamicSurfaceSchema = true
			}
		}

		return form.call(at(ctx, where{disabled: disabled, locked: disabled}, nil), entry.key, request, surface)
	}

	if surface != nil && surface.applying {
		return response, true, errForbiddenSurface(ctx)
	}
	if request.Method == "filament:load" {
		return t.load(ctx, request.Component, request.Arguments, NewFormState(nil))
	}
	if request.Method == "filament:refresh" {
		return t.callPolling(ctx, request, NewFormState(nil))
	}

	method, ok := entry.method(request.Method)
	if !ok {
		return response, false, nil
	}

	if usable, _, err := t.usable(ctx, index, NewFormState(nil), method.writes || method.isolated); !usable {
		if action, ok := entry.component.(actionComponent); err == nil && ok && request.Method == "action" && method.writes && action.pageSubject() != nil && (entry.subject == nil || entry.subject.instance == nil) {
			return methodResponse{Outcome: "failure", Message: localization.Get(ctx, "filament-actions::action.errors.record_unavailable")}, true, nil
		}

		return response, err != nil, err
	}
	if (request.readOnly || entry.readOnlyRelation) && (method.writes || method.isolated) {
		return response, true, errForbiddenSurface(ctx)
	}

	called := t.contextFor(ctx, index, NewFormState(nil))
	if method.writes {
		called = called.writing()
	}
	result, err := method.call(called, request.Arguments)
	response.setResult(result, request.Method)
	if nested, _ := response.Result.(*methodResponse); err == nil && response.Outcome == "" && (nested == nil || nested.Submitted != nil) {
		called.publishSubjects()
	}

	return response, true, err
}
