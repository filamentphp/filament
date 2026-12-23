mod email_verification_prompt;
mod login;
#[cfg(feature = "database")]
mod profile;
mod registration;
mod request_password_reset;
mod reset_password;

use std::fmt;
use std::sync::Arc;

use laravel::auth::Authenticatable;
use laravel::axum::http::request::Parts;
use laravel::hash::Password;
use laravel::validation::{InvalidInput, Rule};
use laravel_http::auth::{Provider, Registry, services};
use laravel_http::validation::typed;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value};

use super::{Accounts, LOGIN, Panel, ResolvedPages, Settings};
use crate::actions::Action;
use crate::forms::{Form, TextInput};
use crate::props::Prop;
use crate::schemas::{Center, Component, Section, SimpleHeader, Text};
use crate::{Context, Page, Schema, Width};
pub use login::LoginFields;
#[cfg(feature = "database")]
pub use profile::{ProfileColumns, ProfileFields};
pub use registration::RegistrationFields;
pub use request_password_reset::RequestPasswordResetFields;
pub use reset_password::ResetPasswordFields;

type Content<Body> = dyn Fn(SimpleHeader, Body, Text) -> Schema + Send + Sync;

/// The content of an account page. To replace registration or profile updates with `submit_using()`,
/// remove its model mapping with `without_persistence()` first.
#[derive(Clone)]
pub struct AuthPage<Fields, Body = Form> {
    title: String,
    header: Arc<dyn Fn(SimpleHeader) -> SimpleHeader + Send + Sync>,
    form: Arc<dyn Fn(Fields) -> Schema + Send + Sync>,
    submit_action_label: Option<Prop<String>>,
    form_content_component: Arc<dyn Fn(Form) -> Form + Send + Sync>,
    content: Option<Arc<Content<Body>>>,
    pub(in crate::panel) simple: bool,
    #[cfg(feature = "database")]
    redirect_url: Option<Prop<String>>,
}

impl<Fields: Into<Schema> + 'static, Body: Into<Component> + 'static> AuthPage<Fields, Body> {
    pub(in crate::panel) fn new(title: &str) -> Self {
        Self {
            title: title.to_owned(),
            header: Arc::new(|header| header),
            form: Arc::new(Into::into),
            submit_action_label: None,
            form_content_component: Arc::new(|form| form),
            content: None,
            simple: true,
            #[cfg(feature = "database")]
            redirect_url: None,
        }
    }

    /// Sets the browser title and default heading. Login and registration also use it
    /// as their default submit label.
    #[must_use]
    pub fn title(mut self, title: impl Into<String>) -> Self {
        self.title = title.into();
        self
    }

    /// Customizes the default header, including its logo and subheading schema.
    #[must_use]
    pub fn header(
        mut self,
        configure: impl Fn(SimpleHeader) -> SimpleHeader + Send + Sync + 'static,
    ) -> Self {
        self.header = Arc::new(configure);
        self
    }

    /// Arranges the header, form or resend action, and status text instead of placing them in a
    /// centered section. The status text stays hidden when there is no message.
    #[must_use]
    pub fn content<S: Into<Schema>>(
        mut self,
        configure: impl Fn(SimpleHeader, Body, Text) -> S + Send + Sync + 'static,
    ) -> Self {
        self.content = Some(Arc::new(move |header, body, status| {
            configure(header, body, status).into()
        }));
        self
    }

    fn page(&self, slug: &str, subheading: Schema, body: impl FnOnce(String) -> Body) -> Arc<Page> {
        let page = if self.simple {
            Page::simple(slug)
        } else {
            Page::new(slug)
        }
        .title(self.title.clone());
        let title = page.title_text();
        let header = SimpleHeader::new(title.clone())
            .logo(|context: Context| async move { Ok(context.panel.brand_name()) })
            .schema(subheading);
        let status = Text::new(|context: Context| async move { status_message(&context) })
            .visible(|context: Context| async move { Ok(!status_message(&context)?.is_empty()) })
            .extra_attributes([("role", "status")]);
        let header = (self.header)(header);
        let body = body(title);
        let schema = match &self.content {
            Some(content) => content(header, body, status),
            None if !self.simple => Schema::new([Section::new("").schema((body, status))]),
            None => {
                Schema::new([Center::new()
                    .max_width(Width::Medium)
                    .schema([Section::new("")
                        .extra_attributes([("class", "fi-simple-page-card")])
                        .schema((header, body, status))])])
            }
        };
        Arc::new(page.content(schema))
    }
}

impl<Fields: Into<Schema> + 'static> AuthPage<Fields> {
    /// Builds the form schema from this page's default fields. Return the fields to
    /// keep their original order, or a new schema to rearrange or omit them.
    #[must_use]
    pub fn form<S: Into<Schema>>(
        mut self,
        configure: impl Fn(Fields) -> S + Send + Sync + 'static,
    ) -> Self {
        self.form = Arc::new(move |fields| configure(fields).into());
        self
    }

    /// Sets the form's submit button label.
    #[must_use]
    pub fn submit_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.submit_action_label = Some(label.into());
        self
    }

    /// Customizes the form with its fields, submit handler and label before the
    /// default layout or `content()` places it on the page.
    #[must_use]
    pub fn form_content_component(
        mut self,
        configure: impl Fn(Form) -> Form + Send + Sync + 'static,
    ) -> Self {
        self.form_content_component = Arc::new(configure);
        self
    }

    fn build<Fut>(
        &self,
        slug: &str,
        subheading: Schema,
        fields: Fields,
        submit: impl Fn(Context, Map<String, Value>) -> Fut + Send + Sync + 'static,
    ) -> Arc<Page>
    where
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.build_form(slug, subheading, fields, |form| form.submit_using(submit))
    }

    pub(in crate::panel) fn build_form(
        &self,
        slug: &str,
        subheading: Schema,
        fields: Fields,
        configure: impl FnOnce(Form) -> Form,
    ) -> Arc<Page> {
        self.page(slug, subheading, |title| {
            let form = Form::new("form")
                .submit_directly(true)
                .schema((self.form)(fields))
                .submit_action_label(
                    self.submit_action_label
                        .clone()
                        .unwrap_or_else(|| title.into()),
                );

            (self.form_content_component)(configure(form))
        })
    }
}

impl<Fields, Body> fmt::Debug for AuthPage<Fields, Body> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("AuthPage")
            .field("title", &self.title)
            .finish_non_exhaustive()
    }
}

fn status_message(context: &Context) -> laravel::Result<String> {
    Ok(context
        .request()
        .session()?
        .get(&format!("filament.{}.status", context.panel.id))
        .unwrap_or_default())
}

macro_rules! fields {
    ($name:ident { $($field:ident: $kind:ty),+ }) => {
        #[doc = concat!("The default form components passed to `form()` on `", stringify!($name), "`.")]
        #[derive(Clone, Debug)]
        pub struct $name {
            $(#[doc = concat!("The `", stringify!($field), "` field.")]
            pub $field: $kind,)+
        }

        impl $name {
            $(#[doc = concat!("Customizes `", stringify!($field), "` without replacing the other fields.")]
            #[must_use]
            pub fn $field(mut self, configure: impl FnOnce($kind) -> $kind) -> Self {
                self.$field = configure(self.$field);
                self
            })+
        }

        impl From<$name> for Schema {
            fn from(fields: $name) -> Self {
                Self::new(($(fields.$field,)+))
            }
        }
    };
}
pub(in crate::panel) use fields;

#[derive(Clone, Default)]
pub(super) struct Pages {
    login: AuthPage<LoginFields>,
    #[cfg(feature = "database")]
    profile: AuthPage<ProfileFields>,
    registration: AuthPage<RegistrationFields>,
    request_password_reset: AuthPage<RequestPasswordResetFields>,
    reset_password: AuthPage<ResetPasswordFields>,
    email_verification_prompt: AuthPage<Schema, Action>,
}

impl<User: Authenticatable, Tenant> Panel<User, Tenant> {
    /// Customizes the page enabled by `login()`.
    #[must_use]
    pub fn login_page(
        mut self,
        configure: impl FnOnce(AuthPage<LoginFields>) -> AuthPage<LoginFields>,
    ) -> Self {
        self.account_pages_mut().pages.login = configure(AuthPage::default());
        self
    }

    /// Customizes the page enabled by `registration()`.
    #[must_use]
    pub fn registration_page(
        mut self,
        configure: impl FnOnce(AuthPage<RegistrationFields>) -> AuthPage<RegistrationFields>,
    ) -> Self {
        self.account_pages_mut().pages.registration = configure(AuthPage::default());
        self
    }

    /// Customizes the reset link request page enabled by `password_reset()`.
    #[must_use]
    pub fn request_password_reset_page(
        mut self,
        configure: impl FnOnce(
            AuthPage<RequestPasswordResetFields>,
        ) -> AuthPage<RequestPasswordResetFields>,
    ) -> Self {
        self.account_pages_mut().pages.request_password_reset = configure(AuthPage::default());
        self
    }

    /// Customizes the new password page enabled by `password_reset()`.
    #[must_use]
    pub fn reset_password_page(
        mut self,
        configure: impl FnOnce(AuthPage<ResetPasswordFields>) -> AuthPage<ResetPasswordFields>,
    ) -> Self {
        self.account_pages_mut().pages.reset_password = configure(AuthPage::default());
        self
    }

    /// Customizes the prompt enabled by `email_verification()`, including its resend action.
    #[must_use]
    pub fn email_verification_page(
        mut self,
        configure: impl FnOnce(AuthPage<Schema, Action>) -> AuthPage<Schema, Action>,
    ) -> Self {
        self.account_pages_mut().pages.email_verification_prompt = configure(AuthPage::default());
        self
    }
}

impl<User: Authenticatable> Accounts<User> {
    fn password(&self, name: &str) -> TextInput {
        TextInput::new(name)
            .password()
            .revealable(self.revealable_passwords.clone())
            .autocomplete("new-password")
            .required(true)
    }

    fn new_password(&self) -> TextInput {
        self.password("password").rule(Rule::password()).confirmed()
    }

    fn password_confirmation(&self) -> TextInput {
        self.password("password_confirmation")
            .label("Confirm password")
            .submitted(false)
    }

    pub(super) fn build_pages(&self, panel: &Settings) -> ResolvedPages {
        let mut pages = Vec::new();
        if let Some(profile) = &self.profile {
            pages.push((profile.page)(self, panel));
        }
        if !self.login {
            return pages;
        }
        pages.push(login::page(self, panel));
        if let Some(configure) = self.registration.as_deref() {
            pages.push(registration::page(self, panel, configure));
        }
        if self.recipient.is_some() {
            pages.push(request_password_reset::page(self, panel));
            pages.push(reset_password::page(self, panel));
        }
        if self.verification.is_some() {
            pages.push(email_verification_prompt::page(self));
        }
        pages
    }
}

fn login_link(panel: &Settings) -> Schema {
    Schema::center(
        Action::new("login")
            .label("Back to login")
            .link()
            .url(panel.route(LOGIN)),
    )
}

fn email() -> TextInput {
    TextInput::new("email")
        .label("Email address")
        .email()
        .autocomplete("email")
        .required(true)
}

// The cached forms must not capture their owning accounts or a request.
#[derive(Clone)]
pub(super) struct AccountRequest<User> {
    pub(super) accounts: Arc<Accounts<User>>,
    pub(super) parts: Parts,
}

fn account_request<User: Authenticatable>(context: &Context) -> (&Arc<Accounts<User>>, Parts) {
    let request = context
        .request()
        .extension::<AccountRequest<User>>()
        .expect("account route");
    (&request.accounts, request.parts.clone())
}

async fn user_provider<User: Authenticatable>(
    parts: &Parts,
) -> laravel::Result<Arc<dyn Provider<User>>> {
    let services = services(&parts.extensions)?;
    let definition = services.resolve::<Registry>().await?.definition::<User>()?;
    (definition.provider)(services).await
}

pub(in crate::panel) fn flash_status(context: &Context, message: &str) -> laravel::Result<()> {
    context
        .request()
        .session()?
        .flash(&format!("filament.{}.status", context.panel.id), message);
    Ok(())
}

/// A replacement schema can omit fields or transform them to a different type.
fn credentials<T: DeserializeOwned>(values: Map<String, Value>) -> laravel::Result<T> {
    if let Some(Value::String(email)) = values.get("email") {
        require("email", email)?;
    }
    Ok(typed::deserialize(&Value::Object(values).into())?)
}

fn require(name: &str, value: &str) -> laravel::Result<()> {
    if value.trim().is_empty() {
        return Err(InvalidInput::new()
            .with(name, format!("The {name} field is required."))
            .into());
    }
    Ok(())
}

fn check_new_password(context: &Context, password: &Password) -> laravel::Result<()> {
    // The broker and hasher must receive the password confirmed before field transforms.
    require("password", password.as_str())?;
    if context.request().parse::<NewPassword>()?.password != *password {
        return Err(InvalidInput::new()
            .with("password", "The password must be submitted unchanged.")
            .into());
    }
    Ok(())
}

#[laravel::input]
pub(super) struct EmailInput {
    pub(super) email: String,
}

#[laravel::input]
struct NewPassword {
    password: Password,
}
