package filament

import (
	"crypto/sha256"
	"encoding/base64"
	"errors"
	"fmt"
	"net/http"
	"strings"
	"time"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/date"
	"go.laravel.com/web"
)

type multiFactorAuthentication[U auth.Authenticatable] struct {
	ComponentBase[*multiFactorAuthentication[U]]
	panel *PanelLogin[U]
	mode  string
}

type multiFactorArguments struct {
	Operation string `json:"operation"`
	Provider  string `json:"provider"`
	Proof     string `json:"proof,omitempty"`
	Password  string `json:"password,omitempty"`
	Code      string `json:"code,omitempty"`
}

type pendingMultiFactorSetup struct {
	Provider, Fingerprint string
	Secret                [sha256.Size]byte
	Expires               int64
}

func (a *PanelLogin[U]) multiFactorComponent(mode string) Component {
	component := &multiFactorAuthentication[U]{panel: a, mode: mode}
	component.ComponentBase = NewComponentBase(component)

	return component.Key("multiFactorAuthentication")
}

func (*multiFactorAuthentication[U]) Node() Node { return Node{Type: "multi-factor-authentication"} }

func (m *multiFactorAuthentication[U]) Render(ctx *Context) (Node, error) {
	state, err := m.panel.multiFactorRequest(ctx.Request(), m.mode)
	if err != nil {
		return Node{}, err
	}
	methods := make([]map[string]any, 0, len(state.order))
	for _, enabled := range []bool{true, false} {
		if !enabled && m.mode == "challenge" {
			break
		}
		for _, id := range state.order {
			if state.enabled[id] == enabled {
				provider := map[string]any{"id": id, "enabled": enabled}
				if m.mode == "profile" && enabled && !state.canManage("disable", id) {
					provider["canDisable"] = false
				}
				methods = append(methods, provider)
			}
		}
	}
	revealable, err := m.panel.revealablePasswords.Resolve(ctx)
	if err != nil {
		return Node{}, err
	}
	app := state.appAuthentication
	node := m.Node()
	node.Props = map[string]any{
		"mode": m.mode, "providers": methods,
		"revealablePasswords":      revealable,
		"recoverable":              app != nil && app.recoverable,
		"regenerableRecoveryCodes": app != nil && app.regenerable,
	}

	return node, nil
}

func (m *multiFactorAuthentication[U]) Methods() map[string]Method {
	return map[string]Method{"authenticate": NewWriteMethod(m.authenticate)}
}

func (m *multiFactorAuthentication[U]) authenticate(ctx *Context, input multiFactorArguments) (map[string]any, error) {
	r := ctx.Request()
	state, err := m.panel.multiFactorRequest(r, m.mode)
	if err != nil {
		return nil, err
	}
	if err := throttleAccount(r, fmt.Sprintf("filament.auth.multiFactor|%T|%s", state.user, (*state.user).AuthIdentifier()), 6); err != nil {
		return nil, err
	}
	input.Code = strings.TrimSpace(input.Code)
	setupKey := m.panel.sessionKey("multiFactor.setup")
	setup, exists := r.Session().Value[pendingMultiFactorSetup](setupKey)
	pending := exists && setup.Provider == input.Provider && setup.Expires > date.Now(r).Unix() && setup.Fingerprint == state.fingerprint()
	if input.Operation == "send" || input.Operation == "resend" {
		if input.Provider != "email" || state.emailAuthentication == nil || !state.enabled["email"] && !(pending && input.Operation == "resend") {
			return nil, state.forbidden()
		}

		return map[string]any{}, state.sendEmailCode(input.Operation == "resend")
	}
	if m.mode == "challenge" {
		if input.Operation != "challenge" {
			return nil, state.forbidden()
		}

		return state.completeChallenge(input.Provider, input.Code)
	}
	if input.Operation == "confirm" {
		if !pending || state.enabled[input.Provider] {
			return nil, state.forbidden()
		}

		return state.confirm(setupKey, setup, input.Code, m.mode)
	}

	return state.manage(setupKey, input)
}

func (s *multiFactorState[U]) sendEmailCode(resend bool) error {
	if err := s.emailAuthentication.Send(s.request, s.user); err != nil {
		return err
	}
	title := "filament-panels::auth/multi-factor/email/provider.login_form.code.notifications.sent.title"
	if resend {
		title = "filament-panels::auth/multi-factor/email/provider.login_form.code.actions.resend.notifications.resent.title"
	}

	return NewNotification().Title(localization.Get(s.request, title)).Success().Send(s.request)
}

func (s *multiFactorState[U]) invalidCode(method string) error {
	if method == "recovery" {
		return accountError("code", localization.Get(s.request, "filament-panels::auth/multi-factor/app/provider.login_form.recovery_code.messages.invalid"))
	}

	return accountError("code", localization.Get(s.request, "filament-panels::auth/multi-factor/app/provider.login_form.code.messages.invalid"))
}

func (s *multiFactorState[U]) missingCode(method string) error {
	if method == "recovery" {
		return accountError("code", localization.Get(s.request, "filament-panels::auth/multi-factor/app/provider.login_form.recovery_code.messages.required"))
	}

	return accountError("code", localization.Get(s.request, "filament-panels::auth/multi-factor/app/provider.login_form.code.messages.required"))
}

func (s *multiFactorState[U]) codeError(method string, err error) error {
	if _, ok := errors.AsType[*web.InputError](err); ok && web.StatusOf(err) == http.StatusUnprocessableEntity {
		return s.invalidCode(method)
	}

	return err
}

func (s *multiFactorState[U]) verify(method, code string) error {
	if !s.accepts(method) {
		if method == "recovery" && s.accepts("app") {
			return s.invalidCode(method)
		}

		return s.forbidden()
	}
	if code == "" {
		return s.missingCode(method)
	}
	id, fingerprint := (*s.user).AuthIdentifier(), s.fingerprint()
	if method == "email" {
		if err := s.verifyEmailCode(code); err != nil {
			return err
		}
	} else {
		// Laravel accepts either kind of code in the same verifier. Do not let a
		// recovery code masquerade as a six-digit authenticator code.
		if (method == "app") != (len(code) == 6) {
			return s.invalidCode(method)
		}
		if _, err := s.appAuthentication.verify(s.request, s.user, code); err != nil {
			return s.codeError(method, err)
		}
	}
	// A verifier can change the account or its eligibility. Recheck both
	// before issuing a session, a remember cookie or changing credentials.
	if err := s.reload(id); err != nil {
		return err
	}
	if fingerprint != s.fingerprint() || !s.accepts(method) {
		return s.forbidden()
	}

	return nil
}

func (s *multiFactorState[U]) verifyEmailCode(code string) error {
	valid, err := s.emailAuthentication.Verify(s.request, s.user, code)
	if err != nil {
		return err
	}
	if !valid {
		return s.invalidCode("email")
	}

	return nil
}

func (s *multiFactorState[U]) completeChallenge(method, code string) (map[string]any, error) {
	r := s.request
	if err := s.verify(method, code); err != nil {
		return nil, err
	}
	if s.login != nil {
		if err := auth.Login(r, s.user, s.login.Remember); err != nil {
			return nil, err
		}
	}
	r.Session().Forget(multiFactorLoginKey)
	s.rememberProof(method)
	url, err := s.loginDestination(r, s.user)

	return map[string]any{"redirectUrl": url}, err
}

func (s *multiFactorState[U]) canManage(operation, provider string) bool {
	switch operation {
	case "begin":
		return !s.enabled[provider] && (provider == "app" && s.appAuthentication != nil || provider == "email" && s.emailAuthentication != nil)
	case "disable":
		// Removing the last method allows setup. Leaving only methods this
		// panel doesn't accept would lock the user out instead.
		switch provider {
		case "app":
			return s.accepts("app") && (!s.enabled["email"] || s.accepts("email"))
		case "email":
			return s.accepts("email") && (!s.enabled["app"] || s.accepts("app"))
		}
	case "regenerate":
		return provider == "app" && s.accepts("recovery") && s.appAuthentication.regenerable
	}

	return false
}

func (s *multiFactorState[U]) manage(setupKey string, input multiFactorArguments) (map[string]any, error) {
	r := s.request
	if !s.canManage(input.Operation, input.Provider) {
		return nil, s.forbidden()
	}
	if s.enabled["app"] || s.enabled["email"] {
		if err := s.verify(input.Proof, input.Code); err != nil {
			return nil, err
		}
		if s.needsEmailVerification() || !s.canManage(input.Operation, input.Provider) {
			return nil, s.forbidden()
		}
	} else if input.Password == "" || !auth.CheckPassword(r, input.Password) {
		return nil, accountError("password", localization.Get(r, "filament-panels::auth/validation.current_password"))
	}
	if input.Operation == "begin" {
		return s.begin(setupKey, input.Provider)
	}
	if input.Provider == "app" && input.Proof != "email" {
		// VerifyTwoFactor returns updated credentials without refreshing the
		// guard. Its next conditional write must use the consumed code set.
		if err := auth.Login(r, s.user, false); err != nil {
			return nil, err
		}
		s.rememberProof(input.Proof)
	}
	if input.Operation == "regenerate" {
		if err := auth.RegenerateRecoveryCodes(r); err != nil {
			return nil, err
		}

		return map[string]any{"recoveryCodes": any(*auth.User[U](r)).(auth.TwoFactorAuthenticatable).TwoFactorCredentials().RecoveryCodes()}, nil
	}
	if input.Provider == "app" {
		if err := auth.DisableTwoFactor(r); err != nil {
			return nil, err
		}
		s.user = auth.User[U](r)
	} else if err := s.emailAuthentication.Disable(r, s.user); err != nil {
		return nil, err
	} else if err := s.reload(auth.ID(r)); err != nil {
		return nil, err
	} else if s.enabled["email"] {
		return nil, s.forbidden()
	}
	r.Session().Forget(setupKey)
	r.Session().Forget(multiFactorProofKey)
	s.enabled[input.Provider] = false
	target, err := s.requiredScreen()
	if err != nil {
		return nil, err
	}
	if target != "" {
		return map[string]any{"redirectUrl": s.multiFactorURL(target)}, nil
	}

	return map[string]any{}, nil
}

func (s *multiFactorState[U]) begin(setupKey, provider string) (map[string]any, error) {
	r := s.request
	setup := pendingMultiFactorSetup{Provider: provider, Fingerprint: s.fingerprint(), Expires: date.Now(r).Add(5 * time.Minute).Unix()}
	result := map[string]any{}
	if provider == "app" {
		// Cancel a previous unconfirmed pairing before issuing a new key.
		if err := auth.DisableTwoFactor(r); err != nil {
			return nil, err
		}
		if err := auth.EnableTwoFactor(r); err != nil {
			return nil, err
		}
		pairing, err := auth.PendingTwoFactorSetup(r)
		if err != nil {
			return nil, err
		}
		if pairing == nil {
			return nil, s.forbidden()
		}
		svg, err := pairing.QRCodeSVG()
		if err != nil {
			return nil, err
		}
		setup.Secret = sha256.Sum256([]byte(pairing.Secret()))
		result["secret"] = pairing.Secret()
		result["qrCode"] = "data:image/svg+xml;base64," + base64.StdEncoding.EncodeToString([]byte(svg))
	} else if err := s.sendEmailCode(false); err != nil {
		return nil, err
	}
	r.Session().Put(setupKey, setup)

	return result, nil
}

func (s *multiFactorState[U]) needsEmailVerification() bool {
	verified, _ := emailVerified(s.user)

	return s.verification && !verified && s.verificationRequired(s.user)
}

func (s *multiFactorState[U]) reloadForSetup(id string) error {
	if err := s.reload(id); err != nil {
		return err
	}
	if s.needsEmailVerification() {
		return s.forbidden()
	}

	return nil
}

func (s *multiFactorState[U]) confirm(setupKey string, setup pendingMultiFactorSetup, code, mode string) (map[string]any, error) {
	r := s.request
	id := auth.ID(r)
	if code == "" {
		return nil, s.missingCode(setup.Provider)
	}
	result := map[string]any{}
	switch setup.Provider {
	case "app":
		pairing, err := auth.PendingTwoFactorSetup(r)
		if err != nil {
			return nil, err
		}
		if s.appAuthentication == nil || pairing == nil || setup.Secret != sha256.Sum256([]byte(pairing.Secret())) {
			return nil, s.forbidden()
		}
		if err := auth.ConfirmTwoFactor(r, code); err != nil {
			return nil, s.codeError("app", err)
		}
	case "email":
		if s.emailAuthentication == nil {
			return nil, s.forbidden()
		}
		if err := s.verifyEmailCode(code); err != nil {
			return nil, err
		}
		if err := s.reloadForSetup(id); err != nil {
			return nil, err
		}
		if setup.Fingerprint != s.fingerprint() || !s.canManage("begin", "email") {
			return nil, s.forbidden()
		}
		if err := s.emailAuthentication.Enable(r, s.user); err != nil {
			return nil, err
		}
	default:
		return nil, s.forbidden()
	}
	r.Session().Forget(setupKey)
	if err := s.reloadForSetup(id); err != nil {
		return nil, err
	}
	if !s.accepts(setup.Provider) {
		return nil, s.forbidden()
	}
	if setup.Provider == "app" && s.accepts("recovery") {
		result["recoveryCodes"] = any(*s.user).(auth.TwoFactorAuthenticatable).TwoFactorCredentials().RecoveryCodes()
	}
	s.rememberProof(setup.Provider)
	if mode == "setup" {
		url, err := s.loginDestination(r, s.user)
		if err != nil {
			return nil, err
		}
		result["redirectUrl"] = url
	}

	return result, nil
}
