package filament

import (
	"cmp"
	"context"
	"errors"
	"net/http"
	"reflect"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/inertia"
	"go.laravel.com/routing"
	"go.laravel.com/urls"
	"go.laravel.com/web"
)

// TenantFormPage exposes the default field, form, layout and typed persistence.
type TenantFormPage[T any] struct {
	AuthFormPage
	Name        *TextInput
	Persistence *ModelPersistence[T]
	label       string
	labelKey    string
	authorize   func(*Context) error
	redirectURL Prop[string]
}

// RegisterTenant creates a tenant outside the tenant-specific routes.
type RegisterTenant[T any] struct{ TenantFormPage[T] }

// EditTenantProfile edits only the tenant identified by the request.
type EditTenantProfile[T any] struct{ TenantFormPage[T] }

type tenantScreen struct {
	model     reflect.Type
	page      *Page
	label     string
	labelKey  string
	authorize func(*Context) error
	redirect  func(*web.Request) *web.Response
}

type tenantSaveKey struct{}

type tenantSave struct{ record any }

// Label sets the menu text and default title.
func (t *TenantFormPage[T]) Label(label string) *TenantFormPage[T] {
	t.label, t.labelKey = label, ""
	return t
}

// Slug changes the page's URL segment.
func (t *TenantFormPage[T]) Slug(slug string) *TenantFormPage[T] {
	t.page.slug = slug
	return t
}

// AuthorizeUsing adds a restriction after the panel's tenant policy.
func (t *TenantFormPage[T]) AuthorizeUsing(check func(*Context) error) *TenantFormPage[T] {
	if check == nil {
		panic("filament: use WithoutAuthorizeUsing to remove the tenant page check")
	}
	t.authorize = check

	return t
}

// WithoutAuthorizeUsing removes the page check, not the panel policy.
func (t *TenantFormPage[T]) WithoutAuthorizeUsing() *TenantFormPage[T] {
	t.authorize = nil
	return t
}

// RedirectURL resolves with the saved tenant as the subject.
func (t *TenantFormPage[T]) RedirectURL[V string | func(*Context) (string, error)](url V) *TenantFormPage[T] {
	t.redirectURL = NewProp[string](url)
	return t
}

// WithoutRedirectURL restores the tenant home or current profile URL.
func (t *TenantFormPage[T]) WithoutRedirectURL() *TenantFormPage[T] { return t.RedirectURL("") }

// AuthorizeTenantCreationUsing checks the application's create ability before the page's own check.
func (p *Panel) AuthorizeTenantCreationUsing[U any](ability auth.Ability[U]) *Panel {
	if ability == nil {
		panic("filament: AuthorizeTenantCreationUsing requires an ability")
	}
	p.tenancy.createPolicy = func(ctx *Context) error { return auth.Authorize(ctx, ability) }

	return p
}

// AuthorizeTenantUpdateUsing checks the application's update ability for the verified tenant.
func (p *Panel) AuthorizeTenantUpdateUsing[T, U any](policy func(*T) auth.Ability[U]) *Panel {
	if policy == nil {
		panic("filament: AuthorizeTenantUpdateUsing requires an ability")
	}
	p.tenancy.updateModel = reflect.TypeFor[T]()
	p.tenancy.updatePolicy = func(ctx *Context) error { return auth.Authorize(ctx, policy(Tenant[T](ctx))) }

	return p
}

// TenantRegistration replaces the registration page with a freshly configured one.
func (p *Panel) TenantRegistration[T any](configure func(*RegisterTenant[T])) *Panel {
	registration := RegisterTenant[T]{newTenantFormPage[T](p, "new", "register-tenant")}
	registration.Form.SubmitActionLabel(translated("filament-panels::pages/tenancy/register-tenant.form.actions.register.label"))
	configure(&registration)
	p.tenancy.registration = registration.screen(p, true)

	return p
}

// WithoutTenantRegistration removes the registration route and menu action.
func (p *Panel) WithoutTenantRegistration() *Panel {
	p.tenancy.registration = nil
	return p
}

// HasTenantRegistration reports whether the panel offers registration.
func (p *Panel) HasTenantRegistration() bool { return p.tenancy.registration != nil }

// TenantRegistrationURL returns an empty string when registration isn't enabled.
func (p *Panel) TenantRegistrationURL() string {
	if !p.HasTenantRegistration() {
		return ""
	}

	return p.url(p.tenancy.registration.page)
}

// TenantProfile replaces the tenant profile page, independently of the user's profile.
func (p *Panel) TenantProfile[T any](configure func(*EditTenantProfile[T])) *Panel {
	profile := EditTenantProfile[T]{newTenantFormPage[T](p, "profile", "edit-tenant-profile")}
	profile.page.simple = false
	profile.Section = NewSection("").Schema(NewSchema(profile.Form))
	profile.Content(NewSchema(profile.Section))
	profile.Form.SubmitActionLabel(translated("filament-panels::pages/tenancy/edit-tenant-profile.form.actions.save.label")).SubmitAction(func(action *Action) *Action { return action.KeyBindings("mod+s") })
	profile.Persistence.AfterSave(func(ctx *Context) error {
		return NewNotification().Title(localization.Get(ctx, "filament-panels::pages/tenancy/edit-tenant-profile.notifications.saved.title")).Success().Send(ctx.Request())
	})
	configure(&profile)
	p.tenancy.profile = profile.screen(p, false)

	return p
}

// WithoutTenantProfile removes the tenant profile route and menu action.
func (p *Panel) WithoutTenantProfile() *Panel {
	p.tenancy.profile = nil
	return p
}

// HasTenantProfile reports whether the panel offers a tenant profile.
func (p *Panel) HasTenantProfile() bool { return p.tenancy.profile != nil }

// TenantProfileURL links to the specified tenant's profile, or the current tenant's if nil.
func (p *Panel) TenantProfileURL(ctx context.Context, tenant any) (string, error) {
	if !p.HasTenantProfile() {
		return "", nil
	}

	return p.routeURL(ctx, "filament."+p.id+".tenant.profile", urls.Params{}, tenant, nil, false)
}

// TenantURL links to a tenant's home, including its domain when configured.
func (p *Panel) TenantURL(ctx context.Context, tenant any) (string, error) {
	return p.routeURL(ctx, "filament."+p.id+".tenant", urls.Params{}, tenant, nil, false)
}

func newTenantFormPage[T any](panel *Panel, slug, screen string) TenantFormPage[T] {
	prefix := "filament-panels::pages/tenancy/" + screen
	name := NewTextInput("name").Label(translated(prefix + ".form.name.label")).Required(true).MaxLength(255).Autofocus(true)

	return TenantFormPage[T]{
		AuthFormPage: panel.newAuthFormPage("", slug, "", name),
		Name:         name, labelKey: prefix + ".label", Persistence: NewModelPersistence[T](),
	}
}

func (t *TenantFormPage[T]) screen(panel *Panel, registration bool) *tenantScreen {
	t.page.title = cmp.Or(t.page.title, t.label)
	if t.page.title == "" {
		t.page.titleKey = t.labelKey
	}
	if !registration {
		t.Form.Subject(NewSubject[T]().ResolveUsing(func(ctx *Context) (*T, error) { return Tenant[T](ctx), nil }))
	}

	extra := t.Persistence.authorize
	t.Persistence.AuthorizeUsing(func(ctx *Context, operation PersistenceOperation) error {
		if registration {
			if operation != PersistenceOperationCreate {
				return auth.DenyAsNotFound()
			}
		} else {
			subject, err := ctx.Subject[T]()
			if err != nil {
				return err
			}
			if (operation != PersistenceOperationRead && operation != PersistenceOperationUpdate) || subject == nil || persistenceKey(subject) != persistenceKey(Tenant[T](ctx)) {
				return auth.DenyAsNotFound()
			}
		}
		if extra != nil {
			return extra(ctx, operation)
		}

		return nil
	})
	t.Persistence.beforeCommit = func(ctx *Context, saved *T) error {
		if registration {
			member := panel.auth.currentUser(ctx).(HasTenants[T])
			candidate := *saved
			allowed, err := member.CanAccessTenant(ctx, &candidate)
			if err != nil {
				return err
			}
			if !allowed {
				return auth.Allow(false)
			}
		}
		ctx.Value(tenantSaveKey{}).(*tenantSave).record = saved

		return nil
	}
	t.Form.Persistence(t.Persistence)

	screen := &tenantScreen{model: reflect.TypeFor[T](), page: t.page, label: t.label, labelKey: t.labelKey}
	screen.authorize = func(ctx *Context) error {
		if _, ok := panel.auth.currentUser(ctx).(HasTenants[T]); !ok {
			return auth.DenyAsNotFound()
		}
		if err := t.page.AccessAuthorization(ctx); err != nil {
			return err
		}
		policy := panel.tenancy.createPolicy
		if !registration {
			policy = panel.tenancy.updatePolicy
		}
		if policy != nil {
			if err := policy(ctx); err != nil {
				return err
			}
		}
		if t.authorize != nil {
			return t.authorize(ctx)
		}

		return nil
	}
	screen.redirect = func(r *web.Request) *web.Response {
		saved, _ := r.Value(tenantSaveKey{}).(*tenantSave).record.(*T)
		if saved == nil {
			return web.Fail(errors.New("filament: the tenant form did not save a tenant"))
		}
		target, err := t.redirectURL.Resolve(recordContext(newContext(panel.withMemo(r, t.page), nil), saved))
		if err == nil && target == "" {
			if registration {
				target, err = panel.TenantURL(r, saved)
			} else {
				target, err = panel.TenantProfileURL(r, saved)
				target = withQuery(r, target)
			}
		}
		if err != nil {
			return web.Fail(err)
		}
		if panel.tenancy.domain != "" && !strings.HasPrefix(target, "/") && !strings.HasPrefix(target, r.Root()+"/") {
			return inertia.Location(target)
		}

		return web.Redirect(target)
	}

	return screen
}

func (t *tenantScreen) localizedLabel(ctx *Context) string {
	if t.labelKey != "" {
		return localization.Get(ctx, t.labelKey)
	}

	return t.label
}

func (p *Panel) registerTenantScreen(route *routing.Router, path, name string, screen *tenantScreen, limit int64) {
	page := screen.page
	url := pageURL(path, page)
	submit := p.callMethod(page, screen.redirect)
	handle := func(r *web.Request) *web.Response {
		signature := tenantSignature(r)
		if page.simple {
			var err error
			signature, err = p.tenantScope(r, p.auth.currentUser(r), nil, nil)
			if err != nil {
				return web.Fail(err)
			}
		}
		if err := screen.authorize(newContext(p.withMemo(r, page), nil)); err != nil {
			return web.Fail(err)
		}
		if r.Method == http.MethodPost {
			return submit(r.WithContext(context.WithValue(r.Context(), tenantSaveKey{}, &tenantSave{})))
		}
		view := pageView{url: methodsURL(r, signature), actions: p.logoutOnly}
		if !page.simple {
			view.current = page
			view.actions = p.actions
		}

		return p.renderPage(r, page, view)
	}
	route.Get(url, handle).Name(name).Middleware(p.assets())
	route.Post(url, handle).Name(name + ".methods").Limits(web.Limits{Body: maxMethodBody, Uploads: limit, Files: 1})
}
