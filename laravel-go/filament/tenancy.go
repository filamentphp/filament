package filament

import (
	"cmp"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"reflect"
	"regexp"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/crypt"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/routing"
	"go.laravel.com/urls"
	"go.laravel.com/web"
)

// HasTenants lists a user's tenants and checks membership on every request.
type HasTenants[T any] interface {
	GetTenants(ctx context.Context, panel *Panel) ([]T, error)
	CanAccessTenant(ctx context.Context, tenant *T) (bool, error)
}

// HasDefaultTenant optionally picks the tenant to open at the panel root.
// Returning nil uses the first tenant from [HasTenants.GetTenants].
type HasDefaultTenant[T any] interface {
	GetDefaultTenant(ctx context.Context, panel *Panel) (*T, error)
}

type panelTenancy struct {
	menu                               tenantMenuSettings
	menuProps                          func(*Context, *Page, *identifiedTenant) (*tenantMenuProps, error)
	registration, profile              *tenantScreen
	createPolicy, updatePolicy         func(*Context) error
	updateModel                        reflect.Type
	model                              reflect.Type
	keyColumn                          string
	slug, prefix, domain, relationship string
	scopedModels                       map[reflect.Type]string
	middleware                         []web.Middleware
	identify                           func(*web.Request, *Panel, any, string) (*identifiedTenant, error)
	verify                             func(context.Context, *Panel, any, any) (*identifiedTenant, error)
	resolve                            any
}

type identifiedTenant struct {
	panel                   *Panel
	record                  any
	key                     any
	column, path, signature string
	update                  func(context.Context, db.Values) error
	allows                  func(context.Context, any) (bool, error)
}

type tenantKey struct{}

var errNoTenants = errors.New("filament: no tenants offered")

var tenantParameter = regexp.MustCompile(`\{tenant(?::(\w+))?\}`)

// A new methods URL can have the same path and query after a slug changes hands.
func tenantSignature(ctx context.Context) string {
	if tenant, ok := ctx.Value(tenantKey{}).(*identifiedTenant); ok {
		return tenant.signature
	}

	return ""
}

// Tenant enables tenancy using the application's authenticated user and T's route key.
func (p *Panel) Tenant[T any]() *Panel {
	p.tenancy.model = reflect.TypeFor[T]()
	if key, err := model.KeyField(p.tenancy.model); err == nil {
		p.tenancy.keyColumn = keyColumn[T](key)
	}
	p.tenancy.identify = identifyTenant[T]
	p.tenancy.verify = verifyTenantRecord[T]
	p.tenancy.menuProps = tenantMenu[T]
	p.tenancy.slug = ""
	p.tenancy.relationship = ""

	return p
}

// WithoutTenant disables tenancy and clears the tenant's column and relationship overrides.
func (p *Panel) WithoutTenant() *Panel {
	p.tenancy.model = nil
	p.tenancy.keyColumn = ""
	p.tenancy.identify = nil
	p.tenancy.verify = nil
	p.tenancy.slug = ""
	p.tenancy.relationship = ""

	return p
}

// HasTenancy reports whether the panel requires a tenant for its pages.
func (p *Panel) HasTenancy() bool { return p.tenancy.model != nil }

// TenantSlugAttribute selects a unique column in place of the tenant's route key.
func (p *Panel) TenantSlugAttribute(column string) *Panel {
	p.tenancy.slug = column

	return p
}

// WithoutTenantSlugAttribute restores the domain's binding field or the model's route key.
func (p *Panel) WithoutTenantSlugAttribute() *Panel { return p.TenantSlugAttribute("") }

// TenantOwnershipRelationship replaces the default relationship named after the tenant model.
func (p *Panel) TenantOwnershipRelationship(name string) *Panel {
	p.tenancy.relationship = db.ColumnName(name)

	return p
}

// WithoutTenantOwnershipRelationship restores the relationship inferred from the model name.
func (p *Panel) WithoutTenantOwnershipRelationship() *Panel { return p.TenantOwnershipRelationship("") }

// ScopeModelToTenant scopes T to this panel's tenant even without a resource.
// It restores the panel's default ownership relationship for T.
func (p *Panel) ScopeModelToTenant[T any]() *Panel {
	return p.ScopeModelToTenantOwnershipRelationship[T]("")
}

// ScopeModelToTenantOwnershipRelationship scopes T using the given relationship
// for queries, association and resources without a local override.
func (p *Panel) ScopeModelToTenantOwnershipRelationship[T any](name string) *Panel {
	p.tenancy.scopeModel(reflect.TypeFor[T](), db.ColumnName(name))

	return p
}

// NewQueryForTenant filters T by the given tenant even if the panel doesn't
// scope T. It neither checks membership nor changes the current tenant.
func (p *Panel) NewQueryForTenant[T, Owner any](tenant *Owner) (*model.Builder[T], error) {
	if tenant == nil || reflect.TypeFor[Owner]() != p.tenancy.model {
		return nil, fmt.Errorf("filament: panel %q requires a tenant of its configured model", p.id)
	}
	key, column, err := tenantIdentity(tenant)
	if err != nil {
		return nil, err
	}
	if key == nil {
		return nil, errors.New("filament: NewQueryForTenant requires a tenant with a non-zero key")
	}
	ownership, err := ownershipFor[T](&identifiedTenant{panel: p, record: tenant, key: key, column: column}, "")
	if err != nil {
		return nil, err
	}

	return ownership.newQuery(), nil
}

// TenantRoutePrefix adds a path before the tenant parameter.
func (p *Panel) TenantRoutePrefix(prefix string) *Panel {
	p.tenancy.prefix = strings.Trim(prefix, "/")

	return p
}

// WithoutTenantRoutePrefix puts the tenant parameter directly after the panel path.
func (p *Panel) WithoutTenantRoutePrefix() *Panel { return p.TenantRoutePrefix("") }

// TenantDomain reads the tenant from a domain such as {tenant:slug}.example.com instead of the path.
func (p *Panel) TenantDomain(domain string) *Panel {
	p.tenancy.domain = domain

	return p
}

// WithoutTenantDomain restores path-based tenant identification.
func (p *Panel) WithoutTenantDomain() *Panel { return p.TenantDomain("") }

// TenantMiddleware appends middleware after membership has been checked.
func (p *Panel) TenantMiddleware(middleware ...web.Middleware) *Panel {
	p.tenancy.middleware = append(p.tenancy.middleware, middleware...)

	return p
}

// ResolveTenantUsing replaces the route lookup, not the membership check.
func (p *Panel) ResolveTenantUsing[T any](resolve func(ctx context.Context, key string) (*T, error)) *Panel {
	if resolve == nil {
		panic("filament: ResolveTenantUsing takes a callback, not nil")
	}
	p.tenancy.resolve = resolve

	return p
}

// WithoutResolveTenantUsing restores Laravel's route binding.
func (p *Panel) WithoutResolveTenantUsing() *Panel {
	p.tenancy.resolve = nil

	return p
}

// Tenant returns a copy of the verified tenant, or nil outside a tenant request.
func Tenant[T any](ctx context.Context) *T {
	tenant, _ := ctx.Value(tenantKey{}).(*identifiedTenant)
	if tenant == nil {
		return nil
	}
	record := *tenant.record.(*T)

	return &record
}

func (t panelTenancy) slugAttribute() string {
	if domain := tenantParameter.FindStringSubmatch(t.domain); domain != nil {
		return cmp.Or(t.slug, domain[1])
	}

	return t.slug
}

func (t *panelTenancy) scopeModel(record reflect.Type, relationship string) {
	if t.scopedModels == nil {
		t.scopedModels = make(map[reflect.Type]string)
	}
	t.scopedModels[record] = relationship
}

func (p *Panel) bootTenancy() error {
	for _, screen := range []*tenantScreen{p.tenancy.registration, p.tenancy.profile} {
		if screen != nil && (screen.model != p.tenancy.model || !apiSegment.MatchString(screen.page.slug)) {
			return errors.New("tenant pages require the panel's tenant model and a valid slug")
		}
	}
	if p.tenancy.updateModel != nil && p.tenancy.updateModel != p.tenancy.model {
		return errors.New("AuthorizeTenantUpdateUsing requires the panel's tenant model")
	}
	if !p.HasTenancy() {
		return nil
	}
	if p.auth == nil {
		return errors.New("Tenant requires CanAccessPanel with the application's user type")
	}
	if _, err := model.KeyField(p.tenancy.model); err != nil {
		return err
	}
	if resolve := p.tenancy.resolve; resolve != nil && reflect.TypeOf(resolve).Out(0).Elem() != p.tenancy.model {
		return errors.New("ResolveTenantUsing must return the panel's tenant model")
	}
	if domain := p.tenancy.domain; domain != "" && !tenantParameter.MatchString(domain) {
		return errors.New("TenantDomain must contain a tenant parameter")
	}
	if _, err := model.RouteKey(reflect.New(p.tenancy.model).Interface(), p.tenancy.slugAttribute()); err != nil {
		return err
	}

	for _, resource := range p.resources {
		record := resource.tenantScopedModel()
		if _, registered := p.tenancy.scopedModels[record]; record != nil && !registered {
			p.tenancy.scopeModel(record, "")
		}
	}

	return nil
}

func (p *Panel) tenantPrefix(path string) string {
	prefix := strings.TrimSuffix(path, "/") + "/"
	if p.tenancy.prefix != "" {
		prefix += p.tenancy.prefix + "/"
	}

	return prefix
}

func (p *Panel) tenantRoutes(route *routing.Router, home web.Handler) (*routing.Router, string) {
	name := "filament." + p.id
	if !p.HasTenancy() {
		route.Get(p.path, home).Name(name + ".home")

		return route, p.path
	}
	if tenantParameter.ReplaceAllString(p.tenancy.domain, "{tenant}") != "{tenant}" {
		route.Middleware(web.MiddlewareFunc(p.identifyTenant)).Get(p.path, home).Name(name + ".home")
	}
	route, path := p.tenantGroup(route, p.path)
	route.Get(path, home).Name(name + ".tenant")

	return route, path
}

// tenantGroup puts routes under path behind the tenant's route parameter or
// domain and the tenant middleware.
func (p *Panel) tenantGroup(route *routing.Router, path string) (*routing.Router, string) {
	if !p.HasTenancy() {
		return route, path
	}
	route = route.Middleware(web.MiddlewareFunc(p.identifyTenant))
	pattern := tenantParameter.ReplaceAllString(p.tenancy.domain, "{tenant}")
	if pattern == "" {
		parameter := "{tenant}"
		if p.tenancy.slug != "" {
			parameter = "{tenant:" + p.tenancy.slug + "}"
		}
		path = p.tenantPrefix(path) + parameter
	} else if pattern != "{tenant}" {
		route = route.Domain(pattern)
	}

	return route.Middleware(p.tenancy.middleware...), path
}

func (p *Panel) identifyTenant(r *web.Request, next web.Next) *web.Response {
	key := r.PathValue("tenant")
	// Laravel's domain parameters capture a single label, not an entire host.
	if key == "" && !r.RouteIs("filament."+p.id+".home") {
		if p.tenancy.domain == "" {
			return localization.Abort(r.Context(), http.StatusNotFound)
		}
		key = r.Hostname()
		r.SetPathValue("tenant", key)
	}
	user := p.auth.currentUser(r)
	tenant, err := p.tenancy.identify(r, p, user, key)
	if errors.Is(err, errNoTenants) {
		if p.HasTenantRegistration() {
			allowed, err := resourceAllowed(p.tenancy.registration.authorize(newContext(p.withMemo(r, nil), nil)))
			if err != nil {
				return web.Fail(err)
			}
			if allowed {
				return web.Redirect(p.TenantRegistrationURL())
			}
		}

		return localization.Abort(r.Context(), http.StatusNotFound)
	}
	if err != nil && !db.IsNotFound(err) {
		return web.Fail(err)
	}
	if tenant == nil {
		return localization.Abort(r.Context(), http.StatusNotFound)
	}
	if r.RouteIs("filament."+p.id+".pages.*", "filament."+p.id+".resources.*", "filament."+p.id+".schemas.*", "filament."+p.id+".tenant.profile*") {
		// Keep each tab bound to the original caller, tenant and query, even
		// if the slug changes hands or someone signs into another account.
		tenant.signature, err = p.tenantScope(r, user, tenant.record, tenant.key)
		if err != nil {
			return web.Fail(err)
		}
	}

	return next(r.WithContext(context.WithValue(r.Context(), tenantKey{}, tenant)))
}

func (p *Panel) tenantScope(r *web.Request, user, record, key any) (string, error) {
	submitted, ok := methodsSignature(r)
	if !ok {
		return "", auth.DenyAsNotFound()
	}
	encrypter, err := crypt.From(r)
	if err != nil {
		return "", err
	}
	mac := hmac.New(sha256.New, encrypter.Keys()[0])
	_, _ = fmt.Fprintf(mac, "%q:%q:%T:%q:%T:%q:%q:%q", p.id, r.Route().URI, user, auth.ID(r), record, fmt.Sprint(key), r.PathValue("record"), r.URL.RawQuery)
	if parents := routeParents(r); len(parents) > 0 {
		_, _ = fmt.Fprintf(mac, ":%q", fmt.Sprint(parents))
	}
	signature := hex.EncodeToString(mac.Sum(nil))
	if r.Method == http.MethodPost && !hmac.Equal([]byte(signature), []byte(submitted)) {
		return "", auth.DenyAsNotFound()
	}

	return signature, nil
}

func tenantIdentity[T any](record *T) (any, string, error) {
	field, err := model.KeyField(reflect.TypeFor[T]())
	if err != nil {
		return nil, "", err
	}
	id := reflect.ValueOf(record).Elem().FieldByIndex(field.Index)
	if id.IsZero() {
		return nil, "", nil
	}

	return id.Interface(), keyColumn[T](field), nil
}

func identifyTenant[T any](r *web.Request, panel *Panel, user any, key string) (*identifiedTenant, error) {
	member, ok := user.(HasTenants[T])
	if !ok {
		return nil, nil
	}
	settings := panel.tenancy
	column := settings.slugAttribute()
	var record *T
	var err error
	switch {
	case key == "":
		if preferred, ok := user.(HasDefaultTenant[T]); ok {
			record, err = preferred.GetDefaultTenant(r, panel)
		}
		if err == nil && record == nil {
			tenants, err := member.GetTenants(r, panel)
			if err != nil {
				return nil, err
			}
			if len(tenants) == 0 {
				return nil, errNoTenants
			}
			record = &tenants[0]
		}
	case settings.resolve != nil:
		record, err = settings.resolve.(func(context.Context, string) (*T, error))(r, key)
	default:
		record = new(T)
		if column != "" {
			// tenantquery:allow model.FromRouteBy: Resolve the candidate tenant by slug before checking membership.
			*record, err = model.FromRouteBy[T](r, "tenant", column)
		} else {
			// tenantquery:allow model.FromRoute: Resolve the candidate tenant by route key before checking membership.
			*record, err = model.FromRoute[T](r, "tenant")
		}
	}
	if err != nil || record == nil {
		return nil, err
	}

	return verifyTenant(r, panel, member, record, key, key == "" || settings.resolve != nil)
}

// verifyTenantRecord checks that the user may access a tenant that the
// application passed, such as for agent tools outside the panel's pages.
func verifyTenantRecord[T any](ctx context.Context, panel *Panel, user, tenant any) (*identifiedTenant, error) {
	record, ok := tenant.(*T)
	if !ok {
		return nil, fmt.Errorf("filament: panel %q has tenants of type %v, not %T", panel.id, reflect.TypeFor[*T](), tenant)
	}
	member, ok := user.(HasTenants[T])
	if !ok {
		return nil, nil
	}

	return verifyTenant(ctx, panel, member, record, "", true)
}

// verifyTenant checks the user's membership of the tenant identified by key,
// reloading the stored tenant first when reload is true.
func verifyTenant[T any](ctx context.Context, panel *Panel, member HasTenants[T], record *T, key string, reload bool) (*identifiedTenant, error) {
	settings := panel.tenancy
	column := settings.slugAttribute()
	id, keyColumn, err := tenantIdentity(record)
	if err != nil || id == nil {
		return nil, err
	}
	if reload {
		// tenantquery:allow model.Find: Check membership against the stored tenant, not the callback's copy.
		stored, err := model.Find[T](ctx, id)
		if err != nil {
			return nil, err
		}
		record = &stored
	}
	candidate := *record
	if allowed, err := member.CanAccessTenant(ctx, &candidate); !allowed || err != nil {
		return nil, err
	}
	tenant := &identifiedTenant{panel: panel, record: record, key: id, column: keyColumn, path: panel.path}
	tenant.allows = func(ctx context.Context, user any) (bool, error) {
		member, ok := user.(HasTenants[T])
		if !ok {
			return false, nil
		}
		candidate := *record

		return member.CanAccessTenant(ctx, &candidate)
	}
	tenant.update = func(ctx context.Context, values db.Values) error {
		current := *record

		// tenantquery:allow model.Update: The inverse relationship's foreign key lives on the verified tenant itself.
		return model.Update(ctx, &current, values)
	}
	if settings.domain == "" || key == "" {
		value, err := model.RouteKey(record, column)
		if err != nil {
			return nil, err
		}
		slug := fmt.Sprint(value)
		if slug == "" || slug == "." || slug == ".." || strings.ContainsAny(slug, `/\`) {
			return nil, nil
		}
		if settings.domain == "" {
			tenant.path = panel.tenantPrefix(panel.path) + url.PathEscape(slug)
		} else {
			tenant.path, err = urls.Route(ctx, "filament."+panel.id+".tenant", "tenant", slug)
			if err != nil {
				return nil, err
			}
		}
	}

	return tenant, nil
}
