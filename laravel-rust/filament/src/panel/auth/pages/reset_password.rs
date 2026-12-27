use std::sync::Arc;

use laravel::auth::{Authenticatable, Passwords};
use laravel::axum::RequestPartsExt;
use laravel::hash::Password;
use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde_json::{Map, Value};

use super::{
    Accounts, AuthPage, Settings, account_request, check_new_password, credentials, email, fields,
    login_link, require,
};
use crate::forms::{Hidden, TextInput};
use crate::notifications::Notification;
use crate::panel::auth::{RESET, ResetLink};
use crate::props::Prop;
use crate::{Context, Page, Schema};

fields!(ResetPasswordFields {
    email: TextInput,
    password: TextInput,
    password_confirmation: TextInput,
    token: Hidden
});

impl Default for AuthPage<ResetPasswordFields> {
    fn default() -> Self {
        Self::new("Reset your password").submit_action_label("Reset password")
    }
}

pub(super) fn page<User: Authenticatable>(
    accounts: &Accounts<User>,
    panel: &Settings,
) -> Arc<Page> {
    let has_email = |context: Context| async move { Ok(!reset_email(&context).is_empty()) };
    let reset = ResetPasswordFields {
        email: email()
            .default(|context: Context| async move { Ok(reset_email(&context).to_owned()) })
            .read_only(has_email)
            .autofocus(!Prop::from(has_email)),
        password: accounts.new_password().autofocus(has_email),
        password_confirmation: accounts.password_confirmation(),
        token: Hidden::new("token")
            .default(|context: Context| async move {
                Ok(context
                    .request()
                    .extension::<ResetLink>()
                    .map_or("", |link| &link.token)
                    .into())
            })
            .required(true),
    };
    accounts
        .pages
        .reset_password
        .build(RESET, login_link(panel), reset, reset_password::<User>)
}

fn reset_email(context: &Context) -> &str {
    context
        .request()
        .extension::<ResetLink>()
        .map_or("", |link| &link.email)
}

async fn reset_password<User: Authenticatable>(
    context: Context,
    values: Map<String, Value>,
) -> laravel::Result<()> {
    let input: ResetPassword = credentials(values)?;
    require("token", &input.token)?;
    check_new_password(&context, &input.password)?;
    let (accounts, mut parts) = account_request::<User>(&context);
    let passwords = parts.extract::<Passwords<User>>().await?;
    let user = passwords
        .validate(&input.email, &input.token)
        .await?
        .ok_or_else(|| {
            InvalidInput::new().with(
                "email",
                "This password reset link is invalid or has expired.",
            )
        })?;
    accounts.authorize(&user)?;
    passwords
        .reset(&input.email, &input.token, &input.password)
        .await?;
    Notification::new()
        .title("Your password has been reset.")
        .success()
        .send(context.request())
}

#[derive(Deserialize)]
struct ResetPassword {
    token: String,
    email: String,
    password: Password,
}
