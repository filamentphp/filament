//! Optional account pages using the application's session guard.

mod pages;
mod verification;

use std::fmt::{self, Write as _};
use std::sync::{Arc, OnceLock};

use laravel::OrAbort;
use laravel::auth::{Auth, Authenticatable, MustVerifyEmail};
use laravel::axum::http::request::Parts;
#[cfg(feature = "database")]
use laravel::db;
use laravel::hash::Password;
use laravel::http::{IntoResponse, Middleware, MiddlewareGroup, Next, Redirect, Request, Response};
use laravel::inertia;
use laravel::mail::Address;
use laravel::rate_limit::{self, Limit};
use laravel::routing::Router;
use laravel::validation::InvalidInput;
use serde::Deserialize;
use sha2::{Digest, Sha256};

use self::pages::{AccountRequest, EmailInput, Pages};
pub use self::pages::{
    AuthPage, LoginFields, RegistrationFields, RequestPasswordResetFields, ResetPasswordFields,
};
use self::verification::Verification;
pub(super) use self::verification::VerificationPanels;
pub use self::verification::verify_email;
use super::{Panel, Settings, dispatch, method_middleware, validation_redirect};
use crate::actions::Action;
use crate::forms::CallbackFuture;
use crate::props::Prop;
use crate::{Color, Context, Page, Schema};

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

    /// Customizes the sign-out URL action on protected pages and the email verification prompt.
    /// Panel actions don't support component methods, form submission or modals.
    #[must_use]
    pub fn logout_action(
        mut self,
        configure: impl Fn(Action) -> Action + Send + Sync + 'static,
    ) -> Self {
        self.account_pages_mut().logout_action = Arc::new(configure);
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
        self.account_pages_mut().registration = Some(Arc::new(move |input, accounts| {
            let create = Arc::clone(&create);
            Box::pin(async move {
                db::transaction(async |_| {
                    let user = create(input).await?;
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
        self.account_pages_mut().recipient = Some(|user| user.into());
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
        self.account_pages_mut().verification = Some(Verification::new());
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
        self.accounts.as_mut().expect("panel with a session guard")
    }

    fn account_pages_mut(&mut self) -> &mut Accounts<User> {
        let accounts = self.accounts_mut();
        accounts.requires_login = true;
        accounts
    }
}

type Create<User> = dyn Fn(Registration, Arc<Accounts<User>>) -> CallbackFuture<User> + Send + Sync;
type ResolvedPages = Vec<Arc<Page>>;

#[derive(Clone)]
pub(super) struct Accounts<User> {
    pub(super) login: bool,
    pub(super) requires_login: bool,
    pub(super) access: Option<Arc<dyn PanelAccess<User>>>,
    pub(super) routes: fn(&mut Router, &Arc<Settings>, &Arc<Self>, &mut MiddlewareGroup),
    #[cfg(feature = "database")]
    pub(super) protect_api: fn(&mut MiddlewareGroup, Arc<Settings>, Arc<Self>),
    pub(super) verification: Option<Verification<User>>,
    pub(super) revealable_passwords: Prop<bool>,
    logout_action: Arc<dyn Fn(Action) -> Action + Send + Sync>,
    requires_verification: Arc<dyn PanelAccess<User>>,
    registration: Option<Arc<Create<User>>>,
    recipient: Option<fn(&User) -> Address>,
    pages: Box<Pages>,
    build_pages: fn(&Self, &Settings) -> ResolvedPages,
    resolved: OnceLock<ResolvedPages>,
}

impl<User> Accounts<User> {
    pub(super) fn new(login: bool) -> Self
    where
        User: Authenticatable,
    {
        Self {
            login,
            requires_login: false,
            access: None,
            routes: routes::<User>,
            #[cfg(feature = "database")]
            protect_api: |middleware, panel, accounts| {
                middleware.append(PanelAuth { panel, accounts });
            },
            verification: None,
            requires_verification: Arc::new(false),
            revealable_passwords: true.into(),
            logout_action: Arc::new(|action| action),
            registration: None,
            recipient: None,
            pages: Box::default(),
            build_pages: Self::build_pages,
            resolved: OnceLock::new(),
        }
    }

    pub(super) fn pages(&self, panel: &Settings) -> &[Arc<Page>] {
        if !self.login {
            return &[];
        }
        self.resolved
            .get_or_init(|| (self.build_pages)(self, panel))
    }

    pub(super) fn actions(&self, panel: &Settings) -> Schema {
        let logout = Action::new("logout")
            .label("Sign out")
            .color(Color::Gray)
            .url(panel.route("logout"))
            .post_to_url(true);
        Schema::new([(self.logout_action)(logout).url_only()])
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
    fn session_key(&self, name: &str) -> String {
        format!("filament.{}.{name}", self.panel.id)
    }

    fn redirect_guest(&self, request: &Request, key: Option<&str>) -> laravel::Result<Redirect> {
        if !self.accounts.login || request.method() != "GET" || request.expects_json() {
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

    async fn show(&self, mut request: Request, page: &Page) -> laravel::Result<Response> {
        let slug = page.slug();
        if let Some(user) = request.user::<User>().await? {
            self.accounts.authorize(&user)?;
            if slug != PROMPT || !self.accounts.unverified(&user) {
                return Ok(self.redirect(&request, &user)?.into_response());
            }
        } else if slug == PROMPT {
            return Ok(self.redirect_guest(&request, None)?.into_response());
        }

        if slug == RESET {
            let link = request.query::<ResetLink>().await?;
            request.extensions_mut().insert(link);
        }
        let context = Context::new(request, Arc::clone(&self.panel));
        let props = page.props(self.panel.url(page), &context).await?;
        self.panel
            .render_page(&context, props, None, slug == PROMPT)
            .await
    }

    async fn submit(
        &self,
        page: &Page,
        parts: Parts,
        mut request: Request,
    ) -> laravel::Result<Response> {
        let slug = page.slug();
        request.extensions_mut().insert(AccountRequest {
            accounts: Arc::clone(&self.accounts),
            parts,
        });
        let context = Context::new(request, Arc::clone(&self.panel));
        if let Some(response) = dispatch(page, &context, Some("form")).await? {
            return Ok(response);
        }

        let request = context.request();
        if matches!(slug, LOGIN | REGISTER)
            && let Some(user) = request.user::<User>().await?
        {
            self.accounts.authorize(&user)?;
            if slug == LOGIN
                && let Some(link) = request
                    .session()?
                    .pull::<String>(&self.session_key("verification"))
            {
                return Ok(Redirect::to(link).into_response());
            }
            return Ok(self.redirect(request, &user)?.into_response());
        }

        Ok(
            Redirect::to(self.panel.route(if slug == RESET { LOGIN } else { slug }))
                .into_response(),
        )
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

#[cfg(feature = "database")]
#[laravel::http::middleware]
pub(super) async fn require_api_user(request: Request, next: Next) -> laravel::Result<Response> {
    if !request.authenticated().await? {
        return Err(laravel::abort(401));
    }
    Ok(next.run(request).await)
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
    protected.append(handler.clone());
    if !accounts.login {
        return;
    }
    for page in accounts.pages(panel) {
        let url = panel.url(page);
        let show = handler.clone();
        let get_page = Arc::clone(page);
        route.get(&url, move |request: Request| async move {
            show.show(request, &get_page).await
        });

        let submit = handler.clone();
        let post_page = Arc::clone(page);
        route
            .post(&url, move |parts: Parts, request: Request| async move {
                submit.submit(&post_page, parts, request).await
            })
            .middleware(AccountPost {
                auth: handler.clone(),
                slug: page.slug().to_owned(),
            })
            .middleware(method_middleware(page, panel));
    }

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
}

struct AccountPost<User> {
    auth: PanelAuth<User>,
    slug: String,
}

impl<User: Authenticatable> Middleware for AccountPost<User> {
    async fn handle(&self, mut request: Request, next: Next) -> laravel::Result<Response> {
        let mut key = format!("filament:auth:{}:{}", self.slug, request.ip());
        if self.slug == LOGIN {
            request.load_input().await?;
            if let Ok(input) = request.parse::<EmailInput>() {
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

        // Check access before the upload middleware resolves any components.
        let user = request.user::<User>().await?;
        if self.slug == PROMPT {
            let user = user.or_abort(401)?;
            self.auth.accounts.authorize(&user)?;
            if !self.auth.accounts.unverified(&user) {
                return Ok(self.auth.redirect(&request, &user)?.into_response());
            }
        } else if user.is_some() {
            return Err(laravel::abort(403));
        }
        Ok(next.run(request).await)
    }
}

/// Validated input for the panel's registration callback.
#[derive(Debug, Deserialize)]
pub struct Registration {
    /// The new user's name.
    pub name: String,
    /// The new user's login address.
    pub email: String,
    /// The confirmed password. A model's `PasswordHash` column hashes it when saved.
    pub password: Password,
}

#[laravel::query]
#[derive(Clone)]
struct ResetLink {
    #[default]
    email: String,
    #[default]
    token: String,
}
