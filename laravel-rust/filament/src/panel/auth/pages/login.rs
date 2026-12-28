use std::sync::Arc;

use laravel::auth::{Auth, Authenticatable};
use laravel::axum::RequestPartsExt;
use laravel::hash::Password;
use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde_json::{Map, Value};

use super::{Accounts, AuthPage, Settings, account_request, credentials, email, fields, require};
use crate::actions::Action;
use crate::forms::{Checkbox, TextInput};
use crate::panel::auth::{FORGOT, LOGIN, REGISTER};
use crate::props::Prop;
use crate::schemas::Text;
use crate::{Context, Page, Schema};

fields!(LoginFields {
    email: TextInput,
    password: TextInput,
    remember: Checkbox
});

impl Default for AuthPage<LoginFields> {
    fn default() -> Self {
        Self::new("filament-panels::auth/pages/login.title")
    }
}

pub(super) fn page<User: Authenticatable>(
    accounts: &Accounts<User>,
    panel: &Settings,
) -> Arc<Page> {
    let mut login_password = accounts
        .password("password")
        .autocomplete("current-password");
    if accounts.recipient.is_some() {
        login_password = login_password.hint_action(
            Action::new("requestPasswordReset")
                .label(Prop::translated(
                    "filament-panels::auth/pages/login.actions.request_password_reset.label",
                ))
                .link()
                .url(panel.route(FORGOT)),
        );
    }
    let subheading = if accounts.registration.is_some() {
        Schema::center((
            Text::new(Prop::translated(
                "filament-panels::auth/pages/login.actions.register.before",
            )),
            Action::new("register")
                .label(Prop::translated(
                    "filament-panels::auth/pages/login.actions.register.label",
                ))
                .link()
                .url(panel.route(REGISTER)),
        ))
    } else {
        Schema::default()
    };
    accounts.pages.login.build(
        LOGIN,
        subheading,
        LoginFields {
            email: email().autofocus(true),
            password: login_password,
            remember: Checkbox::new("remember").label(Prop::translated(
                "filament-panels::auth/pages/login.form.remember.label",
            )),
        },
        authenticate::<User>,
    )
}

async fn authenticate<User: Authenticatable>(
    context: Context,
    values: Map<String, Value>,
) -> laravel::Result<()> {
    let input: Login = credentials(values)?;
    require("password", input.password.as_str())?;
    let (accounts, mut parts) = account_request::<User>(&context);
    let auth = parts.extract::<Auth<User>>().await?;
    let Some(user) = auth
        .validate(&input.email, &input.password)
        .await?
        .filter(|user| accounts.allows(user))
    else {
        return Err(InvalidInput::new()
            .with(
                "email",
                crate::localization::get("filament-panels::auth/pages/login.messages.failed"),
            )
            .into());
    };
    if accounts
        .multi_factor
        .start_challenge(&context, &user, input.remember)
        .await?
    {
        return Ok(());
    }
    auth.login(&user)
        .with_two_factor()
        .remember(input.remember)
        .await
}

#[derive(Deserialize)]
struct Login {
    email: String,
    password: Password,
    #[serde(default)]
    remember: bool,
}
