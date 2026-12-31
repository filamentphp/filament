use std::sync::Arc;

use laravel::auth::{Authenticatable, Passwords, ResetPasswordEmail};
use laravel::axum::RequestPartsExt;
use laravel::mail;
use serde_json::{Map, Value};
use url::Url;

use super::{
    Accounts, AuthPage, EmailInput, Settings, account_request, credentials, email, fields,
    login_link, user_provider,
};
use crate::forms::TextInput;
use crate::notifications::Notification;
use crate::panel::auth::{FORGOT, RESET};
use crate::props::Prop;
use crate::{Context, Page, Schema};

fields!(RequestPasswordResetFields { email: TextInput });

impl Default for AuthPage<RequestPasswordResetFields> {
    fn default() -> Self {
        Self::new("filament-panels::auth/pages/password-reset/request-password-reset.title")
            .submit_action_label(Prop::translated("filament-panels::auth/pages/password-reset/request-password-reset.form.actions.request.label"))
    }
}

pub(super) fn page<User: Authenticatable>(
    accounts: &Accounts<User>,
    panel: &Settings,
) -> Arc<Page> {
    let request = RequestPasswordResetFields {
        email: email().label(Prop::translated("filament-panels::auth/pages/password-reset/request-password-reset.form.email.label")).autofocus(true),
    };
    accounts.pages.request_password_reset.build(
        FORGOT,
        login_link(
            panel,
            "filament-panels::auth/pages/password-reset/request-password-reset.actions.login.label",
        ),
        request,
        request_password_reset::<User>,
    )
}

async fn request_password_reset<User: Authenticatable>(
    context: Context,
    values: Map<String, Value>,
) -> laravel::Result<()> {
    let input: EmailInput = credentials(values)?;
    let (accounts, mut parts) = account_request::<User>(&context);

    // The broker replaces the token before calling the mail callback. Don't invalidate
    // another panel's link when this panel denies the request.
    if user_provider::<User>(&parts)
        .await?
        .find_for_login(&input.email)
        .await?
        .is_some_and(|user| accounts.allows(&user))
    {
        let passwords = parts.extract::<Passwords<User>>().await?;
        let recipient = accounts.recipient.expect("password reset route");
        passwords
            .send_reset_link_with(&input.email, async |user, token| {
                if accounts.allows(&user) {
                    let mut url = Url::parse(&laravel::url::to(&context.panel.route(RESET)))?;
                    url.query_pairs_mut()
                        .append_pair("token", &token)
                        .append_pair("email", &input.email);
                    mail::to(recipient(&user))
                        .queue(ResetPasswordEmail {
                            url: url.into(),
                            token,
                        })
                        .await?;
                }
                Ok(())
            })
            .await?;
    }
    Notification::new()
        .title(crate::localization::get("filament-panels::auth/pages/password-reset/request-password-reset.notifications.sent.title"))
        .body(crate::localization::get("filament-panels::auth/pages/password-reset/request-password-reset.notifications.sent.body"))
        .success()
        .send(context.request()).await
}
