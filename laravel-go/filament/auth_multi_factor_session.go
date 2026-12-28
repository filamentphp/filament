package filament

import (
	"crypto/sha256"
	"errors"
	"fmt"
	"net/http"
	"reflect"
	"slices"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/date"
	"go.laravel.com/inertia"
	"go.laravel.com/web"
)

const (
	multiFactorLoginKey = "filament.multiFactorLogin"
	multiFactorProofKey = "filament.multiFactorProof"
)

var errPanelChallenge = errors.New("filament: pending multi-factor challenge")

type multiFactorLogin struct {
	Panel, ID, Fingerprint string
	Remember               bool
	Expires                int64
}

type multiFactorProof struct {
	Method, Fingerprint string
}

type multiFactorState[U auth.Authenticatable] struct {
	*PanelLogin[U]
	multiFactorMethods[U]
	emailAuthentication EmailCodeProvider[U]
	request             *web.Request
	user                *U
	enabled             map[string]bool
	login               *multiFactorLogin
}

func (a *PanelLogin[U]) multiFactorState(r *web.Request, user *U) (*multiFactorState[U], error) {
	methods, err := a.multiFactorMethodsFor(user)
	if err != nil {
		return nil, err
	}
	state := &multiFactorState[U]{PanelLogin: a, multiFactorMethods: methods, request: r, user: user, enabled: map[string]bool{}}
	if account, ok := any(*user).(auth.TwoFactorAuthenticatable); ok {
		state.enabled["app"] = account.TwoFactorCredentials() != nil
	}
	provider := laravel.ServicesOf[*multiFactorAccounts[U]](r).email
	if slices.Contains(methods.order, "email") {
		if provider == nil {
			return nil, location{"panel", a.id}.problem("register WithEmailCodeProvider before panels using EmailAuthentication")
		}
		state.emailAuthentication = provider
	}
	if provider != nil {
		enabled, err := provider.IsEnabled(r, user)
		if err != nil {
			return nil, err
		}
		state.enabled["email"] = enabled
	}

	return state, nil
}

func (s *multiFactorState[U]) reload(id string) error {
	user, err := auth.ModelUsers[U]{}.Find(s.request, id)
	if err != nil {
		return err
	}
	if user == nil || !s.allows(user) {
		return s.forbidden()
	}
	current, err := s.multiFactorState(s.request, user)
	if err != nil {
		return err
	}
	current.login = s.login
	*s = *current

	return nil
}

func (s *multiFactorState[U]) fingerprint() string {
	var enrolled time.Time
	if s.enabled["app"] {
		enrolled = any(*s.user).(auth.TwoFactorAuthenticatable).TwoFactorCredentials().EnabledAt()
	}
	identity := fmt.Sprintf("%q:%q:%q:%q:%q:%v:%v:%v", s.request.Session().ID(), reflect.TypeFor[U](), (*s.user).AuthIdentifier(), (*s.user).AuthPassword(), accountString(s.user, "Email"), enrolled.UnixNano(), s.enabled["app"], s.enabled["email"])

	return fmt.Sprintf("%x", sha256.Sum256([]byte(identity)))
}

func (s *multiFactorState[U]) accepts(method string) bool {
	switch method {
	case "app":
		return s.appAuthentication != nil && s.enabled["app"]
	case "recovery":
		return s.appAuthentication != nil && s.appAuthentication.recoverable && s.enabled["app"]
	case "email":
		return s.emailAuthentication != nil && s.enabled["email"]
	}

	return false
}

func (a *PanelLogin[U]) requiredMultiFactorScreen(r *web.Request, user *U) (string, error) {
	state, err := a.multiFactorState(r, user)
	if err != nil {
		return "", err
	}

	return state.requiredScreen()
}

func (s *multiFactorState[U]) requiredScreen() (string, error) {
	condition, _ := s.multiFactor.condition.(func(*U) bool)
	required := s.multiFactor.required || condition != nil && condition(s.user)
	if required && len(s.order) == 0 {
		return "", s.forbidden()
	}
	// Without panel methods Laravel still owns the native app challenge.
	// It cannot challenge an email-only account on the application's behalf.
	if !s.HasMultiFactorAuthentication() && s.enabled["app"] {
		return "", nil
	}
	if !s.enabled["app"] && !s.enabled["email"] {
		if !required {
			return "", nil
		}
		if s.multiFactor.withoutSetup {
			return "", s.forbidden()
		}

		return "setup", nil
	}
	if !s.accepts("app") && !s.accepts("email") {
		return "", s.forbidden()
	}
	proof, ok := s.request.Session().Value[multiFactorProof](multiFactorProofKey)
	if ok && auth.Check(s.request) && s.accepts(proof.Method) && proof.Fingerprint == s.fingerprint() {
		return "", nil
	}

	return "challenge", nil
}

func (s *multiFactorState[U]) rememberProof(method string) {
	s.request.Session().Put(multiFactorProofKey, multiFactorProof{Method: method, Fingerprint: s.fingerprint()})
}

func (s *multiFactorState[U]) forbidden() error {
	return auth.Deny(localization.Status(s.request, http.StatusForbidden))
}

func (s *multiFactorState[U]) startChallenge(remember bool) error {
	r := s.request
	r.Session().Regenerate()
	r.Session().Put(multiFactorLoginKey, multiFactorLogin{
		Panel: s.id, ID: (*s.user).AuthIdentifier(), Fingerprint: s.fingerprint(),
		Remember: remember, Expires: date.Now(r).Add(5 * time.Minute).Unix(),
	})

	return errPanelChallenge
}

func (a *PanelLogin[U]) challenge(r *web.Request, next web.Next) *web.Response {
	if _, err := a.multiFactorRequest(r, "challenge"); err != nil {
		return web.Fail(err)
	}
	if r.Method == http.MethodGet {
		inertia.EncryptHistory(r)
	}

	return next(r)
}

func (a *PanelLogin[U]) multiFactorRequest(r *web.Request, mode string) (*multiFactorState[U], error) {
	user := auth.User[U](r)
	login, pending := r.Session().Value[multiFactorLogin](multiFactorLoginKey)
	guest := user == nil
	if guest {
		if mode != "challenge" || !pending || login.Panel != a.id || login.Expires <= date.Now(r).Unix() {
			return nil, web.Errorf(http.StatusUnauthorized, "%s", localization.Status(r, http.StatusUnauthorized))
		}
		var err error
		user, err = auth.ModelUsers[U]{}.Find(r, login.ID)
		if err != nil {
			return nil, err
		}
		if user == nil {
			return nil, web.Errorf(http.StatusUnauthorized, "%s", localization.Status(r, http.StatusUnauthorized))
		}
	}
	if !a.allows(user) {
		return nil, auth.Deny(localization.Status(r, http.StatusForbidden))
	}
	state, err := a.multiFactorState(r, user)
	if err != nil {
		return nil, err
	}
	if guest {
		if login.Fingerprint != state.fingerprint() {
			return nil, web.Errorf(http.StatusUnauthorized, "%s", localization.Status(r, http.StatusUnauthorized))
		}
		state.login = &login
	}
	screen, err := state.requiredScreen()
	if err != nil {
		return nil, err
	}
	if screen == "" {
		screen = "profile"
	}
	if mode != screen || len(state.order) == 0 {
		return nil, state.forbidden()
	}

	return state, nil
}
