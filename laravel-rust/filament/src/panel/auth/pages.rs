use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Auth, Authenticatable, Passwords, ResetPasswordEmail};
use laravel::axum::RequestPartsExt;
use laravel::axum::http::request::Parts;
use laravel::hash::Password;
use laravel::mail;
use laravel::validation::{Field, InputValue, InvalidInput, Rule, RuleError, ValidationRule};
use laravel_http::auth::{Provider, Registry, services};
use laravel_http::validation::typed;
use serde::Deserialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value};
use url::Url;

use super::{
    Accounts, FORGOT, LOGIN, PROMPT, Panel, REGISTER, RESET, Registration, ResetLink,
    ResolvedPages, Settings,
};
use crate::actions::Action;
use crate::forms::{Checkbox, Form, Hidden, TextInput};
use crate::props::Prop;
use crate::schemas::{Center, Component, Method, Section, SimpleHeader, Text};
use crate::{Context, Page, Schema, Width};

/// The content of an account page. A form's `submit_using()` replaces the
/// built-in operation after field validation and transformation.
#[derive(Clone)]
pub struct AuthPage<Fields, Body = Form> {
    title: String,
    header: Arc<dyn Fn(SimpleHeader) -> SimpleHeader + Send + Sync>,
    form: Arc<dyn Fn(Fields) -> Schema + Send + Sync>,
    submit_action_label: Option<Prop<String>>,
    form_content_component: Arc<dyn Fn(Form) -> Form + Send + Sync>,
    content: Arc<dyn Fn(SimpleHeader, Body, Text) -> Schema + Send + Sync>,
}

impl<Fields: Into<Schema> + 'static, Body: Into<Component> + 'static> AuthPage<Fields, Body> {
    fn new(title: &str) -> Self {
        Self {
            title: title.to_owned(),
            header: Arc::new(|header| header),
            form: Arc::new(Into::into),
            submit_action_label: None,
            form_content_component: Arc::new(|form| form),
            content: Arc::new(|header, body, status| {
                Schema::new([Center::new()
                    .max_width(Width::Medium)
                    .schema([Section::new("")
                        .extra_attributes([("class", "fi-simple-page-card")])
                        .schema((header, body, status))])])
            }),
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
        self.content = Arc::new(move |header, body, status| configure(header, body, status).into());
        self
    }

    fn page(&self, slug: &str, subheading: Schema, body: impl FnOnce(String) -> Body) -> Arc<Page> {
        let page = Page::simple(slug).title(self.title.clone());
        let title = page.title_text();
        let header = SimpleHeader::new(title.clone())
            .logo(|context: Context| async move { Ok(context.panel.brand_name()) })
            .schema(subheading);
        let status = Text::new(|context: Context| async move { status_message(&context) })
            .visible(|context: Context| async move { Ok(!status_message(&context)?.is_empty()) })
            .extra_attributes([("role", "status")]);
        Arc::new(page.content((self.content)((self.header)(header), body(title), status)))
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
        self.page(slug, subheading, |title| {
            let form = Form::new("form")
                .submit_directly(true)
                .schema((self.form)(fields))
                .submit_using(submit)
                .submit_action_label(
                    self.submit_action_label
                        .clone()
                        .unwrap_or_else(|| title.into()),
                );

            (self.form_content_component)(form)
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

fields!(LoginFields {
    email: TextInput,
    password: TextInput,
    remember: Checkbox
});
fields!(RegistrationFields {
    name: TextInput,
    email: TextInput,
    password: TextInput,
    password_confirmation: TextInput
});
fields!(RequestPasswordResetFields { email: TextInput });
fields!(ResetPasswordFields {
    email: TextInput,
    password: TextInput,
    password_confirmation: TextInput,
    token: Hidden
});

#[derive(Clone, Default)]
pub(super) struct Pages {
    login: AuthPage<LoginFields>,
    registration: AuthPage<RegistrationFields>,
    request_password_reset: AuthPage<RequestPasswordResetFields>,
    reset_password: AuthPage<ResetPasswordFields>,
    email_verification_prompt: AuthPage<Schema, Action>,
}

impl Default for AuthPage<LoginFields> {
    fn default() -> Self {
        Self::new("Sign in")
    }
}

impl Default for AuthPage<RegistrationFields> {
    fn default() -> Self {
        Self::new("Sign up")
    }
}

impl Default for AuthPage<RequestPasswordResetFields> {
    fn default() -> Self {
        Self::new("Forgot password?").submit_action_label("Send email")
    }
}

impl Default for AuthPage<ResetPasswordFields> {
    fn default() -> Self {
        Self::new("Reset your password").submit_action_label("Reset password")
    }
}

impl Default for AuthPage<Schema, Action> {
    fn default() -> Self {
        Self::new("Verify your email address")
    }
}

impl<User: Authenticatable> Panel<User> {
    /// Customizes the page enabled by `login()`.
    #[must_use]
    pub fn login_page(
        mut self,
        configure: impl FnOnce(AuthPage<LoginFields>) -> AuthPage<LoginFields>,
    ) -> Self {
        self.accounts_mut().pages.login = configure(AuthPage::default());
        self
    }

    /// Customizes the page enabled by `registration()`.
    #[must_use]
    pub fn registration_page(
        mut self,
        configure: impl FnOnce(AuthPage<RegistrationFields>) -> AuthPage<RegistrationFields>,
    ) -> Self {
        self.accounts_mut().pages.registration = configure(AuthPage::default());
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
        self.accounts_mut().pages.request_password_reset = configure(AuthPage::default());
        self
    }

    /// Customizes the new password page enabled by `password_reset()`.
    #[must_use]
    pub fn reset_password_page(
        mut self,
        configure: impl FnOnce(AuthPage<ResetPasswordFields>) -> AuthPage<ResetPasswordFields>,
    ) -> Self {
        self.accounts_mut().pages.reset_password = configure(AuthPage::default());
        self
    }

    /// Customizes the prompt enabled by `email_verification()`, including its resend action.
    #[must_use]
    pub fn email_verification_page(
        mut self,
        configure: impl FnOnce(AuthPage<Schema, Action>) -> AuthPage<Schema, Action>,
    ) -> Self {
        self.accounts_mut().pages.email_verification_prompt = configure(AuthPage::default());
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

    fn login_page(&self, panel: &Settings) -> Arc<Page> {
        let mut login_password = self.password("password").autocomplete("current-password");
        if self.recipient.is_some() {
            login_password = login_password.hint_action(
                Action::new("requestPasswordReset")
                    .label("Forgot password?")
                    .link()
                    .url(panel.route(FORGOT)),
            );
        }
        let subheading = if self.registration.is_some() {
            Schema::center((
                "Or",
                Action::new("register")
                    .label("sign up for an account")
                    .link()
                    .url(panel.route(REGISTER)),
            ))
        } else {
            Schema::default()
        };
        self.pages.login.build(
            LOGIN,
            subheading,
            LoginFields {
                email: email().autofocus(true),
                password: login_password,
                remember: Checkbox::new("remember").label("Remember me"),
            },
            login::<User>,
        )
    }

    pub(super) fn build_pages(&self, panel: &Settings) -> ResolvedPages {
        let mut pages = vec![self.login_page(panel)];
        let new_password = || self.password("password").rule(Rule::password()).confirmed();
        let password_confirmation = || {
            self.password("password_confirmation")
                .label("Confirm password")
                .submitted(false)
        };
        let back = || {
            Schema::center(
                Action::new("login")
                    .label("Back to login")
                    .link()
                    .url(panel.route(LOGIN)),
            )
        };
        if self.registration.is_some() {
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
                password: new_password(),
                password_confirmation: password_confirmation(),
            };
            pages.push(
                self.pages
                    .registration
                    .build(REGISTER, back(), fields, register::<User>),
            );
        }

        if self.recipient.is_some() {
            let request = RequestPasswordResetFields {
                email: email().autofocus(true),
            };
            pages.push(self.pages.request_password_reset.build(
                FORGOT,
                back(),
                request,
                request_password_reset::<User>,
            ));
            let has_email = |context: Context| async move { Ok(!reset_email(&context).is_empty()) };
            let reset = ResetPasswordFields {
                email: email()
                    .default(|context: Context| async move { Ok(reset_email(&context).to_owned()) })
                    .read_only(has_email)
                    .autofocus(!Prop::from(has_email)),
                password: new_password().autofocus(has_email),
                password_confirmation: password_confirmation(),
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
            pages.push(self.pages.reset_password.build(
                RESET,
                back(),
                reset,
                reset_password::<User>,
            ));
        }

        if self.verification.is_some() {
            let subheading = Schema::center(
                "Follow the link we sent to your email address to verify your account.",
            );
            let resend = Action::new("resend")
                .label("Resend verification email")
                .extra_attributes([("class", "fi-simple-page-action")])
                .action(Method::write(resend_verification::<User>))
                .success_notification_title("A new verification link has been sent.");
            pages.push(
                self.pages
                    .email_verification_prompt
                    .page(PROMPT, subheading, |_| resend),
            );
        }
        pages
    }
}

fn reset_email(context: &Context) -> &str {
    context
        .request()
        .extension::<ResetLink>()
        .map_or("", |link| &link.email)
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

async fn login<User: Authenticatable>(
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
            .with("email", "These credentials do not match our records.")
            .into());
    };
    auth.login(&user).remember(input.remember).await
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
    let user = create(input, Arc::clone(accounts)).await?;
    if let Some(verification) = &accounts.verification
        && !(verification.verified)(&user)
    {
        (verification.send)(&mut parts, &user, &context.panel.id).await?;
    }
    auth.login(&user).await
}

async fn request_password_reset<User: Authenticatable>(
    context: Context,
    values: Map<String, Value>,
) -> laravel::Result<()> {
    let input: ForgotPassword = credentials(values)?;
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
    flash_status(
        &context,
        "If your account exists, we’ve emailed you a password reset link.",
    )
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
    flash_status(&context, "Your password has been reset.")
}

async fn resend_verification<User: Authenticatable>(
    context: Context,
    _: Map<String, Value>,
) -> laravel::Result<()> {
    let (accounts, mut parts) = account_request::<User>(&context);
    let user = context.request().user::<User>().await?.or_abort(401)?;
    let verification = accounts.verification.as_ref().expect("verification route");
    (verification.send)(&mut parts, &user, &context.panel.id).await
}

fn flash_status(context: &Context, message: &str) -> laravel::Result<()> {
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

#[derive(Deserialize)]
struct Login {
    email: String,
    password: Password,
    #[serde(default)]
    remember: bool,
}

#[laravel::input]
pub(super) struct ForgotPassword {
    pub(super) email: String,
}

#[laravel::input]
struct NewPassword {
    password: Password,
}

#[derive(Deserialize)]
struct ResetPassword {
    token: String,
    email: String,
    password: Password,
}
