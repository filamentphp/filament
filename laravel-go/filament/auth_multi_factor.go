package filament

import (
	"errors"
	"reflect"
	"slices"
	"strings"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/web"
)

// MultiFactorAuthenticationProvider is an authenticator app or an application email service.
type MultiFactorAuthenticationProvider interface {
	multiFactorID() string
}

// AppAuthentication uses Laravel's two-factor credentials on the session user.
type AppAuthentication[U any] struct {
	recoverable, regenerable bool
	verify                   func(*web.Request, *U, string) (*U, error)
}

// NewAppAuthentication accepts codes from the user's authenticator app.
func NewAppAuthentication[U auth.TwoFactorAuthenticatable]() *AppAuthentication[U] {
	return &AppAuthentication[U]{regenerable: true, verify: auth.VerifyTwoFactor[U]}
}

// Recoverable lets users substitute a single-use recovery code for an app code.
func (a *AppAuthentication[U]) Recoverable(condition bool) *AppAuthentication[U] {
	a.recoverable = condition

	return a
}

// RegenerableRecoveryCodes controls whether users can replace their recovery codes.
func (a *AppAuthentication[U]) RegenerableRecoveryCodes(condition bool) *AppAuthentication[U] {
	a.regenerable = condition

	return a
}

func (*AppAuthentication[U]) multiFactorID() string { return "app" }

// EmailCodeProvider owns enrollment, delivery, expiration, rate limiting and
// single-use verification for the given account and browser session.
type EmailCodeProvider[U any] interface {
	IsEnabled(*web.Request, *U) (bool, error)
	Send(*web.Request, *U) error
	Verify(*web.Request, *U, string) (bool, error)
	Enable(*web.Request, *U) error
	Disable(*web.Request, *U) error
}

type emailCodeService[U auth.Authenticatable] struct{ provider EmailCodeProvider[U] }

// WithEmailCodeProvider registers the application's email code service before
// its panels. Enrollment must be known even when a panel rejects email codes.
func WithEmailCodeProvider[U auth.Authenticatable](provider EmailCodeProvider[U]) laravel.Package {
	return emailCodeService[U]{provider: provider}
}

func (e emailCodeService[U]) Register(app *laravel.Registrar) error {
	if e.provider == nil || reflect.ValueOf(e.provider).Kind() == reflect.Pointer && reflect.ValueOf(e.provider).IsNil() {
		return errors.New("WithEmailCodeProvider needs an EmailCodeProvider")
	}
	accounts := laravel.Builder[multiFactorAccounts[U]](app)
	if accounts.email != nil {
		return errors.New("register only one EmailCodeProvider per user type")
	}
	accounts.email = e.provider

	return nil
}

// EmailAuthentication uses the application's registered email code service.
type EmailAuthentication struct{}

// NewEmailAuthentication accepts codes delivered by email.
func NewEmailAuthentication() *EmailAuthentication { return &EmailAuthentication{} }

func (*EmailAuthentication) multiFactorID() string { return "email" }

type multiFactorSettings struct {
	providers              []MultiFactorAuthenticationProvider
	selectProviders        any
	required, withoutSetup bool
	condition              any
	prefix, setupSlug      string
	setup, challenge       func(*AuthPage)
}

// MultiFactorAuthentication replaces the accepted methods and resets setup
// to optional. Pass no providers to remove the challenge and management pages.
func (p *Panel) MultiFactorAuthentication(providers ...MultiFactorAuthenticationProvider) *Panel {
	p.multiFactor.providers, p.multiFactor.selectProviders = slices.Clone(providers), nil

	return p.RequiresMultiFactorAuthentication(false)
}

// MultiFactorAuthentication accepts providers in display order or a callback
// selecting the providers for the login candidate or current user.
func (a *PanelLogin[U]) MultiFactorAuthentication[V *AppAuthentication[U] | *EmailAuthentication | func(*U) []MultiFactorAuthenticationProvider](first V, others ...MultiFactorAuthenticationProvider) *PanelLogin[U] {
	switch provider := any(first).(type) {
	case func(*U) []MultiFactorAuthenticationProvider:
		a.Panel.MultiFactorAuthentication(others...)
		a.multiFactor.selectProviders = provider
	case MultiFactorAuthenticationProvider:
		a.Panel.MultiFactorAuthentication(append([]MultiFactorAuthenticationProvider{provider}, others...)...)
	}

	return a
}

// HasMultiFactorAuthentication reports whether the panel has providers or a provider callback.
func (p *Panel) HasMultiFactorAuthentication() bool {
	return len(p.multiFactor.providers) > 0 || p.multiFactor.selectProviders != nil
}

// RequiresMultiFactorAuthentication controls whether users must enroll before entering the panel.
func (p *Panel) RequiresMultiFactorAuthentication(condition bool) *Panel {
	p.multiFactor.required, p.multiFactor.condition = condition, nil

	return p
}

// RequiresMultiFactorAuthentication checks the login candidate or current user.
func (a *PanelLogin[U]) RequiresMultiFactorAuthentication[V bool | func(*U) bool](condition V) *PanelLogin[U] {
	switch decision := any(condition).(type) {
	case bool:
		a.Panel.RequiresMultiFactorAuthentication(decision)
	case func(*U) bool:
		a.multiFactor.required, a.multiFactor.condition = false, decision
	}

	return a
}

// MultiFactorAuthenticationRoutePrefix sets the shared setup and challenge path prefix.
func (p *Panel) MultiFactorAuthenticationRoutePrefix(prefix string) *Panel {
	p.multiFactor.prefix = strings.Trim(prefix, "/")

	return p
}

// SetUpRequiredMultiFactorAuthenticationRouteSlug sets the setup path relative to the prefix.
func (p *Panel) SetUpRequiredMultiFactorAuthenticationRouteSlug(slug string) *Panel {
	p.multiFactor.setupSlug = strings.Trim(slug, "/")

	return p
}

// SetUpRequiredMultiFactorAuthenticationURL returns the setup URL or an empty string when disabled.
func (p *Panel) SetUpRequiredMultiFactorAuthenticationURL() string {
	if !p.HasMultiFactorAuthentication() || p.multiFactor.withoutSetup {
		return ""
	}

	return p.multiFactorURL("setup")
}

// SetUpRequiredMultiFactorAuthenticationPage configures the separate enrollment page.
func (p *Panel) SetUpRequiredMultiFactorAuthenticationPage(configure func(*AuthPage)) *Panel {
	p.multiFactor.setup, p.multiFactor.withoutSetup = configure, false

	return p
}

// WithoutSetUpRequiredMultiFactorAuthenticationPage removes the separate page when enrollment is optional.
func (p *Panel) WithoutSetUpRequiredMultiFactorAuthenticationPage() *Panel {
	p.multiFactor.setup, p.multiFactor.withoutSetup = nil, true

	return p
}

// MultiFactorChallengePage configures the page where users verify their identity.
func (p *Panel) MultiFactorChallengePage(configure func(*AuthPage)) *Panel {
	p.multiFactor.challenge = configure

	return p
}

func (p *Panel) multiFactorURL(mode string) string {
	return p.authURL(p.multiFactor.slug(mode))
}

func (m multiFactorSettings) slug(mode string) string {
	if mode == "setup" {
		mode = m.setupSlug
	}

	return strings.Trim(m.prefix+"/"+mode, "/")
}

type multiFactorAccounts[U auth.Authenticatable] struct {
	email EmailCodeProvider[U]
}

type multiFactorMethods[U any] struct {
	order             []string
	appAuthentication *AppAuthentication[U]
}

func (a *PanelLogin[U]) registerMultiFactor(app *laravel.Registrar) error {
	accounts := laravel.Builder[multiFactorAccounts[U]](app)
	if a.multiFactor.selectProviders != nil {
		if selectProviders, ok := a.multiFactor.selectProviders.(func(*U) []MultiFactorAuthenticationProvider); !ok || selectProviders == nil || len(a.multiFactor.providers) != 0 {
			return location{"panel", a.id}.problem("pass a single non-nil MultiFactorAuthentication callback for the panel's user type")
		}

		return nil
	}
	methods, err := a.multiFactorMethodsFor(nil)
	if err != nil {
		return err
	}
	if slices.Contains(methods.order, "email") && accounts.email == nil {
		return location{"panel", a.id}.problem("register WithEmailCodeProvider before panels using EmailAuthentication")
	}

	return nil
}

func (a *PanelLogin[U]) multiFactorMethodsFor(user *U) (multiFactorMethods[U], error) {
	at := location{"panel", a.id}
	var methods multiFactorMethods[U]
	providers := a.multiFactor.providers
	if selectProviders, ok := a.multiFactor.selectProviders.(func(*U) []MultiFactorAuthenticationProvider); ok {
		providers = selectProviders(user)
	}
	for _, method := range providers {
		switch provider := method.(type) {
		case *AppAuthentication[U]:
			if provider == nil || provider.verify == nil {
				return methods, at.problem("use NewAppAuthentication with the panel's user type")
			}
			methods.appAuthentication = provider
		case *EmailAuthentication:
			if provider == nil {
				return methods, at.problem("use NewEmailAuthentication to accept email codes")
			}
		default:
			return methods, at.problem("MultiFactorAuthentication providers must use the panel's user type")
		}
		if !slices.Contains(methods.order, method.multiFactorID()) {
			methods.order = append(methods.order, method.multiFactorID())
		}
	}

	return methods, nil
}

func (a *PanelLogin[U]) multiFactorScreens(brand string) []authScreen {
	challenge := a.newAuthPage(brand, a.multiFactor.slug("challenge"), "filament-panels::auth/pages/login.multi_factor.title", a.multiFactorComponent("challenge"))
	subheading := []Component{NewText(translated("filament-panels::auth/pages/login.multi_factor.subheading"))}
	if a.login {
		subheading = append(subheading, a.loginAction().Visible(func(ctx *Context) (bool, error) {
			return !auth.Check(ctx), nil
		}))
	}
	challenge.Header.Schema(Center(NewSchema(subheading...)))
	if a.multiFactor.challenge != nil {
		a.multiFactor.challenge(&challenge)
	}
	screens := []authScreen{{name: "challenge", page: challenge.page}}
	if !a.multiFactor.withoutSetup {
		setup := a.newAuthPage(brand, a.multiFactor.slug("setup"), "filament-panels::auth/multi-factor/pages/set-up-required-multi-factor-authentication.title", a.multiFactorComponent("setup"))
		setup.Header.Schema(Center(NewSchema(NewText(translated("filament-panels::auth/multi-factor/pages/set-up-required-multi-factor-authentication.subheading")))))
		if a.multiFactor.setup != nil {
			a.multiFactor.setup(&setup)
		}
		screens = append(screens, authScreen{name: "setup", page: setup.page})
	}

	return screens
}
