use std::sync::Arc;

use laravel::auth::Authenticatable;
use laravel::validation::{Field, InputValue, Rule, RuleError, ValidationRule};
#[cfg(feature = "database")]
use laravel::{
    OrAbort,
    auth::Auth,
    axum::RequestPartsExt,
    hash::{Password, PasswordHash},
    model::{self, Column, FoundOrCreated, IntoCreate, Model},
    validation::InvalidInput,
};
use laravel_http::auth::Provider;
#[cfg(feature = "database")]
use serde::Deserialize;

use super::{
    Accounts, AuthPage, Settings, account_request, email, fields, login_link, user_provider,
};
#[cfg(feature = "database")]
use super::{Panel, check_new_password, credentials, require};
use crate::forms::{Form, TextInput};
use crate::panel::auth::REGISTER;
#[cfg(feature = "database")]
use crate::persistence::{ModelPersistence, Operation};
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
    configure: impl FnOnce(Form) -> Form,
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
        .build_form(REGISTER, login_link(panel), fields, configure)
}

#[cfg(feature = "database")]
impl<User: Authenticatable + Model, Tenant> Panel<User, Tenant>
where
    User::Create: IntoCreate<User>,
{
    /// Enables public registration with the model's name, email and password columns.
    /// Additional mapped fields are saved in the same transaction. Denying panel access
    /// rolls back registration; verification and sign-in run only after commit.
    #[must_use]
    pub fn registration(
        mut self,
        (name, email, password): (
            Column<User, String>,
            Column<User, String>,
            Column<User, PasswordHash>,
        ),
    ) -> Self {
        let mut mapping = ModelPersistence::<User>::new()
            .authorize_using(|context, operation| async move {
                if operation != Operation::Create
                    || context.request().user::<User>().await?.is_some()
                {
                    return Err(laravel::abort(403));
                }
                Ok(())
            })
            .after_create(|context, _| async move {
                let user = context.subject::<User>()?.or_abort(403)?;
                let (accounts, _) = account_request::<User>(&context);
                accounts.authorize(&user)
            })
            .after_save(complete_registration::<User>);

        mapping.create = Some(Arc::new(move |context, create| {
            Box::pin(async move {
                let input: Registration = credentials((*context.state().snapshot()).clone())?;
                require("name", &input.name)?;
                check_new_password(&context, &input.password)?;

                // An address may have been transformed or taken since validation.
                let address = email.eq(input.email.clone());
                let create = create
                    .set(name, input.name)
                    .set(email, input.email)
                    .set(password, input.password);
                #[expect(
                    clippy::disallowed_methods,
                    reason = "registration checks for an existing login address across tenants"
                )]
                let account = model::__first_or_create::<User>(address, User::Create::from(create));
                match account.found_or_created().await? {
                    FoundOrCreated::Created(user) => Ok(user),
                    FoundOrCreated::Found(_) => Err(InvalidInput::new()
                        .with("email", "The email has already been taken.")
                        .into()),
                }
            })
        }));
        self.account_pages_mut().registration =
            Some(Arc::new(move |form| form.persistence(mapping.clone())));
        self
    }
}

#[cfg(feature = "database")]
#[derive(Deserialize)]
struct Registration {
    name: String,
    email: String,
    password: Password,
}

#[cfg(feature = "database")]
async fn complete_registration<User: Authenticatable>(context: Context) -> laravel::Result<()> {
    let user = context.subject::<User>()?.or_abort(403)?;
    let (accounts, mut parts) = account_request::<User>(&context);
    let auth = parts.extract::<Auth<User>>().await?;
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
