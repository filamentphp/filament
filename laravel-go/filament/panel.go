package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"runtime"
	"runtime/debug"
	"slices"
	"strconv"
	"strings"
	"sync"
	"weak"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/inertia"
	"go.laravel.com/routing"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
)

// defaultTheme is the theme of panels that don't set their own, which the Vite
// plugin adds to the app's build.
const defaultTheme = "node_modules/@filament-hq/ui/core/theme.css"

// pageComponent is the frontend component that renders every panel page.
const pageComponent = "node_modules/@filament-hq/ui/react/pages/page.tsx"

// Panel is a set of pages under one path, such as /admin. Install each panel
// with laravel.Options.Packages.
type Panel struct {
	actionRegistry
	id                       string
	path                     string
	brandName                string
	readOnlyViewRelations    Prop[bool]
	notifications            notificationSettings
	errorNotifications       errorNotifications
	databaseNotifications    Prop[bool]
	broadcasting             Prop[bool]
	globalSearch             panelGlobalSearch
	agent                    *Agent
	participantChecks        map[participantAudience]*participantAuthorization
	viteTheme                string
	middlewareGroup          *web.Stack
	middleware               []web.Middleware
	apiMiddleware            []web.Middleware
	hasOpenAPI               bool
	modifyOpenAPI            func(context.Context, map[string]any) (map[string]any, error)
	auth                     panelAuthentication
	multiFactor              multiFactorSettings
	tenancy                  panelTenancy
	login                    bool
	profile                  bool
	simpleProfilePage        bool
	profilePage              func(*ProfilePage)
	profileAction            func(*Action)
	profileActionPage        *Page
	emailChangeVerification  *Prop[bool]
	emailChangePrefix        string
	emailChangeSlug          string
	registration             bool
	passwordReset            bool
	verification             bool
	emailVerifier            any
	requiresVerification     *bool
	revealablePasswords      Prop[bool]
	loginPage                func(*LoginPage)
	logoutAction             func(*Action)
	actions                  *Schema
	logoutOnly               *Schema
	registrationPage         func(*RegistrationPage)
	requestPasswordResetPage func(*RequestPasswordResetPage)
	resetPasswordPage        func(*ResetPasswordPage)
	emailVerificationPage    func(*EmailVerificationPage)
	panelPages               []*Page
	plugins                  []*panelPlugin
	registeringPlugin        *panelPlugin
	pages                    []*Page
	embeddableSchemas        []*Schema
	orderedResources         []ResourceReader
	resources                map[string]ResourceReader
	apis                     []resourceAPI
	toolAPIs                 map[string]API
	dataSources              []resourceDataSource

	groups                           []*NavigationGroup
	navigationItems                  []*NavigationItem
	realtimeNavigationBadges         []string
	topNavigation                    Prop[bool]
	sidebarCollapsibleOnDesktop      Prop[bool]
	sidebarFullyCollapsibleOnDesktop Prop[bool]
	collapsibleNavigationGroups      Prop[bool]
	unsavedChangesAlerts             Prop[bool]
	subNavigationPosition            Prop[SubNavigationPosition]
}

// NewPanel returns a panel served at /{id}, with the app's name as its brand
// name and one empty "Dashboard" page.
func NewPanel(id string) *Panel {
	return &Panel{
		id:                          id,
		path:                        normalizePath(id),
		panelPages:                  []*Page{NewPage("dashboard")},
		readOnlyViewRelations:       fixed(true),
		broadcasting:                fixed(true),
		simpleProfilePage:           true,
		emailChangeVerification:     new(fixed(false)),
		emailChangePrefix:           "email-change-verification",
		emailChangeSlug:             "verify",
		multiFactor:                 multiFactorSettings{prefix: "multi-factor-authentication", setupSlug: "set-up"},
		revealablePasswords:         fixed(true),
		collapsibleNavigationGroups: fixed(true),
		globalSearch:                panelGlobalSearch{enabled: true, debounce: fixed(defaultGlobalSearchDebounce)},
	}
}

// Path serves the panel at another path, such as / or /app. A missing
// leading / is added and a trailing one removed.
func (p *Panel) Path(path string) *Panel {
	p.path = normalizePath(path)

	return p
}

// normalizePath returns path with a leading / and without a trailing one, or
// / for the root.
func normalizePath(path string) string {
	return "/" + strings.Trim(path, "/")
}

// BrandName sets the name shown at the top of the panel, instead of the app's
// name from config.App.Name.
func (p *Panel) BrandName(brandName string) *Panel {
	p.brandName = brandName

	return p
}

// NotificationDuration sets the default popup duration in milliseconds.
func (p *Panel) NotificationDuration(milliseconds int) *Panel {
	p.notifications.Duration = &milliseconds
	return p
}

// NotificationsAlignment sets the horizontal position of popup notifications.
func (p *Panel) NotificationsAlignment(alignment Alignment) *Panel {
	p.notifications.Alignment = alignment
	return p
}

// NotificationsVerticalAlignment sets the vertical position of popup notifications.
func (p *Panel) NotificationsVerticalAlignment(alignment VerticalAlignment) *Panel {
	p.notifications.VerticalAlignment = alignment
	return p
}

// ViteTheme loads this CSS file, a Vite input of the app, on the panel's
// pages instead of Filament's default theme. It usually imports
// @filament-hq/ui/theme.css and overrides parts of it.
func (p *Panel) ViteTheme(path string) *Panel {
	p.viteTheme = path

	return p
}

// MiddlewareGroup replaces the inherited web middleware on this panel's routes.
// The group must provide cookies, sessions, request-forgery protection and Inertia
// integration. Global middleware and additions from Middleware still run.
// Each call replaces the previous group.
func (p *Panel) MiddlewareGroup(middleware web.Stack) *Panel {
	group := slices.Clone(middleware)
	p.middlewareGroup = &group

	return p
}

// Middleware appends middleware to every route of the panel, after its base
// middleware group, such as auth.Authenticate{} to let only logged-in users in.
func (p *Panel) Middleware(middleware ...web.Middleware) *Panel {
	p.middleware = append(p.middleware, middleware...)

	return p
}

// APIMiddleware appends middleware such as auth.Via to this panel's stateless
// resource routes, before the middleware shared with panel pages.
func (p *Panel) APIMiddleware(middleware ...web.Middleware) *Panel {
	p.apiMiddleware = append(p.apiMiddleware, middleware...)

	return p
}

// OpenAPI registers the caller's OpenAPI document alongside the resource API.
func (p *Panel) OpenAPI(enabled bool) *Panel {
	p.hasOpenAPI = enabled

	return p
}

// ModifyOpenAPIUsing replaces the callback that customizes each caller's
// document before it is served.
func (p *Panel) ModifyOpenAPIUsing(modify func(ctx context.Context, document map[string]any) (map[string]any, error)) *Panel {
	if modify == nil {
		panic("filament: use WithoutModifyOpenAPIUsing to remove the OpenAPI callback")
	}
	p.modifyOpenAPI = modify

	return p
}

// WithoutModifyOpenAPIUsing restores the generated document unchanged.
func (p *Panel) WithoutModifyOpenAPIUsing() *Panel {
	p.modifyOpenAPI = nil

	return p
}

// TopNavigation displays navigation in the topbar instead of the sidebar on desktop.
func (p *Panel) TopNavigation[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.topNavigation = NewProp[bool](condition)

	return p
}

// SubNavigationPosition sets where wide screens show the sub-navigation of
// the panel's pages, unless a resource or page sets its own. It is
// [SubNavigationPositionStart] by default.
func (p *Panel) SubNavigationPosition[V SubNavigationPosition | func(*Context) (SubNavigationPosition, error)](position V) *Panel {
	p.subNavigationPosition = NewProp[SubNavigationPosition](position)

	return p
}

// UnsavedChangesAlerts asks before navigation discards unsaved edits on
// create and edit pages, and in modals that don't set
// UnsavedChangesAlert themselves.
func (p *Panel) UnsavedChangesAlerts[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.unsavedChangesAlerts = NewProp[bool](condition)

	return p
}

// SidebarCollapsibleOnDesktop lets users collapse the desktop sidebar to icons.
func (p *Panel) SidebarCollapsibleOnDesktop[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.sidebarCollapsibleOnDesktop = NewProp[bool](condition)

	return p
}

// SidebarFullyCollapsibleOnDesktop lets users hide the entire desktop sidebar.
func (p *Panel) SidebarFullyCollapsibleOnDesktop[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.sidebarFullyCollapsibleOnDesktop = NewProp[bool](condition)

	return p
}

// CollapsibleNavigationGroups sets whether users can collapse sidebar groups by default.
func (p *Panel) CollapsibleNavigationGroups[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.collapsibleNavigationGroups = NewProp[bool](condition)

	return p
}

// NavigationGroups registers groups of the panel's navigation, after those
// of earlier calls. Registered groups follow the ungrouped pages in this
// order, with their labels and icons, and other groups follow them in the
// order of their first page.
func (p *Panel) NavigationGroups(groups ...*NavigationGroup) *Panel {
	p.groups = append(p.groups, groups...)

	return p
}

// NavigationItems adds custom links and parents alongside page items.
// Custom items come first when their sort matches a page's.
func (p *Panel) NavigationItems(items ...*NavigationItem) *Panel {
	p.navigationItems = append(p.navigationItems, items...)

	return p
}

// Pages replaces the panel's pages. They appear in the navigation in this
// order unless [Page.NavigationSort] changes it, and the panel's own path
// redirects to the first accessible page. Inside a [Plugin]'s Register, it replaces that
// plugin's pages instead, which follow the panel's own.
func (p *Panel) Pages(pages ...*Page) *Panel {
	if p.registeringPlugin != nil {
		p.registeringPlugin.pages = slices.Clone(pages)
	} else {
		p.panelPages = slices.Clone(pages)
	}

	return p
}

// Resources registers resources and captures their API settings for this panel.
// Two resources in the same panel must not share a slug.
func (p *Panel) Resources(resources ...ResourceReader) *Panel {
	if p.resources == nil {
		p.resources = make(map[string]ResourceReader, len(resources))
	}
	for _, resource := range resources {
		slug := resource.resourceSlug()
		if p.resources[slug] != nil {
			panic(fmt.Sprintf("filament: panel %q has more than one resource with slug %q", p.id, slug))
		}
		resource.registerPanel(p)
		p.resources[slug] = resource
		p.orderedResources = append(p.orderedResources, resource)
		api := resource.resourceAPI()
		if api.enabled {
			p.apis = append(p.apis, resourceAPI{resource: resource, API: api, panel: p, actions: resource.apiActions(), writes: api.writeRoutes(resource)})
		}
		// Agent resource tools use the API settings without needing its routes.
		if p.toolAPIs == nil {
			p.toolAPIs = map[string]API{}
		}
		p.toolAPIs[slug] = api
		if source := resource.resourceDataSource(); source.enabled {
			p.dataSources = append(p.dataSources, resourceDataSource{resource, source})
		}
	}

	return p
}

// Resource looks up a resource by its slug in this panel only.
func (p *Panel) Resource(slug string) (ResourceReader, error) {
	resource := p.resources[slug]
	if resource == nil {
		return nil, fmt.Errorf("filament: panel %q has no resource with slug %q", p.id, slug)
	}

	return resource, nil
}

// Register installs the panel's routes in an application. It fails when the
// panel can't work as configured, such as with a select that searches the
// server without forms.Select.GetOptionLabelsUsing, two pages with the same
// slug or another panel with the same ID, so the app fails when it starts instead of on a request. The error
// lists every problem.
func (p *Panel) Register(app *laravel.Registrar) error {
	if err := RegisterTranslations(app); err != nil {
		return err
	}
	if !panelIDs.claim(app, p.id) {
		return location{"panel", p.id}.problem("another panel has the same ID")
	}
	if err := p.bootTenancy(); err != nil {
		return err
	}
	if err := p.bootTenantMenu(); err != nil {
		return err
	}
	// Laravel may register the same package in more than one application.
	p.pages = slices.Clip(p.panelPages)
	for _, plugin := range p.plugins {
		p.pages = append(p.pages, plugin.pages...)
	}
	var recordPages []*Page
	for _, resource := range p.orderedResources {
		if err := resource.checkParent(p); err != nil {
			return location{"panel", p.id}.and("resource", resource.resourceSlug()).problem(strings.TrimPrefix(err.Error(), "filament: "))
		}
		if record, field, err := resource.listOwner(p); err == nil {
			laravel.Builder[subjects.Lists](app).Register(record, field)
		}
		pages, err := resource.resourcePages()
		if err != nil {
			return err
		}
		for _, page := range pages {
			if strings.Contains(page.slug, "{record}") {
				recordPages = append(recordPages, page)
			} else {
				p.pages = append(p.pages, page)
			}
		}
	}
	// Pages without a record come first, so a literal segment, such as a
	// nested create page's, wins over a record key wherever Filament matches
	// a URL to a page.
	p.pages = append(p.pages, recordPages...)
	for _, slug := range p.realtimeNavigationBadges {
		if p.resources[slug] == nil {
			return location{"panel", p.id}.problem(fmt.Sprintf("RealtimeNavigationBadges names no resource with slug %q", slug))
		}
		if p.resources[slug].sourceBacked() {
			return location{"panel", p.id}.problem(fmt.Sprintf("RealtimeNavigationBadges needs a model-backed resource, not data source %q; poll the page instead", slug))
		}
	}
	if err := p.registerParticipantChecks(); err != nil {
		return err
	}

	var screens []authScreen
	var registerAuthRoutes func(*routing.Router, map[*Page]int64)
	if p.profile && p.auth == nil {
		return location{"panel", p.id}.problem("Profile requires an explicit CanAccessPanel decision")
	}
	if p.verification && p.auth == nil {
		return location{"panel", p.id}.problem("EmailVerification requires an explicit CanAccessPanel decision")
	}
	if p.multiFactor.required && (!p.HasMultiFactorAuthentication() || p.multiFactor.withoutSetup) {
		return location{"panel", p.id}.problem("required multi-factor authentication needs a provider and a setup page")
	}
	if p.HasMultiFactorAuthentication() && p.auth == nil {
		return location{"panel", p.id}.problem("MultiFactorAuthentication requires an explicit CanAccessPanel decision")
	}
	if p.auth != nil {
		if err := p.auth.registerMultiFactor(app); err != nil {
			return err
		}
	}
	if p.login || p.profile || p.verification || p.HasMultiFactorAuthentication() {
		screens, registerAuthRoutes = p.auth.authScreens(cmp.Or(p.brandName, app.Config().App.Name))
	}
	var profileScreen authScreen
	var actions []Component
	for _, screen := range screens {
		if screen.name == "profile" {
			profileScreen = screen
			p.profileActionPage = screen.page
			profile := NewAction("profile").Label(func(ctx *Context) (string, error) { return screen.page.localizedTitle(ctx), nil }).Color(ColorGray).URL(p.ProfileURL())
			if p.profileAction != nil {
				p.profileAction(profile)
			}
			if !isPanelURLAction(profile) {
				return location{"panel", p.id}.problem("ProfileAction must be a URL action without a modal or other surfaces")
			}
			actions = append(actions, profile)
		}
	}
	if p.login {
		logout := NewAction("logout").Label(translated("filament-panels::layout.actions.logout.label")).Color(ColorGray).URL(p.authURL("logout")).PostToURL(true)
		if p.logoutAction != nil {
			p.logoutAction(logout)
		}
		if !isPanelURLAction(logout) {
			return location{"panel", p.id}.problem("LogoutAction must be a URL action without a modal or other surfaces")
		}
		p.logoutOnly = NewSchema(logout)
		actions = append(actions, logout)
	}
	if len(actions) > 0 {
		p.actions = NewSchema(actions...)
	}
	uploadLimits, err := p.check(app.Config().Filesystems, screens)
	if err != nil {
		return err
	}
	if err := p.checkSchemas(); err != nil {
		return err
	}

	inspected := laravel.Builder[inspectedPanels](app)
	if inspected.panels == nil {
		inspected.panels = map[string]*Panel{}
		inspected.routes = map[*Panel]*inspectedRoutes{}
		app.Commands(&inspectCommand{})
		app.Jobs(processFile{}, runAgentTask{})
		app.Listeners(laravel.ListenAtDispatch(observeRelatedInsert))
	}
	routes := &inspectedRoutes{byName: map[string]*routing.Route{}}
	inspected.panels[p.id], inspected.routes[p] = p, routes

	app.ViewFuncs(viteFuncs)
	app.Middleware(func(stack *laravel.Middleware) {
		stack.Global.Prepend(p.decodeUploadState(uploadLimits))
		if p.middlewareGroup == nil {
			stack.Web.Prepend(web.MiddlewareFunc(p.limitFormBody))
		}
	})

	registerPages := func(route *routing.Router) {
		if p.auth != nil {
			route = route.Middleware(p.auth.protect(""))
			if profileScreen.page != nil {
				p.auth.registerProfileRoutes(route, profileScreen, uploadLimits[profileScreen.page])
			}
		}
		if len(p.pages) == 0 && len(p.navigationItems) == 0 && !p.HasTenantRegistration() && !p.HasTenantProfile() {
			route, path := p.tenantGroup(route, p.path)
			p.schemaRoutes(route, path, routes)
			p.dataRoutes(route, path, routes)

			return
		}
		name := "filament." + p.id
		assets := p.assets()
		if screen := p.tenancy.registration; screen != nil {
			p.registerTenantScreen(route, p.path, name+".tenant.registration", screen, uploadLimits[screen.page])
		}
		route, path := p.tenantRoutes(route, p.redirectToFirstPage)
		p.schemaRoutes(route, path, routes)
		p.dataRoutes(route, path, routes)
		if p.auth != nil {
			route.Get(strings.TrimSuffix(path, "/")+"/filament-files/download", p.downloadFile).Name(name + ".files.download")
		}
		if screen := p.tenancy.profile; screen != nil {
			p.registerTenantScreen(route, path, name+".tenant.profile", screen, uploadLimits[screen.page])
		}

		for _, page := range p.pages {
			url := pageURL(path, page)
			pageName := p.pageRouteName(page)
			pageRoute := p.pageRoutes(route, page)

			// Inertia renders the root view with the request this middleware
			// passes on, so filamentVite reads the panel's assets from it.
			pageRoute.Middleware(assets).Get(url, func(r *web.Request) *web.Response {
				return p.renderPage(r, page, pageView{url: methodsURL(r, tenantSignature(r)), current: page, actions: p.actions})
			}).Name(pageName)

			// A method request holds a form's state, which needs far less
			// than the app's default body limit, and decoding a body costs
			// several times its size. The route's limit applies before any
			// middleware reads the body, such as to find a CSRF token.
			pageRoute.Post(url, p.callMethod(page, nil)).Name(pageName + ".methods").Limits(web.Limits{
				Body: maxEditBody, Uploads: uploadLimits[page], Files: 1,
			})
		}
	}

	var accountRoutes *routing.Router
	register := func(route *routing.Router, _ *config.Config) {
		if p.middlewareGroup != nil {
			route = route.Middleware(web.MiddlewareFunc(p.limitFormBody)).Middleware((*p.middlewareGroup)...)
		}
		accountRoutes = route.Middleware(web.MiddlewareFunc(p.identifyPanel)).Middleware(p.middleware...)
		if registerAuthRoutes == nil {
			registerPages(accountRoutes)
		}
	}
	if p.middlewareGroup == nil {
		app.Web(register)
	} else {
		app.Bare(register)
	}
	if p.hasAPIRoutes() {
		app.API(func(route *routing.Router, _ *config.Config) { p.registerAPIRoutes(route, routes) })
	}
	if registerAuthRoutes != nil {
		// Laravel registers application web routes after package web routes.
		// Wait for their mail route names, retaining this panel's web stack.
		app.Bare(func(*routing.Router, *config.Config) {
			registerAuthRoutes(accountRoutes, uploadLimits)
			registerPages(accountRoutes)
		})
	}

	return nil
}

func (p *Panel) pageRoutes(route *routing.Router, page *Page) *routing.Router {
	if page.resource == nil && page.authorizeAccess == nil && page.fixedAccess == nil {
		return route
	}

	return route.Middleware(web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		r, err := p.authorizePage(r, page, nil)
		if err != nil {
			return web.Fail(err)
		}

		return next(r)
	}))
}

type pageRecordKey struct{ page *Page }

func (p *Panel) authorizePage(r *web.Request, page *Page, record any) (*web.Request, error) {
	ctx := p.withMemo(r, page)
	if err := page.authorize(ctx); err != nil || !page.bindsRecord() {
		return r, err
	}

	here := newContext(ctx, nil)
	if record == nil {
		var err error
		record, err = page.resource.resolvePageRecord(here)
		if err != nil {
			return nil, err
		}
		if record == nil {
			return nil, auth.DenyAsNotFound()
		}
	}
	here.subject = &subjectScope{subjectType: page.resource.resourceModel(), instance: record, resource: page.resource}
	var err error
	switch {
	case page.viewRecord != nil:
		err = page.viewRecord.bind(here)
	case page.editRecord:
		err = page.editAction.authorizer()(here)
	default:
		err = page.resource.authorizeRecordPage(here)
	}
	if err != nil {
		return nil, err
	}
	if page.manageRelated != nil {
		if err := page.manageRelated.authorize(here); err != nil {
			return nil, err
		}
	}
	if err := page.AccessAuthorization(here); err != nil {
		return nil, err
	}

	return r.WithContext(context.WithValue(r.Context(), pageRecordKey{page}, here.subject)), nil
}

// Panel actions have no component method route to handle operations or open surfaces.
func isPanelURLAction(action *Action) bool {
	url, fixed := action.url.Value()

	return (!fixed || strings.TrimSpace(url) != "") && !action.opensModal() && len(action.surfaces) == 0
}

func (p *Panel) assets() web.Middleware {
	return web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		return next(r.WithContext(context.WithValue(r.Context(), panelThemeKey{}, cmp.Or(p.viteTheme, defaultTheme))))
	})
}

// panelIDs holds the IDs of each app's panels. Packages share no state
// while they register, so the app's registrar keys them, and its entry goes
// once the registrar is collected.
var panelIDs = registeredPanelIDs{byApp: map[weak.Pointer[laravel.Registrar]]map[string]bool{}}

type registeredPanelIDs struct {
	sync.Mutex
	byApp map[weak.Pointer[laravel.Registrar]]map[string]bool
}

// claim records that app has a panel with this ID, and reports whether no
// other panel of app has it.
func (r *registeredPanelIDs) claim(app *laravel.Registrar, id string) bool {
	r.Lock()
	defer r.Unlock()

	key := weak.Make(app)
	ids, ok := r.byApp[key]
	if !ok {
		ids = map[string]bool{}
		r.byApp[key] = ids
		runtime.AddCleanup(app, r.forget, key)
	}
	if ids[id] {
		return false
	}
	ids[id] = true

	return true
}

func (r *registeredPanelIDs) forget(key weak.Pointer[laravel.Registrar]) {
	r.Lock()
	defer r.Unlock()

	delete(r.byApp, key)
}

func (p *Panel) url(page *Page) string {
	return pageURL(p.path, page)
}

func (p *Panel) pageRouteName(page *Page) string {
	if page.resource != nil {
		return resourceRouteName(p.id, page.resource.resourceSlug(), page.name)
	}

	return "filament." + p.id + ".pages." + page.slug
}

func pageURL(path string, page *Page) string {
	return strings.TrimSuffix(path, "/") + "/" + page.slug
}

func (p *Panel) requestPath(ctx context.Context) string {
	if tenant, ok := ctx.Value(tenantKey{}).(*identifiedTenant); ok && tenant.panel == p {
		return tenant.path
	}

	return p.path
}

func withQuery(request *web.Request, url string) string {
	if request.URL.RawQuery != "" {
		return url + "?" + request.URL.RawQuery
	}

	return url
}

// Edits and subscriptions use the URL that served the page, even when a
// tenant resolver gives navigation a different, canonical slug.
func methodsURL(r *web.Request, signature string) string {
	path := withQuery(r, r.URL.EscapedPath())
	if signature == "" {
		return path
	}
	if r.URL.RawQuery != "" {
		return path + "&_filament=" + signature
	}

	return path + "?_filament=" + signature
}

// Remove only the continuation, without reordering or re-encoding the query
// that the page used to resolve subjects and real-time subscriptions.
func methodsSignature(r *web.Request) (string, bool) {
	var submitted string
	if r.Method == http.MethodPost {
		query, signature, found := strings.Cut("&"+r.URL.RawQuery, "&_filament=")
		if !found {
			return "", false
		}
		submitted = signature
		r.URL.RawQuery = strings.TrimPrefix(query, "&")
	}

	return submitted, !r.URL.Query().Has("_filament")
}

type panelProps struct {
	TenantMenu             *tenantMenuProps           `json:"tenantMenu,omitempty"`
	ID                     string                     `json:"id"`
	Path                   string                     `json:"path"`
	BrandName              string                     `json:"brandName"`
	Notifications          notificationSettings       `json:"notifications,omitzero"`
	DatabaseNotifications  *databaseNotificationProps `json:"databaseNotifications,omitempty"`
	BroadcastNotifications *realtimeSubscription      `json:"broadcastNotifications,omitempty"`
	RealtimeNavigation     []*realtimeSubscription    `json:"realtimeNavigationBadges,omitempty"`
	GlobalSearch           *globalSearchProps         `json:"globalSearch,omitempty"`
	Agent                  *agentProps                `json:"agent,omitempty"`
	Actions                []wireNode                 `json:"actions,omitempty"`

	TopNavigation                    bool              `json:"topNavigation,omitzero"`
	SidebarCollapsibleOnDesktop      bool              `json:"sidebarCollapsibleOnDesktop,omitzero"`
	SidebarFullyCollapsibleOnDesktop bool              `json:"sidebarFullyCollapsibleOnDesktop,omitzero"`
	UnsavedChangesAlerts             bool              `json:"unsavedChangesAlerts,omitzero"`
	Navigation                       []navigationGroup `json:"navigation"`
}

type pageView struct {
	url     string
	current *Page
	actions *Schema
}

func (p *Panel) renderPage(r *web.Request, page *Page, view pageView) *web.Response {
	ctx := p.withMemo(r, page)
	props, err := page.props(ctx, view.url)
	if err != nil {
		return web.Fail(err)
	}
	props.ErrorNotifications, err = errorNotificationProps(ctx, &p.errorNotifications, &page.errorNotifications)
	if err != nil {
		return web.Fail(err)
	}
	props.UnsavedDataChangesAlert, err = page.hasUnsavedDataChangesAlert(ctx, p)
	if err != nil {
		return web.Fail(err)
	}

	panel := panelProps{
		ID:            p.id,
		Path:          p.requestPath(ctx),
		BrandName:     cmp.Or(p.brandName, config.From(ctx).App.Name),
		Notifications: p.notifications,
		Navigation:    []navigationGroup{},
	}
	if view.current != nil {
		panel.Navigation, err = p.navigation(ctx, view.current)
		if err != nil {
			return web.Fail(err)
		}
		if !view.current.simple {
			if slices.Contains(p.pages, page) {
				panel.RealtimeNavigation, err = p.realtimeNavigationSubscriptions(ctx)
				if err != nil {
					return web.Fail(err)
				}
				panel.GlobalSearch, err = p.globalSearchProps(ctx)
				if err != nil {
					return web.Fail(err)
				}
			}
			panel.TopNavigation, err = p.topNavigation.resolve(ctx, nil)
			if err != nil {
				return web.Fail(err)
			}
			panel.SidebarCollapsibleOnDesktop, err = p.sidebarCollapsibleOnDesktop.resolve(ctx, nil)
			if err != nil {
				return web.Fail(err)
			}
			panel.SidebarFullyCollapsibleOnDesktop, err = p.sidebarFullyCollapsibleOnDesktop.resolve(ctx, nil)
			if err != nil {
				return web.Fail(err)
			}
		}
		panel.UnsavedChangesAlerts, err = p.unsavedChangesAlerts.resolve(ctx, nil)
		if err != nil {
			return web.Fail(err)
		}
		if tenant, ok := ctx.Value(tenantKey{}).(*identifiedTenant); ok && tenant.panel == p {
			panel.TenantMenu, err = p.tenancy.menuProps(newContext(ctx, nil), view.current, tenant)
			if err != nil {
				return web.Fail(err)
			}
		}
	}
	if view.actions == p.actions && p.profileActionPage != nil {
		allowed, err := p.profileActionPage.CanAccess(ctx)
		if err != nil {
			return web.Fail(err)
		}
		if !allowed {
			view.actions = p.logoutOnly
		}
	}
	if view.actions != nil {
		state := NewFormState(nil)
		resolved, err := resolveTree(view.actions, nil, resolveMode{live: true, ctx: ctx, state: state})
		if err != nil {
			return web.Fail(err)
		}
		panel.Actions, err = resolved.renderRoots(ctx, state)
		if err != nil {
			return web.Fail(err)
		}
	}

	var pending []popup
	if view.current != nil {
		panel.BroadcastNotifications, err = p.broadcastSubscription(ctx)
		if err != nil {
			return web.Fail(err)
		}
		panel.DatabaseNotifications, pending, err = p.notificationProps(ctx, r)
		if err != nil {
			return web.Fail(err)
		}
		conversations, err := p.agentConversations(ctx, page)
		if err != nil {
			return web.Fail(err)
		}
		if conversations != nil {
			panel.Agent = conversations.props()
		}
	}
	if messages := append(pullNotifications(r), pending...); len(messages) > 0 {
		inertia.Flash(r, "filamentNotifications", messages)
	}

	return inertia.Render("filament/Page", inertia.Props{"panel": panel, "page": props, "localization": inertia.Always(localization.ForRequest(ctx))})
}

func submissionFailure(r *web.Request, err error) *web.Response {
	// A direct submission may contain secrets under custom field names.
	if invalid, ok := errors.AsType[*web.InputError](err); ok && r.HasSession() && !r.ExpectsJSON() {
		switch web.StatusOf(err) {
		case http.StatusUnprocessableEntity, http.StatusTooManyRequests:
			return web.Back().WithErrors(invalid)
		}
	}

	return web.Fail(err)
}

func (p *Panel) redirectToFirstPage(r *web.Request) *web.Response {
	ctx := p.withMemo(r, nil)
	navigation, err := p.navigation(ctx, nil)
	if err != nil {
		return web.Fail(err)
	}

	destination := firstPageURL(navigation)
	if destination == "" {
		for _, page := range p.pages {
			if page.resource != nil && (page.name != "index" || page.resource.parentRegistration() != nil) {
				continue
			}
			allowed, err := resourceAllowed(page.authorize(ctx))
			if err != nil {
				return web.Fail(err)
			}
			if allowed {
				destination = pageURL(p.requestPath(ctx), page)
				break
			}
		}
	}
	if screen := p.tenancy.profile; destination == "" && screen != nil {
		allowed, err := resourceAllowed(screen.authorize(newContext(ctx, nil)))
		if err != nil {
			return web.Fail(err)
		}
		if allowed {
			destination = pageURL(p.requestPath(ctx), screen.page)
		}
	}
	if destination == "" {
		return localization.Abort(r.Context(), http.StatusForbidden)
	}
	if !strings.HasPrefix(destination, "/") && !strings.HasPrefix(destination, r.Root()+"/") {
		return inertia.Location(destination)
	}

	return web.Redirect(destination)
}

type panelThemeKey struct{}

// requireJSON fails a request whose body isn't JSON. A JSON body that isn't
// an object, or an empty one, reads as an empty object.
func requireJSON(r *web.Request) error {
	if !r.IsJSON() {
		return web.Errorf(http.StatusUnsupportedMediaType, "%s", localization.Get(r.Context(), "filament-panels::requests.errors.json_required"))
	}

	return nil
}

// methodRequest is the body of a request that calls a component's method.
type methodRequest struct {
	// Component is the component's absolute key, such as `settings.city`.
	Component string `json:"component"`
	// Form is the owning form's absolute key; an explicit empty key scopes a refresh to the page or surface.
	Form *string `json:"form"`
	// Method is the name of the method.
	Method string `json:"method"`
	// Arguments are the method's named arguments.
	Arguments map[string]any `json:"arguments"`
	// Table identifies the owning table, its applied list options and a row key or bulk selection, not handler input.
	Table map[string]any `json:"table"`
	// State holds the values of the form around the component, as the
	// browser has them.
	State        map[string]any `json:"state"`
	EditBaseline string         `json:"editBaseline"`
	Resolutions  map[string]any `json:"resolutions"`
	// Updated holds, for a form's afterStateUpdated and submit, the state
	// paths of the fields the user changed since the browser's last request,
	// in the order of their last change, whose hooks run. Other methods
	// ignore it.
	Updated []string `json:"updated"`
	// Keep null entries distinct from empty strings until validation.
	LoadedSchemas any `json:"loadedSchemas"`
	// Old holds the value each field in Updated had when the server last saw
	// it.
	Old map[string]any `json:"old"`

	loadedSchemas   map[string]bool
	parentValidated bool
	readOnly        bool

	nested   *methodRequest
	saved    bool
	applied  bool
	moves    uploadMoves
	terminal *actionOutcome
}

// Follow only dispatched surfaces to the form or action that actually ran.
func (r *methodRequest) innermost() (*methodRequest, int) {
	depth := 0
	for r.nested != nil {
		r = r.nested
		depth++
	}

	return r, depth
}

// A baseline should not reduce the space available for the form's values.
const (
	maxMethodBody = 512 << 10
	maxEditBody   = 2 * maxMethodBody
)

// Only JSON method calls can carry an edit baseline. Keep Laravel's original
// text field limit for multipart forms, independently of the uploaded files.
func (p *Panel) limitFormBody(request *web.Request, next web.Next) *web.Response {
	if request.Method == http.MethodPost && !request.IsJSON() && request.RouteIs("filament."+p.id+".pages.*.methods", "filament."+p.id+".resources.*.methods") {
		limits := request.Limits()
		limits.Body = maxMethodBody
		request.SetLimits(limits)
	}

	return next(request)
}

// maxNameBytes is the longest component key or method name, in bytes, a
// request may send.
const maxNameBytes = 1024

func parseLoadedSchemas(value any) (map[string]bool, bool) {
	if value == nil {
		return nil, true
	}
	keys, ok := value.([]any)
	if !ok || len(keys) > maxLoadedSchemas {
		return nil, false
	}
	loaded := make(map[string]bool, len(keys))
	for _, value := range keys {
		key, ok := value.(string)
		if !ok || len(key) > maxNameBytes {
			return nil, false
		}
		loaded[key] = true
	}

	return loaded, true
}

// Rules requires the component and the method, each at most maxNameBytes
// long.
func (r *methodRequest) Rules() validation.Rules {
	return validation.For(r,
		rule.Field(&r.Component, rule.Required, maxBytes(maxNameBytes)),
		rule.Field(&r.Form, maxBytes(maxNameBytes)),
		rule.Field(&r.Method, rule.Required, maxBytes(maxNameBytes)),
	)
}

// maxBytes is a rule that a text holds at most limit bytes.
type maxBytes int

func (m maxBytes) Validate(ctx context.Context, field validation.Field) error {
	if len(field.String()) <= int(m) {
		return nil
	}

	return &validation.Failure{
		Rule:    "max",
		Message: localization.Get(ctx, "filament-forms::validation.max_bytes"),
		Replace: map[string]string{"max": strconv.Itoa(int(m))},
	}
}

// Built-in account forms also accept plain posts. An explicit form header
// always wins, even for fields named component and method.
func isComponentRequest(r *web.Request, input map[string]any) bool {
	_, direct := r.Header["X-Filament-Form"]
	_, component := input["component"]
	_, method := input["method"]

	return !direct && r.IsJSON() && component && method
}

// callMethod runs a method of one of page's components, such as the search
// of a select. A POST keeps the form's state, which may be sensitive, out of
// URLs and logs. An unknown component or method is a 404.
func (p *Panel) callMethod(page *Page, afterSubmit web.Handler) web.Handler {
	return func(r *web.Request) (result *web.Response) {
		operations, upload := r.Header["X-Filament-Upload"]
		keys, direct := r.Header["X-Filament-Form"]
		if page.embedded && (upload || direct) {
			return localization.Abort(r.Context(), http.StatusForbidden)
		}
		size := r.ContentLength
		if size < 0 && r.IsJSON() {
			data, err := r.PeekBody(maxEditBody + 1)
			if err != nil {
				return web.Fail(err)
			}
			size = int64(len(data))
		}
		if size > maxMethodBody && r.IsJSON() && (upload || direct) {
			return web.Fail(web.Errorf(http.StatusRequestEntityTooLarge, "%s", localization.Get(r.Context(), "filament-forms::uploads.errors.too_large")))
		}

		if upload {
			return page.handleUpload(p.withMemo(r, page), operations)
		}

		if direct || afterSubmit != nil {
			input, err := r.Bind[map[string]any]()
			if err != nil {
				return submissionFailure(r, err)
			}
			if !isComponentRequest(r, input) {
				key := "form"
				if direct {
					if len(keys) != 1 {
						return localization.Abort(r.Context(), http.StatusNotFound)
					}
					key, err = url.PathUnescape(keys[0])
					if err != nil || key == "" || len(key) > maxNameBytes {
						return localization.Abort(r.Context(), http.StatusNotFound)
					}
				}
				if err := page.submitForm(p.withMemo(r, page), key, input); err != nil {
					if page.isLogin && errors.Is(err, errPanelChallenge) {
						return web.Redirect(p.multiFactorURL("challenge"))
					}
					if page.isLogin && errors.Is(err, auth.ErrTwoFactorRequired) {
						// Resume the panel's own redirect after the application's challenge.
						r.Session().Forget(multiFactorLoginKey)
						r.Session().Put("url.intended", p.authURL("login"))
					}

					return submissionFailure(r, err)
				}
				if afterSubmit != nil {
					return afterSubmit(r)
				}

				destination := pageURL(p.requestPath(r), page)
				if page.resource != nil {
					destination = fillPagePath(destination, r.PathValue)
				}

				return web.Redirect(withQuery(r, destination))
			}
			// Laravel's HTML validation response flashes the original arguments,
			// which can include a second factor or password on any account page.
			if !r.WantsJSON() {
				return localization.Abort(r.Context(), http.StatusNotAcceptable)
			}
		}

		if err := requireJSON(r); err != nil {
			return web.Fail(err)
		}

		if _, inertiaVisit := r.Header[http.CanonicalHeaderKey("X-Inertia")]; inertiaVisit {
			return web.Fail(web.Errorf(http.StatusBadRequest, "%s", localization.Get(r.Context(), "filament-panels::requests.errors.inertia_method")))
		}

		if size > maxMethodBody {
			target, err := r.Bind[map[string]any]()
			if err != nil {
				return web.Fail(err)
			}
			for target != nil {
				if baseline, ok := target["editBaseline"].(string); ok {
					size -= int64(len(baseline))
					choices, _ := target["resolutions"].(map[string]any)
					for _, value := range choices {
						choice, _ := value.(map[string]any)
						token, _ := choice["token"].(string)
						size -= int64(len(token))
					}
				}
				method, _ := target["method"].(string)
				if method != "surface" && method != "applySurface" && method != "readSurface" {
					break
				}
				arguments, _ := target["arguments"].(map[string]any)
				target, _ = arguments["request"].(map[string]any)
			}
			if size > maxMethodBody {
				return web.Fail(web.Errorf(http.StatusRequestEntityTooLarge, "%s", localization.Get(r.Context(), "filament-forms::uploads.errors.too_large")))
			}
		}

		body, err := r.Validate[methodRequest]()
		if err != nil {
			return web.Fail(err)
		}
		body.readOnly = page.embedded
		var ok bool
		body.loadedSchemas, ok = parseLoadedSchemas(body.LoadedSchemas)
		if !ok {
			return web.Fail(wire.InvalidArguments("loadedSchemas", localization.Get(r.Context(), "filament-schemas::validation.loaded_schemas")))
		}

		if body.Component == "filament:globalSearch" {
			if body.Method != "getResults" || page.simple || !slices.Contains(p.pages, page) {
				return localization.Abort(r.Context(), http.StatusNotFound)
			}

			return p.callGlobalSearch(p.withMemo(r, page), &body)
		}

		if body.Component == "filament:agent" {
			if body.readOnly {
				return localization.Abort(r.Context(), http.StatusForbidden)
			}

			return p.callAgent(p.withMemo(r, page), &body)
		}

		if body.Component == "filament:broadcastNotifications" {
			return p.callBroadcastNotifications(p.withMemo(r, page), &body)
		}

		if body.Component == "filament:navigation" {
			if page.simple || !slices.Contains(p.pages, page) {
				return localization.Abort(r.Context(), http.StatusNotFound)
			}

			return p.callRealtimeNavigation(p.withMemo(r, page), page, &body)
		}

		if body.Component == "filament:databaseNotifications" {
			if afterSubmit != nil {
				return localization.Abort(r.Context(), http.StatusNotFound)
			}

			return p.callDatabaseNotifications(p.withMemo(r, page), &body)
		}

		// A late hook, render or encoding failure must not invite a retry
		// after a save or an action that may already have written data.
		var notifications []popup
		if body.Method == submit || body.Method == "action" || body.Method == "filament:notificationAction" || body.Method == "surface" || body.Method == "readSurface" || body.Method == "applySurface" {
			defer func() {
				request, depth := body.innermost()
				if !request.saved && !request.applied && request.terminal == nil {
					return
				}
				var failure error
				if caught := recover(); caught != nil {
					failure = postSavePanic(caught)
				} else if result != nil {
					failure = result.Cause()
				}
				if failure != nil {
					var response methodResponse
					if request.saved || request.applied {
						r.Report(web.Errorf(http.StatusInternalServerError, "filament: saved the form but could not reload it: %w", failure))
						response.SavedWithoutReload = true
					} else {
						r.Report(web.Errorf(http.StatusInternalServerError, "filament: could not render the action response: %w", failure))
						response = methodResponse{Outcome: request.terminal.outcome, RequestID: request.terminal.requestID, Message: request.terminal.message}
					}
					for range depth {
						response = methodResponse{Result: response}
					}
					if notifications == nil {
						notifications = pullNotifications(r)
					}
					response.Notifications = notifications
					result = web.JSON(response)
				}
			}()
		}

		response, found, err := page.call(p.withMemo(r, page), &body)
		if err != nil {
			return web.Fail(err)
		}

		if !found {
			return localization.Abort(r.Context(), http.StatusNotFound)
		}

		notifications = pullNotifications(r)
		response.Notifications = notifications

		if afterSubmit != nil {
			return web.JSON(response).WithHeader("Cache-Control", "no-store")
		}

		return web.JSON(response)
	}
}

func postSavePanic(caught any) error {
	if err, ok := caught.(error); ok && errors.Is(err, http.ErrAbortHandler) {
		panic(caught)
	}

	return &web.PanicError{Value: caught, Stack: debug.Stack()}
}
