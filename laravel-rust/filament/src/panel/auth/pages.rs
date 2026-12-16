use std::fmt;
use std::sync::Arc;

use laravel::auth::Authenticatable;

use super::{Accounts, FORGOT, LOGIN, PROMPT, Panel, REGISTER, RESET, Settings};
use crate::actions::Action;
use crate::forms::{Checkbox, Form, TextInput};
use crate::props::Prop;
use crate::schemas::{Center, Section, SimpleHeader};
use crate::{Context, Page, Schema, Width};

/// The content and form of an account page. A form's `submit_using()` replaces the
/// built-in operation after field validation and transformation.
#[derive(Clone)]
pub struct AuthPage<Fields> {
    title: String,
    header: Arc<dyn Fn(SimpleHeader) -> SimpleHeader + Send + Sync>,
    form: Arc<dyn Fn(Fields) -> Schema + Send + Sync>,
    submit_action_label: Option<Prop<String>>,
    form_content_component: Arc<dyn Fn(Form) -> Form + Send + Sync>,
    content: Arc<dyn Fn(SimpleHeader, Form) -> Schema + Send + Sync>,
}

impl<Fields: Into<Schema> + 'static> AuthPage<Fields> {
    fn new(title: &str) -> Self {
        Self {
            title: title.to_owned(),
            header: Arc::new(|header| header),
            form: Arc::new(Into::into),
            submit_action_label: None,
            form_content_component: Arc::new(|form| form),
            content: Arc::new(|header, form| {
                Schema::new([Center::new()
                    .max_width(Width::Medium)
                    .schema([Section::new("").schema((header, form))])])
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

    /// Customizes the form with its configured fields and submit label before the
    /// default layout or `content()` places it on the page.
    #[must_use]
    pub fn form_content_component(
        mut self,
        configure: impl Fn(Form) -> Form + Send + Sync + 'static,
    ) -> Self {
        self.form_content_component = Arc::new(configure);
        self
    }

    /// Arranges the configured header and form instead of placing both in a centered section.
    #[must_use]
    pub fn content<S: Into<Schema>>(
        mut self,
        configure: impl Fn(SimpleHeader, Form) -> S + Send + Sync + 'static,
    ) -> Self {
        self.content = Arc::new(move |header, form| configure(header, form).into());
        self
    }

    fn build(&self, slug: &str, subheading: Schema, fields: Fields) -> Arc<Page> {
        let page = Page::simple(slug).title(self.title.clone());
        let title = page.title_text();
        let header = SimpleHeader::new(title.clone())
            .logo(|context: Context| async move { Ok(context.panel.brand_name()) })
            .schema(subheading);
        let form = Form::new("form")
            .schema((self.form)(fields))
            .submit_action_label(
                self.submit_action_label
                    .clone()
                    .unwrap_or_else(|| title.into()),
            );

        let form = (self.form_content_component)(form);
        Arc::new(page.content((self.content)((self.header)(header), form)))
    }
}

impl<Fields> fmt::Debug for AuthPage<Fields> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("AuthPage")
            .field("title", &self.title)
            .finish_non_exhaustive()
    }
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
    password_confirmation: TextInput
});

#[derive(Clone, Default)]
pub(super) struct Pages {
    login: AuthPage<LoginFields>,
    registration: AuthPage<RegistrationFields>,
    request_password_reset: AuthPage<RequestPasswordResetFields>,
    reset_password: AuthPage<ResetPasswordFields>,
    email_verification_prompt: AuthPage<Schema>,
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

impl Default for AuthPage<Schema> {
    fn default() -> Self {
        Self::new("Verify your email address").submit_action_label("Resend verification email")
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

    /// Customizes the prompt enabled by `email_verification()`. Its form schema starts empty.
    #[must_use]
    pub fn email_verification_page(
        mut self,
        configure: impl FnOnce(AuthPage<Schema>) -> AuthPage<Schema>,
    ) -> Self {
        self.accounts_mut().pages.email_verification_prompt = configure(AuthPage::default());
        self
    }
}

impl<User> Accounts<User> {
    fn password(&self, name: &str) -> TextInput {
        TextInput::new(name)
            .password()
            .revealable(self.revealable_passwords.clone())
            .autocomplete("new-password")
            .required(true)
    }

    pub(in crate::panel) fn pages(&self, panel: &Settings) -> &[(&'static str, Arc<Page>)] {
        self.resolved.get_or_init(|| {
            let password_confirmation = || {
                self.password("password_confirmation")
                    .label("Confirm password")
            };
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
            let login = self.pages.login.build(
                LOGIN,
                subheading,
                LoginFields {
                    email: email().autofocus(true),
                    password: login_password,
                    remember: Checkbox::new("remember").label("Remember me"),
                },
            );
            let mut pages = vec![("login", login)];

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
                        .autofocus(true),
                    email: email(),
                    password: self.password("password"),
                    password_confirmation: password_confirmation(),
                };
                pages.push((
                    "register",
                    self.pages.registration.build(REGISTER, back(), fields),
                ));
            }

            if self.recipient.is_some() {
                let request = RequestPasswordResetFields {
                    email: email().autofocus(true),
                };
                pages.push((
                    "forgotPassword",
                    self.pages
                        .request_password_reset
                        .build(FORGOT, back(), request),
                ));
                let has_email =
                    |context: Context| async move { Ok(!reset_email(&context).is_empty()) };
                let reset = ResetPasswordFields {
                    email: email()
                        .default(
                            |context: Context| async move { Ok(reset_email(&context).to_owned()) },
                        )
                        .read_only(has_email)
                        .autofocus(!Prop::from(has_email)),
                    password: self.password("password").autofocus(has_email),
                    password_confirmation: password_confirmation(),
                };
                pages.push((
                    "resetPassword",
                    self.pages.reset_password.build(RESET, back(), reset),
                ));
            }

            if self.verification.is_some() {
                let subheading = Schema::center(
                    "Follow the link we sent to your email address to verify your account.",
                );
                pages.push((
                    "verifyEmail",
                    self.pages.email_verification_prompt.build(
                        PROMPT,
                        subheading,
                        Schema::default(),
                    ),
                ));
            }
            pages
        })
    }
}

#[derive(Clone)]
pub(super) struct ResetEmail(pub(super) String);

fn reset_email(context: &Context) -> &str {
    context
        .request()
        .extension::<ResetEmail>()
        .map_or("", |email| &email.0)
}

fn email() -> TextInput {
    TextInput::new("email")
        .label("Email address")
        .email()
        .autocomplete("email")
        .required(true)
}
