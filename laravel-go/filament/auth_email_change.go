package filament

import (
	"cmp"
	"context"
	"crypto/sha256"
	"database/sql"
	"errors"
	"fmt"
	"net/http"
	"reflect"
	"strings"
	"time"

	"go.laravel.com/auth"
	"go.laravel.com/cache"
	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/mail"
	"go.laravel.com/middleware"
	"go.laravel.com/model"
	"go.laravel.com/routing"
	"go.laravel.com/urls"
	"go.laravel.com/web"
)

// EmailChangeVerified is dispatched after a confirmed address change commits.
type EmailChangeVerified[U any] struct {
	User          U
	PreviousEmail string
}

// VerifyEmailChange is queued for the proposed email address.
type VerifyEmailChange struct{ URL string }

// Build renders the confirmation link as plain text.
func (m VerifyEmailChange) Build(context.Context) mail.Message {
	return mail.Message{Subject: "Confirm your new email address", Text: "Confirm your email address change within 60 minutes:\n\n" + m.URL}
}

// NoticeOfEmailChangeRequest is queued for the current email address.
type NoticeOfEmailChangeRequest struct{ NewEmail, URL string }

// Build renders the proposed address and cancellation link as plain text.
func (m NoticeOfEmailChangeRequest) Build(context.Context) mail.Message {
	return mail.Message{Subject: "Email address change requested", Text: "A change to " + m.NewEmail + " was requested. To block the change, follow this link within 60 minutes:\n\n" + m.URL}
}

// EmailChangeVerification keeps the current address until the new one is confirmed.
// A callback receives the current account as its subject.
func (p *Panel) EmailChangeVerification[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.emailChangeVerification = new(NewProp[bool](condition))

	return p
}

// EmailChangeVerification decides which users must confirm an address change.
// Call before [PanelLogin.CanAccessPanel] for a per-user decision.
func (a *PanelLogin[U]) EmailChangeVerification[V bool | func(*U) bool](condition V) *PanelLogin[U] {
	switch decision := any(condition).(type) {
	case bool:
		a.Panel.EmailChangeVerification(decision)
	case func(*U) bool:
		if decision == nil {
			a.emailChangeVerification = nil

			return a
		}
		a.Panel.EmailChangeVerification(func(ctx *Context) (bool, error) {
			user, err := ctx.Subject[U]()
			if err != nil {
				return false, err
			}

			return decision(user), nil
		})
	}

	return a
}

// EmailChangeVerificationRoutePrefix sets the path before the verification slug.
func (p *Panel) EmailChangeVerificationRoutePrefix(prefix string) *Panel {
	p.emailChangePrefix = strings.Trim(prefix, "/")

	return p
}

// EmailChangeVerificationRouteSlug sets the slug for confirmation and block links.
func (p *Panel) EmailChangeVerificationRouteSlug(slug string) *Panel {
	p.emailChangeSlug = strings.Trim(slug, "/")

	return p
}

func (p *Panel) hasEmailChangeRoutes() bool {
	if p.emailChangeVerification == nil {
		return false
	}
	enabled, fixed := p.emailChangeVerification.Value()

	return enabled || !fixed
}

func (p *Panel) emailChangeRoute() string {
	return "filament." + p.id + ".auth.email-change-verification."
}

func (a *PanelLogin[U]) registerEmailChangeRoutes(route *routing.Router) {
	path := a.authURL(strings.Trim(a.emailChangePrefix+"/"+a.emailChangeSlug, "/") + "/{id}/{token}")
	for name, suffix := range map[string]string{"verify": "", "block-verification": "/block"} {
		route.Get(path+suffix, func(r *web.Request) *web.Response {
			return a.resolveEmailChange(r, name == "block-verification")
		}).Name(a.emailChangeRoute()+name).Middleware(middleware.ValidateSignature{}, authThrottle(name))
	}
}

const emailChangeVersionTTL = 2 * time.Hour

type pendingEmailChange struct {
	Version                        uint64
	Token, PreviousEmail, NewEmail string
}

// One account has one pending change, even when several panels use the same table.
func emailChangeKey[U any](user *U) string {
	table := db.TableName(reflect.TypeFor[U]().Name())
	if named, ok := any(user).(interface{ TableName() string }); ok {
		table = named.TableName()
	}

	return fmt.Sprintf("filament:auth:email_change:%x", sha256.Sum256([]byte(table+"\x00"+persistenceKey(user))))
}

// The account row lock orders reservations. Keep the sequence separate from
// the committed change: a rollback can leave a gap but must not cancel a link.
func reserveEmailChangeVersion(ctx context.Context, key string) (uint64, error) {
	sequence, _, err := cache.Get[uint64](ctx, key+":sequence")
	if err != nil {
		return 0, err
	}
	committed, _, err := cache.Get[pendingEmailChange](ctx, key)
	if err != nil {
		return 0, err
	}
	version := max(sequence, committed.Version) + 1

	return version, cache.Put(ctx, key+":sequence", version, emailChangeVersionTTL)
}

// Commit callbacks may run out of order. Direct edits and consumed requests
// retain only their version so a delayed callback cannot revive an older link.
func publishEmailChange[U any](ctx context.Context, user *U, pending pendingEmailChange) (bool, error) {
	key := emailChangeKey(user)
	published := false
	err := cache.Lock(key+":lock", time.Minute).BlockRun(ctx, 5*time.Second, func(ctx context.Context) error {
		committed, _, err := cache.Get[pendingEmailChange](ctx, key)
		if err != nil || committed.Version >= pending.Version {
			return err
		}
		// tenantquery:allow model.Find: A change on another panel may have already updated this global account.
		account, err := model.Find[U](db.Writer(ctx), persistenceKey(user))
		if err != nil && !errors.Is(err, sql.ErrNoRows) {
			return err
		}
		expected := cmp.Or(pending.PreviousEmail, accountString(user, "Email"))
		published = err == nil && accountString(&account, "Email") == expected
		if !published {
			pending = pendingEmailChange{Version: pending.Version}
		}

		return cache.Put(ctx, key, pending, emailChangeVersionTTL)
	})

	return published, err
}

func (a *PanelLogin[U]) sendEmailChange(ctx context.Context, user *U, pending pendingEmailChange) error {
	params := urls.Params{"id": persistenceKey(user), "token": pending.Token}
	expires := date.Now(ctx).Add(time.Hour)
	verify, err := urls.TemporarySignedRouteUntil(ctx, a.emailChangeRoute()+"verify", expires, params)
	if err != nil {
		return err
	}
	block, err := urls.TemporarySignedRouteUntil(ctx, a.emailChangeRoute()+"block-verification", expires, params)
	if err != nil {
		return err
	}
	previous := any(user).(mail.Recipient).MailAddress()
	if err := mail.To(previous).Queue(ctx, NoticeOfEmailChangeRequest{NewEmail: pending.NewEmail, URL: block}); err != nil {
		return err
	}

	return mail.To(mail.Addr(pending.NewEmail, previous.Name)).Queue(ctx, VerifyEmailChange{URL: verify})
}

func emailChangeStaleNotification() *Notification {
	return NewNotification().Title("This email change is no longer pending.").Danger()
}

func emailChangeUnavailableNotification() *Notification {
	return NewNotification().
		Title("That email address is no longer available.").
		Body("It was claimed by another account while your verification link was outstanding.").
		Danger()
}

var errEmailChangeRejected = errors.New("filament: the requested address was not saved")

func emailTaken[U any](ctx context.Context, email string, lock bool) (bool, error) {
	key, err := model.KeyField(reflect.TypeFor[U]())
	if err != nil {
		return false, err
	}
	// tenantquery:allow model.Query: Login addresses must be unique across all tenants.
	query := model.Query[U]().Where("email", "=", email).Where(keyColumn[U](key), "!=", auth.ID(ctx))
	if lock {
		// A locking read sees addresses claimed after validation even in a MySQL transaction.
		query = query.SharedLock()
	}

	return query.Exists(db.Writer(ctx))
}

func isEmailConflict[U any](ctx context.Context, email string, err error) bool {
	if !db.IsUniqueViolation(err) {
		return false
	}
	taken, lookupErr := emailTaken[U](ctx, email, true)

	return lookupErr == nil && taken
}

func (a *PanelLogin[U]) resolveEmailChange(r *web.Request, block bool) *web.Response {
	if auth.ID(r) != r.PathValue("id") {
		return web.Abort(http.StatusForbidden)
	}
	key := emailChangeKey(auth.User[U](r))
	notification := emailChangeStaleNotification()
	_, err := cache.Lock(key+":lock", time.Minute).Run(a.withMemo(r, nil), func(ctx context.Context) error {
		pending, found, err := cache.Get[pendingEmailChange](ctx, key)
		if err != nil || !found || pending.Token != r.PathValue("token") {
			return err
		}
		// Consume only the matching request, before either outcome can win.
		if err := cache.Put(ctx, key, pendingEmailChange{Version: pending.Version}, emailChangeVersionTTL); err != nil {
			return err
		}

		err = db.Transaction(ctx, func(ctx context.Context) error {
			account, err := a.lockedAccount(ctx)
			if err != nil {
				return err
			}
			verify, err := a.emailChangeVerification.Resolve(recordContext(newContext(ctx, nil), account))
			if err != nil {
				return err
			}
			if !verify {
				return auth.Deny("Forbidden")
			}
			if accountString(account, "Email") != pending.PreviousEmail || pending.PreviousEmail == pending.NewEmail {
				return nil
			}
			if block {
				notification = NewNotification().
					Title("Email address change blocked").
					Body("You have successfully blocked an email address change attempt to " + pending.NewEmail + ". If you did not make the original request, please contact us immediately.").
					Success().
					Persistent(true)

				return nil
			}
			taken, err := emailTaken[U](ctx, pending.NewEmail, false)
			if err != nil {
				return err
			}
			if taken {
				notification = emailChangeUnavailableNotification()

				return nil
			}
			values := verificationValues(ctx, account, true)
			values["email"] = pending.NewEmail
			// tenantquery:allow model.Update: The confirmation changes the signed-in user's locked account across all panels.
			if err := model.Update(ctx, account, values); err != nil {
				return err
			}
			// tenantquery:allow model.Find: Verify that the global account stored the new login address before dispatching the event.
			updated, err := model.Find[U](ctx, auth.ID(ctx))
			if err != nil {
				return err
			}
			verified, supported := emailVerified(&updated)
			if accountString(&updated, "Email") != pending.NewEmail || supported && !verified {
				return errEmailChangeRejected
			}
			notification = NewNotification().
				Title("Email address changed").
				Body("Your email address has been successfully changed to " + pending.NewEmail + ".").
				Success()

			return db.AfterCommit(ctx, func(ctx context.Context) error {
				return event.Dispatch(ctx, EmailChangeVerified[U]{User: updated, PreviousEmail: pending.PreviousEmail})
			})
		})
		if isEmailConflict[U](ctx, pending.NewEmail, err) {
			notification = emailChangeUnavailableNotification()

			return nil
		}

		return err
	})
	switch {
	case errors.Is(err, errEmailChangeRejected):
		notification = NewNotification().
			Title("Email address could not be changed").
			Body("The email change could not be completed. Please try changing your email address again.").
			Danger()
	case err != nil:
		return web.Fail(err)
	}
	if err := notification.Send(r); err != nil {
		return web.Fail(err)
	}

	return web.Redirect(a.authURL("profile"))
}

func verificationValues[U any](ctx context.Context, user *U, verified bool) db.Values {
	if _, supported := emailVerified(user); !supported {
		return db.Values{}
	}
	if reflect.ValueOf(user).Elem().FieldByName("EmailVerified").Kind() == reflect.Bool {
		return db.Values{"email_verified": verified}
	}
	if verified {
		return db.Values{"email_verified_at": date.Now(ctx)}
	}

	return db.Values{"email_verified_at": nil}
}
