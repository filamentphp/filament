package filament

import (
	"context"

	"go.laravel.com/auth"
	"go.laravel.com/mail"
	"go.laravel.com/web"
)

// EmailVerificationPage provides the action to resend the verification link.
type EmailVerificationPage struct {
	AuthPage
	ResendAction *Action
}

func (a *PanelLogin[U]) buildEmailVerificationPage(brand string) authScreen {
	resend := NewAction("resend").Label(translated("filament-panels::auth/pages/email-verification/email-verification-prompt.actions.resend_notification.label")).
		ExtraAttributes(map[string]string{"class": "fi-simple-page-action"}).
		Action(NewWriteMethod(func(ctx *Context, _ struct{}) (any, error) {
			return nil, a.sendVerification(ctx.Request(), auth.User[U](ctx))
		})).SuccessNotificationTitle(translated("filament-panels::auth/pages/email-verification/email-verification-prompt.notifications.notification_resent.title"))
	prompt := EmailVerificationPage{
		AuthPage:     a.newAuthPage(brand, promptPath, "filament-panels::auth/pages/email-verification/email-verification-prompt.title", resend),
		ResendAction: resend,
	}
	prompt.Header.Schema(Center(NewSchema(NewText(translated("filament-panels::auth/pages/email-verification/email-verification-prompt.messages.notification_sent")))))
	if a.emailVerificationPage != nil {
		a.emailVerificationPage(&prompt)
	}

	return authScreen{name: "verifyEmail", page: prompt.page}
}

func (a *PanelLogin[U]) sendVerification(r *web.Request, user *U) error {
	return a.emailVerifier.(emailVerifier[U]).send(r, user, func(ctx context.Context, user *U, link string) error {
		link, err := a.verifyRoute.panelLink(ctx, link)
		if err != nil {
			return err
		}

		return mail.To(any(user).(mail.Recipient)).Queue(ctx, auth.VerificationEmail{URL: link})
	})
}

func (a *PanelLogin[U]) verifyEmail(r *web.Request) *web.Response {
	user, err := a.emailVerifier.(emailVerifier[U]).verify(r)
	if err != nil {
		return web.Fail(err)
	}

	return a.afterLogin(r, user)
}
