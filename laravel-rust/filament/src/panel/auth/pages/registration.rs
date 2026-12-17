use std::sync::Arc;

use laravel::auth::{Auth, Authenticatable};
use laravel::axum::RequestPartsExt;
#[cfg(feature = "database")]
use laravel::db;
#[cfg(feature = "database")]
use laravel::validation::InvalidInput;
use laravel::validation::{Field, InputValue, Rule, RuleError, ValidationRule};
use laravel_http::auth::Provider;
use serde_json::{Map, Value};

use super::{
    Accounts, AuthPage, Settings, account_request, check_new_password, credentials, email, fields,
    login_link, require, user_provider,
};
use crate::forms::TextInput;
use crate::panel::auth::{REGISTER, Registration};
use crate::{Context, Page, Schema};

fields!(RegistrationFields {
    name: TextInput,
    email: TextInput,
    password: TextInput,
    password_confirmation: TextInput
});

impl Default for AuthPage<RegistrationFields> {
    fn default() -> Self {
        Self::new("Sign up")
    }
}

pub(super) fn page<User: Authenticatable>(
    accounts: &Accounts<User>,
    panel: &Settings,
) -> Arc<Page> {
    let fields = RegistrationFields {
        name: TextInput::new("name")
            .autocomplete("name")
            .required(true)
            .max_length(255)
            .autofocus(true),
        email: email()
            .max_length(255)
            .rules(|context: Context| async move {
                let (_, parts) = account_request::<User>(&context);
                let provider = user_provider::<User>(&parts).await?;
                Ok(vec![Rule::custom(UniqueEmail(provider))])
            }),
        password: accounts.new_password(),
        password_confirmation: accounts.password_confirmation(),
    };
    accounts
        .pages
        .registration
        .build(REGISTER, login_link(panel), fields, register::<User>)
}

async fn register<User: Authenticatable>(
    context: Context,
    values: Map<String, Value>,
) -> laravel::Result<()> {
    let input: Registration = credentials(values)?;
    require("name", &input.name)?;
    check_new_password(&context, &input.password)?;
    let (accounts, mut parts) = account_request::<User>(&context);
    let auth = parts.extract::<Auth<User>>().await?;
    let create = accounts.registration.as_ref().expect("registration route");
    #[cfg(feature = "database")]
    let email = input.email.clone();
    let result = create(input, Arc::clone(accounts)).await;

    // The application may have other unique columns. Check the email after rollback.
    #[cfg(feature = "database")]
    if let Err(error) = &result
        && db::is_unique_violation(error)
        && user_provider::<User>(&parts)
            .await?
            .find_for_login(&email)
            .await?
            .is_some()
    {
        return Err(InvalidInput::new()
            .with("email", "The email has already been taken.")
            .into());
    }

    let user = result?;
    if let Some(verification) = &accounts.verification
        && !(verification.verified)(&user)
    {
        (verification.send)(&mut parts, &user, &context.panel.id).await?;
    }
    auth.login(&user).await
}

struct UniqueEmail<User: Authenticatable>(Arc<dyn Provider<User>>);

impl<User: Authenticatable> ValidationRule for UniqueEmail<User> {
    async fn validate(&self, field: &Field<'_>) -> Result<(), RuleError> {
        if let Some(email) = field.value.and_then(InputValue::as_str)
            && self.0.find_for_login(email).await?.is_some()
        {
            return Err(field.reject("The :attribute has already been taken."));
        }
        Ok(())
    }
}
