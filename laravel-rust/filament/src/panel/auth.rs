//! Optional account pages using the application's session guard.

mod pages;
mod verification;

use std::fmt::{self, Write as _};
use std::sync::{Arc, OnceLock};

use laravel::auth::{Auth, Authenticatable, MustVerifyEmail, Passwords, ResetPasswordEmail};
#[cfg(feature = "database")]
use laravel::db;
use laravel::hash::Password;
use laravel::http::{IntoResponse, Middleware, MiddlewareGroup, Next, Redirect, Request, Response};
use laravel::inertia::{self, props};
use laravel::mail::{self, Address};
use laravel::rate_limit::{self, Limit};
use laravel::routing::Router;
use laravel::validation::{InvalidInput, Validate};
use laravel_http::auth::{Registry, services};
use laravel_http::validation::typed;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value};
use sha2::{Digest, Sha256};
use url::Url;

pub use self::pages::{
    AuthPage, LoginFields, RegistrationFields, RequestPasswordResetFields, ResetPasswordFields,
};
use self::pages::{Pages, ResetEmail};
use self::verification::Verification;
pub(super) use self::verification::VerificationPanels;
pub use self::verification::verify_email;
use super::{Panel, Settings};
use crate::forms::CallbackFuture;
use crate::page::RenderedPage;
use crate::props::Prop;
use crate::{Context, Page};

const LOGIN: &str = "login";
const REGISTER: &str = "register";
const FORGOT: &str = "password-reset/request";
const RESET: &str = "password-reset/reset";
const PROMPT: &str = "email-verification/prompt";

/// A fixed decision or a predicate on the session guard's user.
pub trait PanelAccess<User>: Send + Sync + 'static {
    /// Whether the user may enter the panel.
    fn allows(&self, user: &User) -> bool;
}

impl<User> PanelAccess<User> for bool {
    fn allows(&self, _: &User) -> bool {
        *self
    }
}

impl<User, F: Fn(&User) -> bool + Send + Sync + 'static> PanelAccess<User> for F {
    fn allows(&self, user: &User) -> bool {
        self(user)
    }
}

impl<User: Authenticatable> Panel<User> {
    /// Checks a fixed decision or a predicate before sign-in and on every protected request.
    #[must_use]
    pub fn can_access_panel(mut self, condition: impl PanelAccess<User>) -> Self {
        self.accounts_mut().access = Some(Arc::new(condition));
        self
    }

    /// Enables public registration. Create the user on the default database connection;
    /// Filament rolls back the transaction if the panel denies access.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn registration<F, Fut>(mut self, create: F) -> Self
    where
        F: Fn(Registration) -> Fut + Send + Sync + 'static,
        Fut: IntoFuture<Output = laravel::Result<User>, IntoFuture: Send> + Send + 'static,
    {
        let create = Arc::new(create);
        self.accounts_mut().registration = Some(Arc::new(move |input, accounts| {
            let create = Arc::clone(&create);
            Box::pin(async move {
                db::transaction(async |_| {
                    let user = create(input).await.map_err(|error| {
                        if db::is_unique_violation(&error) {
                            InvalidInput::new()
                                .with("email", "The email has already been taken.")
                                .into()
                        } else {
                            error
                        }
                    })?;
                    accounts.authorize(&user)?;
                    Ok(user)
                })
                .await
            })
        }));
        self
    }

    /// Adds the request and reset pages backed by Laravel's password broker.
    #[must_use]
    pub fn password_reset(mut self) -> Self
    where
        for<'a> &'a User: Into<Address>,
    {
        self.accounts_mut().recipient = Some(|user| user.into());
        self
    }

    /// Requires verified email and enables the verification prompt and resend action.
    /// Call [`verify_email`] from your application's marked verification handler.
    #[must_use]
    pub fn email_verification(mut self) -> Self
    where
        User: MustVerifyEmail,
        for<'a> &'a User: Into<Address>,
    {
        self.accounts_mut().verification = Some(Verification::new());
        self.requires_email_verification(true)
    }

    /// Sets whether an unverified user must verify before entering the panel.
    /// Call after `email_verification()` to keep verification links available but optional.
    #[must_use]
    pub fn requires_email_verification(mut self, condition: impl PanelAccess<User>) -> Self {
        self.accounts_mut().requires_verification = Arc::new(condition);
        self
    }

    /// Sets the default for `revealable()` on the panel's account password fields.
    #[must_use]
    pub fn revealable_passwords(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.accounts_mut().revealable_passwords = condition.into();
        self
    }

    fn accounts_mut(&mut self) -> &mut Accounts<User> {
        self.accounts.as_mut().expect("login() sets the user type")
    }
}

type Create<User> = dyn Fn(Registration, Arc<Accounts<User>>) -> CallbackFuture<User> + Send + Sync;

#[derive(Clone)]
pub(super) struct Accounts<User> {
    pub(super) access: Option<Arc<dyn PanelAccess<User>>>,
    pub(super) routes: fn(&mut Router, &Arc<Settings>, &Arc<Self>, &mut MiddlewareGroup),
    pub(super) verification: Option<Verification<User>>,
    pub(super) revealable_passwords: Prop<bool>,
    requires_verification: Arc<dyn PanelAccess<User>>,
    registration: Option<Arc<Create<User>>>,
    recipient: Option<fn(&User) -> Address>,
    pages: Box<Pages>,
    resolved: OnceLock<Vec<(&'static str, Arc<Page>)>>,
}

impl<User> Accounts<User> {
    pub(super) fn new() -> Self
    where
        User: Authenticatable,
    {
        Self {
            access: None,
            routes: routes::<User>,
            verification: None,
            requires_verification: Arc::new(false),
            revealable_passwords: true.into(),
            registration: None,
            recipient: None,
            pages: Box::default(),
            resolved: OnceLock::new(),
        }
    }

    fn allows(&self, user: &User) -> bool
    where
        User: 'static,
    {
        self.access
            .as_ref()
            .is_some_and(|access| access.allows(user))
    }

    fn authorize(&self, user: &User) -> laravel::Result<()>
    where
        User: 'static,
    {
        if self.allows(user) {
            Ok(())
        } else {
            Err(laravel::abort(403))
        }
    }

    fn unverified(&self, user: &User) -> bool {
        self.verification
            .as_ref()
            .is_some_and(|verification| !(verification.verified)(user))
    }

    fn needs_verification(&self, user: &User) -> bool
    where
        User: 'static,
    {
        self.unverified(user) && self.requires_verification.allows(user)
    }
}

impl<User> fmt::Debug for Accounts<User> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Accounts")
            .field("registration", &self.registration.is_some())
            .field("password_reset", &self.recipient.is_some())
            .field("email_verification", &self.verification.is_some())
            .finish_non_exhaustive()
    }
}

#[derive(Clone)]
struct PanelAuth<User> {
    panel: Arc<Settings>,
    accounts: Arc<Accounts<User>>,
}

impl<User: Authenticatable> PanelAuth<User> {
    fn context(&self, request: Request) -> Context {
        let mut context = Context::new(request, Arc::clone(&self.panel));
        context.is_account_page = true;
        context
    }

    fn session_key(&self, name: &str) -> String {
        format!("filament.{}.{name}", self.panel.id)
    }

    fn redirect_guest(&self, request: &Request, key: Option<&str>) -> laravel::Result<Redirect> {
        if request.method() != "GET" || request.expects_json() {
            return Err(laravel::abort(401));
        }
        if let Some(key) = key {
            self.remember(request, key)?;
        }
        Ok(Redirect::to(self.panel.route(LOGIN)))
    }

    fn remember(&self, request: &Request, key: &str) -> laravel::Result<()> {
        if let Some(path) = request.uri().path_and_query() {
            let path = path.as_str().trim_start_matches(['/', '\\']);
            request
                .session()?
                .put(&self.session_key(key), format!("/{path}"));
        }
        Ok(())
    }

    fn redirect(&self, request: &Request, user: &User) -> laravel::Result<Redirect> {
        if self.accounts.needs_verification(user) {
            return Ok(Redirect::to(self.panel.route(PROMPT)));
        }
        let intended = request
            .session()?
            .pull::<String>(&self.session_key("intended"));
        Ok(Redirect::to(
            intended.unwrap_or_else(|| self.panel.path.clone()),
        ))
    }

    async fn show(
        &self,
        mut request: Request,
        page: &Page,
        screen: &'static str,
    ) -> laravel::Result<Response> {
        let slug = page.slug();
        if let Some(user) = request.user::<User>().await? {
            self.accounts.authorize(&user)?;
            if slug != PROMPT || !self.accounts.unverified(&user) {
                return Ok(self.redirect(&request, &user)?.into_response());
            }
        } else if slug == PROMPT {
            return Ok(self.redirect_guest(&request, None)?.into_response());
        }

        let panel = self.panel.base_props(slug == PROMPT);
        let token = if slug == RESET {
            let link = request.query::<ResetLink>().await?;
            request.extensions_mut().insert(ResetEmail(link.email));
            Some(link.token)
        } else {
            None
        };
        let auth = AuthPageProps {
            screen,
            submit_url: self.panel.route(slug),
            token,
            status: request.session()?.get(&self.session_key("status")),
            page: page.render(&self.context(request)).await?,
        };
        let mut view_data = self.panel.view_data();
        view_data.page = "node_modules/@filament-hq/ui/react/pages/auth.tsx";
        let mut response = inertia::render("filament/Auth", props! { panel, "authPage" => auth })
            .with_view_data("filament", view_data);
        if slug == PROMPT {
            response = response.encrypt_history(true);
        }
        Ok(response.into_response())
    }

    async fn submit(
        &self,
        slug: &str,
        request: Request,
        operation: impl AsyncFnOnce(Map<String, Value>) -> laravel::Result<()>,
    ) -> laravel::Result<Redirect> {
        if slug != PROMPT && request.user::<User>().await?.is_some() {
            return Err(laravel::abort(403));
        }

        let (_, page) = self
            .accounts
            .pages(&self.panel)
            .iter()
            .find(|(_, page)| page.slug() == slug)
            .expect("registered account page");
        let context = self.context(request);
        let request = context.request();
        let result = async {
            let mut input: Map<String, Value> = request.parse()?;
            let Some(mut values) = page.submit_once(&context, &input).await? else {
                return Ok(false);
            };
            if slug == RESET {
                values.insert(
                    "token".to_owned(),
                    input.remove("token").unwrap_or_default(),
                );
            }
            operation(values).await?;
            Ok(true)
        }
        .await;
        let built_in = match result {
            Ok(built_in) => built_in,
            Err(error) => return validation_redirect(request, error),
        };

        if matches!(slug, LOGIN | REGISTER)
            && let Some(user) = request.user::<User>().await?
        {
            if !built_in {
                self.accounts.authorize(&user)?;
            }
            if slug == LOGIN
                && let Some(link) = request
                    .session()?
                    .pull::<String>(&self.session_key("verification"))
            {
                return Ok(Redirect::to(link));
            }
            return self.redirect(request, &user);
        }

        let response = Redirect::to(self.panel.route(if slug == RESET { LOGIN } else { slug }));
        let status = match slug {
            FORGOT => "If your account exists, we’ve emailed you a password reset link.",
            RESET => "Your password has been reset.",
            PROMPT => "A new verification link has been sent.",
            _ => return Ok(response),
        };
        Ok(if built_in {
            response.with(self.session_key("status"), status)
        } else {
            response
        })
    }

    async fn login(&self, auth: Auth<User>, request: Request) -> laravel::Result<Redirect> {
        self.submit(LOGIN, request, async |values| {
            let input: Login = validate(values).await?;
            let Some(user) = auth
                .validate(&input.email, &input.password)
                .await?
                .filter(|user| self.accounts.allows(user))
            else {
                return Err(InvalidInput::new()
                    .with("email", "These credentials do not match our records.")
                    .into());
            };
            auth.login(&user).remember(input.remember).await
        })
        .await
    }

    async fn register(
        &self,
        auth: Auth<User>,
        request: Request,
        send: impl AsyncFnOnce(&User) -> laravel::Result<()>,
    ) -> laravel::Result<Redirect> {
        self.submit(REGISTER, request, async |values| {
            let input = validate(values).await?;
            let create = self
                .accounts
                .registration
                .as_ref()
                .expect("registration route");
            let user = create(input, Arc::clone(&self.accounts)).await?;
            if self.accounts.unverified(&user) {
                send(&user).await?;
            }
            auth.login(&user).await
        })
        .await
    }

    async fn forgot(
        &self,
        passwords: Passwords<User>,
        mut request: Request,
    ) -> laravel::Result<Redirect> {
        let services = services(request.extensions_mut())?;
        self.submit(FORGOT, request, async |values| {
            let input: ForgotPassword = validate(values).await?;
            // The broker replaces the token before calling the mail callback. Don't invalidate
            // another panel's link when this panel denies the request.
            let definition = services.resolve::<Registry>().await?.definition::<User>()?;
            let provider = (definition.provider)(services).await?;
            if !provider
                .find_for_login(&input.email)
                .await?
                .is_some_and(|user| self.accounts.allows(&user))
            {
                return Ok(());
            }
            let recipient = self.accounts.recipient.expect("password reset route");
            passwords
                .send_reset_link_with(&input.email, async |user, token| {
                    if self.accounts.allows(&user) {
                        let mut url = Url::parse(&laravel::url::to(&self.panel.route(RESET)))?;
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
            Ok(())
        })
        .await
    }

    async fn reset(
        &self,
        passwords: Passwords<User>,
        request: Request,
    ) -> laravel::Result<Redirect> {
        self.submit(RESET, request, async |values| {
            let input: ResetPassword = validate(values).await?;
            let user = passwords
                .validate(&input.email, &input.token)
                .await?
                .ok_or_else(|| {
                    InvalidInput::new().with(
                        "email",
                        "This password reset link is invalid or has expired.",
                    )
                })?;
            self.accounts.authorize(&user)?;
            passwords
                .reset(&input.email, &input.token, &input.password)
                .await?;
            Ok(())
        })
        .await
    }
}

impl<User: Authenticatable> Middleware for PanelAuth<User> {
    async fn handle(&self, request: Request, next: Next) -> laravel::Result<Response> {
        let Some(user) = request.user::<User>().await? else {
            return Ok(self
                .redirect_guest(&request, Some("intended"))?
                .into_response());
        };
        self.accounts.authorize(&user)?;
        if self.accounts.needs_verification(&user) {
            if request.method() != "GET" || request.expects_json() {
                return Err(laravel::abort(403));
            }
            self.remember(&request, "intended")?;
            return Ok(Redirect::to(self.panel.route(PROMPT)).into_response());
        }
        Ok(next.run(request).await)
    }
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct AuthPageProps {
    screen: &'static str,
    submit_url: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    token: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    status: Option<String>,
    #[serde(flatten)]
    page: RenderedPage,
}

fn routes<User: Authenticatable>(
    route: &mut Router,
    panel: &Arc<Settings>,
    accounts: &Arc<Accounts<User>>,
    protected: &mut MiddlewareGroup,
) {
    let handler = PanelAuth {
        panel: Arc::clone(panel),
        accounts: Arc::clone(accounts),
    };
    for &(screen, ref page) in accounts.pages(panel) {
        let handler = handler.clone();
        let page = Arc::clone(page);
        route.get(&panel.url(&page), move |request: Request| {
            let handler = handler.clone();
            let page = Arc::clone(&page);
            async move { handler.show(request, &page, screen).await }
        });
    }

    let login = handler.clone();
    route
        .post(
            &panel.route(LOGIN),
            move |auth: Auth<User>, request: Request| {
                let handler = login.clone();
                async move { handler.login(auth, request).await }
            },
        )
        .middleware(Throttle(LOGIN));

    let login_url = panel.route(LOGIN);
    route.post(&panel.route("logout"), move |auth: Auth<User>| {
        let login_url = login_url.clone();
        async move {
            if !auth.check().await? {
                return Err(laravel::abort(401));
            }
            auth.logout().await?;
            inertia::clear_history()?;
            Ok(Redirect::to(login_url))
        }
    });

    if let Some(verification) = &accounts.verification {
        (verification.routes)(route, &handler);
    } else if accounts.registration.is_some() {
        let register = handler.clone();
        route
            .post(
                &panel.route(REGISTER),
                move |auth: Auth<User>, request: Request| {
                    let handler = register.clone();
                    async move { handler.register(auth, request, async |_| Ok(())).await }
                },
            )
            .middleware(Throttle(REGISTER));
    }

    if accounts.recipient.is_some() {
        let forgot = handler.clone();
        route
            .post(
                &panel.route(FORGOT),
                move |passwords: Passwords<User>, request: Request| {
                    let handler = forgot.clone();
                    async move { handler.forgot(passwords, request).await }
                },
            )
            .middleware(Throttle(FORGOT));
        let reset = handler.clone();
        route
            .post(
                &panel.route(RESET),
                move |passwords: Passwords<User>, request: Request| {
                    let handler = reset.clone();
                    async move { handler.reset(passwords, request).await }
                },
            )
            .middleware(Throttle(RESET));
    }
    protected.append(handler);
}

struct Throttle(&'static str);

impl Middleware for Throttle {
    async fn handle(&self, mut request: Request, next: Next) -> laravel::Result<Response> {
        let mut key = format!("filament:auth:{}:{}", self.0, request.ip());
        if self.0 == LOGIN {
            request.load_input().await?;
            if let Ok(input) = request.parse::<ForgotPassword>() {
                key.push(':');
                for byte in Sha256::digest(input.email.to_lowercase()) {
                    write!(key, "{byte:02x}").expect("writing to a string");
                }
            }
        }
        if let Err(error) = rate_limit::attempt(&key, Limit::per_minute(6)).await? {
            if request.header("x-inertia").is_some() {
                let invalid = InvalidInput::new().with(
                    "rateLimit",
                    "Too many attempts. Please try again in a minute.",
                );
                return validation_redirect(&request, invalid.into())
                    .map(IntoResponse::into_response);
            }
            return Err(error.into());
        }
        Ok(next.run(request).await)
    }
}

/// Laravel's default validation redirect would flash custom credentials as old input.
fn validation_redirect(request: &Request, error: laravel::Error) -> laravel::Result<Redirect> {
    if !request.expects_json()
        && error.status() == 422
        && let Some(invalid) = error.downcast_ref::<InvalidInput>()
    {
        return Ok(Redirect::back().with_errors(invalid));
    }
    Err(error)
}

/// Keep Laravel's rules and typed decoding, but use only the fields the form submitted.
async fn validate<T: Validate + DeserializeOwned>(
    values: Map<String, Value>,
) -> laravel::Result<T> {
    T::declared_rules().validate(&values).await?;
    Ok(typed::deserialize(&Value::Object(values).into())?)
}

#[laravel::input]
#[validate(anyone)]
struct Login {
    #[validate(required, email)]
    email: String,
    #[validate(required)]
    password: Password,
    #[serde(default)]
    remember: bool,
}

/// Validated input for the panel's registration callback.
#[laravel::input]
#[validate(anyone)]
#[derive(Debug)]
pub struct Registration {
    /// The new user's name.
    #[validate(required, max_length(255))]
    pub name: String,
    /// The new user's login address.
    #[validate(required, email, max_length(255))]
    pub email: String,
    /// The confirmed password. A model's `PasswordHash` column hashes it when saved.
    #[validate(required, password, confirmed)]
    pub password: Password,
}

#[laravel::input]
#[validate(anyone)]
struct ForgotPassword {
    #[validate(required, email)]
    email: String,
}

#[laravel::query]
struct ResetLink {
    #[default]
    email: String,
    #[default]
    token: String,
}

#[laravel::input]
#[validate(anyone)]
struct ResetPassword {
    #[validate(required, email)]
    email: String,
    #[validate(required)]
    token: String,
    #[validate(required, password, confirmed)]
    password: Password,
}
