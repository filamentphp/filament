//! Optional account pages using the application's session guard.

#[cfg(feature = "database")]
mod email_change;
pub(super) mod multi_factor;
pub(super) mod pages;
mod verification;

use std::fmt::{self, Write as _};
use std::sync::{Arc, OnceLock};

use laravel::OrAbort;
use laravel::auth::{Auth, Authenticatable, MustVerifyEmail, TwoFactorRequired};
use laravel::axum::http::request::Parts;
use laravel::http::{IntoResponse, Middleware, MiddlewareGroup, Next, Redirect, Request, Response};
use laravel::inertia;
use laravel::mail::Address;
use laravel::rate_limit::{self, Limit};
use laravel::routing::Router;
use laravel::validation::InvalidInput;
use serde_json::{Map, Value};
use sha2::{Digest, Sha256};

#[cfg(feature = "database")]
pub use self::email_change::{EmailChangeVerified, NoticeOfEmailChangeRequest, VerifyEmailChange};
#[cfg(feature = "database")]
pub use self::multi_factor::multi_factor_authentication_section;
pub use self::multi_factor::{
    AppAuthentication, EmailAuthentication, EmailCodeProvider, MultiFactorProviders,
};
use self::pages::{AccountRequest, Pages};
pub use self::pages::{
    AuthPage, LoginFields, RegistrationFields, RequestPasswordResetFields, ResetPasswordFields,
};
#[cfg(feature = "database")]
pub use self::pages::{ProfileColumns, ProfileFields};
use self::verification::Verification;
pub(super) use self::verification::VerificationPanels;
pub use self::verification::verify_email;
use super::{Host, Panel, Settings, dispatch, is_json, method_middleware, validation_redirect};
use crate::actions::Action;
#[cfg(feature = "database")]
use crate::collaboration::audience::{self, Participant};
use crate::forms::Form;
use crate::props::Prop;
use crate::{Color, Context, Page, Schema};

const LOGIN: &str = "login";
const REGISTER: &str = "register";
const FORGOT: &str = "password-reset/request";
const RESET: &str = "password-reset/reset";
const PROMPT: &str = "email-verification/prompt";
pub(super) const PROFILE: &str = "profile";

/// A fixed decision or a predicate on the session guard's user.
pub trait PanelAccess<User>: Send + Sync + 'static {
    /// Whether the user may enter the panel.
    fn allows(&self, user: &User) -> bool;

    #[doc(hidden)]
    fn disabled(&self) -> bool {
        false
    }

    /// The fixed decision, or `None` for a predicate.
    #[doc(hidden)]
    fn fixed(&self) -> Option<bool> {
        None
    }
}

impl<User> PanelAccess<User> for bool {
    fn allows(&self, _: &User) -> bool {
        *self
    }

    fn disabled(&self) -> bool {
        !self
    }

    fn fixed(&self) -> Option<bool> {
        Some(*self)
    }
}

impl<User, F: Fn(&User) -> bool + Send + Sync + 'static> PanelAccess<User> for F {
    fn allows(&self, user: &User) -> bool {
        self(user)
    }
}

impl<User: Authenticatable, Tenant> Panel<User, Tenant> {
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
    /// Works with the application's sign-in or the panel's `login()` page.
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
        self.accounts.as_mut().expect("panel with a session guard")
    }

    fn account_pages_mut(&mut self) -> &mut Accounts<User> {
        let accounts = self.accounts_mut();
        accounts.requires_login = true;
        accounts
    }
}

type ResolvedPages = Vec<Arc<Page>>;
type ProfilePage<User> = dyn Fn(&Accounts<User>, &Settings) -> Arc<Page> + Send + Sync;
type ProfileRoutes<User> = dyn Fn(&mut Router, PanelAuth<User>, Arc<Page>) + Send + Sync;

#[derive(Clone)]
struct Profile<User> {
    #[cfg(feature = "agents")]
    name: laravel::model::Column<User, String>,
    #[cfg(feature = "agents")]
    requester: RequesterCheck,
    #[cfg(feature = "database")]
    missing_verification_column: bool,
    page: Arc<ProfilePage<User>>,
    routes: Arc<ProfileRoutes<User>>,
}

#[derive(Clone)]
pub(super) struct Accounts<User> {
    pub(super) login: bool,
    pub(super) requires_login: bool,
    pub(super) access: Option<Arc<dyn PanelAccess<User>>>,
    pub(super) routes: fn(&mut Router, &Arc<Settings>, &Arc<Self>, &mut MiddlewareGroup),
    #[cfg(feature = "database")]
    pub(super) protect_api: fn(&mut MiddlewareGroup, Arc<Settings>, Arc<Self>),
    pub(super) verification: Option<Verification<User>>,
    pub(super) multi_factor: Box<multi_factor::Configuration<User>>,
    pub(super) revealable_passwords: Prop<bool>,
    logout_action: Arc<dyn Fn(Action) -> Action + Send + Sync>,
    pub(super) requires_verification: Arc<dyn PanelAccess<User>>,
    #[cfg(feature = "database")]
    pub(super) find_user: super::inspection::FindUser,
    #[cfg(feature = "agents")]
    pub(super) restore_user: fn(&Self, &mut Request, &User) -> laravel::Result<()>,
    registration: Option<Arc<dyn Fn(Form) -> Form + Send + Sync>>,
    profile: Option<Profile<User>>,
    profile_action: Option<Arc<dyn Fn(Action) -> Action + Send + Sync>>,
    #[cfg(feature = "database")]
    email_change: email_change::Settings<User>,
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
                middleware.append(PanelAuth {
                    panel,
                    accounts,
                    api: true,
                });
            },
            verification: None,
            multi_factor: Box::default(),
            requires_verification: Arc::new(false),
            #[cfg(feature = "database")]
            find_user: |id| Box::pin(super::inspection::find_user::<User>(id)),
            #[cfg(feature = "agents")]
            restore_user: |accounts, request, user| {
                request
                    .extensions_mut()
                    .insert(Participant(audience::identify(user)?));
                request.extensions_mut().insert(PanelUser(user.clone()));
                if let Some(profile) = &accounts.profile {
                    request.extensions_mut().insert(profile.requester);
                }
                crate::history::identify(request, user);
                crate::notifications::identify(request, user)
            },
            revealable_passwords: true.into(),
            logout_action: Arc::new(|action| action),
            registration: None,
            profile: None,
            profile_action: None,
            #[cfg(feature = "database")]
            email_change: email_change::Settings::default(),
            recipient: None,
            pages: Box::default(),
            build_pages: Self::build_pages,
            resolved: OnceLock::new(),
        }
    }

    pub(super) fn pages(&self, panel: &Settings) -> &[Arc<Page>] {
        self.resolved
            .get_or_init(|| (self.build_pages)(self, panel))
    }

    pub(super) fn profile_action(&self, panel: &Settings) -> Option<(Arc<Page>, Schema)> {
        let page = self
            .pages(panel)
            .iter()
            .find(|page| page.slug() == PROFILE)?;
        let mut action = Action::new(PROFILE)
            .label(page.title_prop())
            .color(Color::Gray)
            .url(panel.route(PROFILE));
        if let Some(configure) = &self.profile_action {
            action = configure(action);
        }
        Some((Arc::clone(page), Schema::new([action.url_only()])))
    }

    pub(super) fn actions(&self, panel: &Settings) -> Schema {
        let logout = Action::new("logout")
            .label(Prop::translated(
                "filament-panels::layout.actions.logout.label",
            ))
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

    pub(super) fn authorize(&self, user: &User) -> laravel::Result<()>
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

    pub(super) fn needs_verification(&self, user: &User) -> bool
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
    api: bool,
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

    async fn destination(&self, request: &Request, user: &User) -> laravel::Result<String> {
        if (request.uri().path() == self.panel.route(LOGIN)
            || request.uri().path()
                == self
                    .panel
                    .route(&self.accounts.multi_factor.challenge_slug()))
            && let Some(link) = request
                .session()?
                .pull::<String>(&self.session_key("verification"))
        {
            return Ok(link);
        }
        if self.accounts.needs_verification(user) {
            return Ok(self.panel.route(PROMPT));
        }
        if let Some(screen) = self.accounts.multi_factor.screen(request, user).await? {
            return Ok(self.panel.route(&screen));
        }
        let intended = request
            .session()?
            .pull::<String>(&self.session_key("intended"));
        Ok(intended.unwrap_or_else(|| self.panel.path.clone()))
    }

    async fn redirect(&self, request: &Request, user: &User) -> laravel::Result<Redirect> {
        self.destination(request, user).await.map(Redirect::to)
    }

    async fn show(&self, mut request: Request, page: &Page) -> laravel::Result<Response> {
        let slug = page.slug();
        if let Some(user) = request.user::<User>().await? {
            self.accounts.authorize(&user)?;
            if slug != PROMPT || !self.accounts.unverified(&user) {
                return Ok(self.redirect(&request, &user).await?.into_response());
            }
        } else if slug == PROMPT {
            return Ok(self.redirect_guest(&request, None)?.into_response());
        }

        if slug == RESET {
            let link = request.query::<ResetLink>().await?;
            request.extensions_mut().insert(link);
        }
        let context = Context::for_page(request, Arc::clone(&self.panel), page).await?;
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
        let context = Context::for_page(request, Arc::clone(&self.panel), page).await?;
        let request = context.request();
        match dispatch(page, &context, Host::Page(Some("form"))).await {
            Ok(Some(response)) => return Ok(response),
            Ok(None) => {}
            Err(error) => {
                if slug == LOGIN && error.downcast_ref::<TwoFactorRequired>().is_some() {
                    // Resume the panel's own redirect after the application's challenge.
                    request
                        .session()?
                        .put("url.intended", self.panel.route(LOGIN));
                }
                return Err(error);
            }
        }

        if matches!(slug, LOGIN | REGISTER)
            && let Some(user) = request.user::<User>().await?
        {
            self.accounts.authorize(&user)?;
            return Ok(self.redirect(request, &user).await?.into_response());
        }
        if slug == LOGIN
            && request
                .session()?
                .has(&self.session_key("multiFactor.login"))
        {
            return Ok(Redirect::to(
                self.panel
                    .route(&self.accounts.multi_factor.challenge_slug()),
            )
            .into_response());
        }

        Ok(
            Redirect::to(self.panel.route(if slug == RESET { LOGIN } else { slug }))
                .into_response(),
        )
    }
}

#[derive(Clone)]
pub(crate) struct PanelUser<User>(pub(crate) User);

#[cfg(feature = "agents")]
#[derive(Clone)]
pub(crate) struct ProfileName(pub(crate) String);

#[cfg(feature = "agents")]
#[derive(Clone, Copy)]
pub(crate) struct RequesterCheck(pub(crate) fn(&Request, &Request) -> bool);

#[cfg(feature = "agents")]
impl RequesterCheck {
    pub(crate) fn model<User: laravel::model::Model>() -> Self {
        Self(|bound, current| {
            let Some((bound, current)) = bound
                .extension::<PanelUser<User>>()
                .zip(current.extension::<PanelUser<User>>())
            else {
                return false;
            };
            User::META
                .columns
                .iter()
                .all(|column| (column.value)(&bound.0) == (column.value)(&current.0))
        })
    }
}

impl<User: Authenticatable> Middleware for PanelAuth<User> {
    async fn handle(&self, mut request: Request, next: Next) -> laravel::Result<Response> {
        let Some(user) = request.user::<User>().await? else {
            return Ok(self
                .redirect_guest(&request, Some("intended"))?
                .into_response());
        };
        self.accounts.authorize(&user)?;
        let screen = if self.accounts.needs_verification(&user) {
            Some(PROMPT.to_owned())
        } else if self.api {
            None
        } else {
            self.accounts.multi_factor.screen(&request, &user).await?
        };
        if let Some(screen) = screen {
            if request.method() != "GET" || request.expects_json() {
                return Err(laravel::abort(403));
            }
            self.remember(&request, "intended")?;
            return Ok(Redirect::to(self.panel.route(&screen)).into_response());
        }
        crate::notifications::identify(&mut request, &user)?;
        #[cfg(feature = "database")]
        request
            .extensions_mut()
            .insert(Participant(audience::identify(&user)?));
        #[cfg(feature = "database")]
        crate::history::identify(&mut request, &user);
        #[cfg(feature = "agents")]
        if let Some(profile) = &self.accounts.profile {
            let name = profile.name.get(&user);
            if !name.trim().is_empty() {
                request.extensions_mut().insert(ProfileName(name.clone()));
            }
            // A task offers contextual tools only when the worker can recheck the requester.
            request.extensions_mut().insert(profile.requester);
        }
        request.extensions_mut().insert(PanelUser(user));
        request.extensions_mut().insert(Arc::clone(&self.accounts));
        Ok(next.run(request).await)
    }
}

#[cfg(feature = "database")]
pub(crate) fn allows_participant<User: Authenticatable>(request: &Request, user: &User) -> bool {
    request
        .extension::<Arc<Accounts<User>>>()
        .is_some_and(|accounts| accounts.allows(user) && !accounts.needs_verification(user))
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
        api: false,
    };
    protected.append(handler.clone());
    for page in accounts.pages(panel) {
        if accounts.multi_factor.is_page(page) {
            multi_factor::routes(route, &handler, page);
            continue;
        }
        if page.slug() == PROFILE {
            if let Some(profile) = &accounts.profile {
                (profile.routes)(route, handler.clone(), Arc::clone(page));
            }
            continue;
        }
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

    if !accounts.login {
        return;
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

pub(crate) fn digest(value: impl AsRef<[u8]>) -> String {
    let mut digest = String::with_capacity(64);
    for byte in Sha256::digest(value) {
        write!(digest, "{byte:02x}").expect("writing to a string");
    }
    digest
}

pub(crate) async fn throttle_custom_login(
    request: &Request,
    input: &Map<String, Value>,
) -> laravel::Result<()> {
    let email = input
        .get("email")
        .and_then(Value::as_str)
        .unwrap_or_default();
    let key = format!(
        "filament:auth:login:{}:{}",
        request.ip_network(),
        digest(email.to_lowercase())
    );
    throttle(request, &key, Limit::per_minute(6)).await
}

async fn throttle(request: &Request, key: &str, limit: Limit) -> laravel::Result<()> {
    if let Err(error) = rate_limit::attempt(key, limit).await? {
        if request.header("x-inertia").is_some() {
            return Err(InvalidInput::new()
                .with(
                    "rateLimit",
                    crate::localization::get("filament-panels::auth/messages.throttled"),
                )
                .into());
        }
        return Err(error.into());
    }
    Ok(())
}

impl<User: Authenticatable> Middleware for AccountPost<User> {
    async fn handle(&self, mut request: Request, next: Next) -> laravel::Result<Response> {
        let key = format!("filament:auth:{}:{}", self.slug, request.ip_network());
        let attempt = if self.slug == PROFILE {
            let user = request.user::<User>().await?.or_abort(401)?;
            #[cfg(feature = "database")]
            super::continuation(
                &mut request,
                &self.auth.panel.id,
                (PROFILE, user.auth_id()),
                403,
            )?;
            if is_component_request(&mut request).await? {
                if self.auth.accounts.multi_factor.enabled() && is_json(&request) {
                    multi_factor::require_json_response(&request)?;
                }
                return Ok(next.run(request).await);
            }
            let account = digest(serde_json::to_vec(&user.auth_id())?);
            let limit = Limit::per_minute(5);
            let account_key = format!("filament:auth:profile:account:{account}");
            match throttle(&request, &account_key, limit).await {
                Ok(()) => throttle(&request, &key, limit).await,
                Err(error) => Err(error),
            }
        } else if self.slug == LOGIN && !is_component_request(&mut request).await? {
            // The resolved form determines whether Laravel throttles the login.
            Ok(())
        } else {
            throttle(&request, &key, Limit::per_minute(6)).await
        };
        if let Err(error) = attempt {
            return validation_redirect(&request, error).map(IntoResponse::into_response);
        }

        // Check access before the upload middleware resolves any components.
        let user = request.user::<User>().await?;
        if self.slug == PROMPT {
            let user = user.or_abort(401)?;
            self.auth.accounts.authorize(&user)?;
            if !self.auth.accounts.unverified(&user) {
                return Ok(self.auth.redirect(&request, &user).await?.into_response());
            }
        } else if self.slug != PROFILE && user.is_some() {
            return Err(laravel::abort(403));
        }
        Ok(next.run(request).await)
    }
}

// Match `dispatch`: uploads and component methods aren't direct submissions.
async fn is_component_request(request: &mut Request) -> laravel::Result<bool> {
    if request.headers().contains_key("x-filament-upload") {
        return Ok(true);
    }
    if request.headers().contains_key("x-filament-form") || !is_json(request) {
        return Ok(false);
    }
    request.load_input().await?;
    let input: Map<String, Value> = request.parse()?;
    Ok(input.contains_key("component") && input.contains_key("method"))
}

#[laravel::query]
#[derive(Clone)]
struct ResetLink {
    #[default]
    email: String,
    #[default]
    token: String,
}
