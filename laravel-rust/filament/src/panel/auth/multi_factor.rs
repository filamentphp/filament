mod authentication;
mod providers;

use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::axum::http::request::Parts;
use laravel::http::{IntoResponse, Middleware, Next, Redirect, Request, Response};
use laravel::routing::Router;
use laravel_http::auth::{Registry, services};
use serde::{Deserialize, Serialize};

use self::authentication::Authentication;
use self::providers::EmailService;
pub use self::providers::{
    AppAuthentication, EmailAuthentication, EmailCodeProvider, MultiFactorProviders,
};
use super::{
    AccountRequest, Accounts, AuthPage, Host, LOGIN, PROMPT, Panel, PanelAccess, PanelAuth,
    ResolvedPages, Settings, dispatch, method_middleware,
};
use crate::actions::Action;
use crate::props::Prop;
#[cfg(feature = "database")]
use crate::schemas::Section;
use crate::schemas::{CustomComponent, Text};
use crate::{Context, Page, Schema};

const SETUP: &str = "setup";
const CHALLENGE: &str = "challenge";
const SETUP_TITLE: &str =
    "filament-panels::auth/multi-factor/pages/set-up-required-multi-factor-authentication.title";
const CHALLENGE_TITLE: &str = "filament-panels::auth/pages/login.multi_factor.title";
type FactorPage = AuthPage<Schema, CustomComponent>;

#[derive(Clone)]
pub(in crate::panel) struct Configuration<User> {
    providers: MultiFactorProviders<User>,
    required: Arc<dyn PanelAccess<User>>,
    prefix: String,
    slug: String,
    setup: Option<FactorPage>,
    challenge: FactorPage,
}

impl<User: 'static> Configuration<User> {
    pub(in crate::panel) fn enabled(&self) -> bool {
        !self.providers.empty()
    }

    pub(in crate::panel) fn problem(&self) -> Option<&'static str> {
        if self.required.fixed() == Some(true) && (!self.enabled() || self.setup.is_none()) {
            return Some("required multi-factor authentication needs a provider and a setup page");
        }
        if self.providers.email.is_some() && EmailService::<User>::registered().is_none() {
            return Some("email authentication requires `EmailAuthentication::register()`");
        }
        if self.enabled() && self.setup.is_some() && self.slug == CHALLENGE {
            return Some("the multi-factor setup and challenge pages need different slugs");
        }
        None
    }

    fn setup_slug(&self) -> String {
        format!("{}/{}", self.prefix, self.slug)
    }

    pub(super) fn challenge_slug(&self) -> String {
        format!("{}/{CHALLENGE}", self.prefix)
    }

    pub(super) fn is_page(&self, page: &Page) -> bool {
        self.enabled()
            && (page.slug() == self.challenge_slug()
                || (self.setup.is_some() && page.slug() == self.setup_slug()))
    }

    pub(super) fn add_pages(&self, pages: &mut ResolvedPages, panel: &Settings, login: bool)
    where
        User: Authenticatable,
    {
        if !self.enabled() {
            return;
        }
        if let Some(setup) = &self.setup
            && self.slug != CHALLENGE
        {
            let message = Text::new(Prop::translated(
                "filament-panels::auth/multi-factor/pages/set-up-required-multi-factor-authentication.subheading",
            ));
            pages.push(
                setup.page(&self.setup_slug(), Schema::center(message), |_| {
                    component::<User>(SETUP)
                }),
            );
        }
        let message = Text::new(Prop::translated(
            "filament-panels::auth/pages/login.multi_factor.subheading",
        ));
        let subheading = if login {
            Schema::center((
                message,
                Action::new(LOGIN)
                    .label(Prop::translated("filament-panels::auth/pages/password-reset/request-password-reset.actions.login.label"))
                    .link()
                    .url(panel.route(LOGIN))
                    .visible(|context: Context| async move {
                        Ok(context.request().user::<User>().await?.is_none())
                    }),
            ))
        } else {
            Schema::center(message)
        };
        pages.push(
            self.challenge
                .page(&self.challenge_slug(), subheading, |_| {
                    component::<User>(CHALLENGE)
                }),
        );
    }

    pub(super) async fn screen(
        &self,
        request: &Request,
        user: &User,
    ) -> laravel::Result<Option<String>>
    where
        User: Authenticatable,
    {
        if !self.enabled() {
            if self.required.allows(user) {
                return Err(laravel::abort(403));
            }
            // Laravel can challenge an enrolled authenticator, but can't issue the
            // application's email codes on a panel without a challenge page.
            if user.two_factor().is_none()
                && let Some(email) = EmailService::<User>::registered()
                && (email.handle)(user, providers::EmailOperation::Enabled).await?
            {
                return Err(laravel::abort(403));
            }
            return Ok(None);
        }
        Authentication::new(self, user)
            .await?
            .screen(self, request, true)
    }

    pub(super) async fn start_challenge(
        &self,
        context: &Context,
        user: &User,
        remember: bool,
    ) -> laravel::Result<bool>
    where
        User: Authenticatable,
    {
        let request = context.request();
        if !self.enabled() {
            self.screen(request, user).await?;
            return Ok(false);
        }
        let state = Authentication::new(self, user).await?;
        if state.screen(self, request, false)? != Some(self.challenge_slug()) {
            return Ok(false);
        }
        let session = request.session()?;
        session.regenerate()?;
        session.put(
            &format!("filament.{}.multiFactor.login", context.panel.id),
            PendingLogin {
                id: user.auth_id(),
                remember,
                fingerprint: state.fingerprint(request)?,
                expires: now() + 300,
            },
        );
        Ok(true)
    }
}

impl<User> Default for Configuration<User> {
    fn default() -> Self {
        Self {
            providers: MultiFactorProviders::default(),
            required: Arc::new(false),
            prefix: "multi-factor-authentication".to_owned(),
            slug: "set-up".to_owned(),
            setup: Some(AuthPage::new(SETUP_TITLE)),
            challenge: AuthPage::new(CHALLENGE_TITLE),
        }
    }
}

impl<User: Authenticatable, Tenant> Panel<User, Tenant> {
    /// Offers one method, two methods in order, or a callback selecting methods for each user.
    /// Each declaration makes enrollment optional until `requires_multi_factor_authentication()`.
    #[must_use]
    pub fn multi_factor_authentication(
        mut self,
        providers: impl Into<MultiFactorProviders<User>>,
    ) -> Self {
        let configuration = &mut self.accounts_mut().multi_factor;
        configuration.providers = providers.into();
        configuration.required = Arc::new(false);
        self
    }

    /// Removes the panel's methods and setup requirement, keeping Laravel's login challenge.
    #[must_use]
    pub fn without_multi_factor_authentication(mut self) -> Self {
        let configuration = &mut self.accounts_mut().multi_factor;
        configuration.providers = MultiFactorProviders::default();
        configuration.required = Arc::new(false);
        configuration.setup = Some(AuthPage::new(SETUP_TITLE));
        configuration.challenge = AuthPage::new(CHALLENGE_TITLE);
        self
    }

    /// Requires enrollment for all users or for users matching a predicate.
    #[must_use]
    pub fn requires_multi_factor_authentication(
        mut self,
        condition: impl PanelAccess<User>,
    ) -> Self {
        self.accounts_mut().multi_factor.required = Arc::new(condition);
        self
    }

    /// Sets the route prefix shared by the setup and challenge pages.
    #[must_use]
    pub fn multi_factor_authentication_route_prefix(mut self, prefix: impl AsRef<str>) -> Self {
        prefix
            .as_ref()
            .trim_matches('/')
            .clone_into(&mut self.accounts_mut().multi_factor.prefix);
        self
    }

    /// Sets the setup page's slug beneath the multi-factor route prefix.
    #[must_use]
    pub fn set_up_required_multi_factor_authentication_route_slug(
        mut self,
        slug: impl AsRef<str>,
    ) -> Self {
        slug.as_ref()
            .trim_matches('/')
            .clone_into(&mut self.accounts_mut().multi_factor.slug);
        self
    }

    /// Returns the tenant-independent setup URL, if the panel provides one.
    #[must_use]
    pub fn set_up_required_multi_factor_authentication_url(&self) -> Option<String> {
        let configuration = &self.accounts.as_ref()?.multi_factor;
        (configuration.enabled() && configuration.setup.is_some())
            .then(|| self.settings.route(&configuration.setup_slug()))
    }

    /// Customizes the required setup page without changing its access checks.
    #[must_use]
    pub fn set_up_required_multi_factor_authentication_page(
        mut self,
        configure: impl FnOnce(FactorPage) -> FactorPage,
    ) -> Self {
        self.accounts_mut().multi_factor.setup = Some(configure(AuthPage::new(SETUP_TITLE)));
        self
    }

    /// Disables the separate setup page when enrollment is optional.
    #[must_use]
    pub fn without_set_up_required_multi_factor_authentication_page(mut self) -> Self {
        self.accounts_mut().multi_factor.setup = None;
        self
    }

    /// Customizes the verification page shown before entering this panel.
    #[must_use]
    pub fn multi_factor_challenge_page(
        mut self,
        configure: impl FnOnce(FactorPage) -> FactorPage,
    ) -> Self {
        self.accounts_mut().multi_factor.challenge = configure(AuthPage::new(CHALLENGE_TITLE));
        self
    }
}

#[derive(Serialize, Deserialize)]
struct PendingLogin<Id> {
    id: Id,
    remember: bool,
    fingerprint: String,
    expires: i64,
}

fn now() -> i64 {
    laravel::now().timestamp().as_second()
}

struct Guard<User> {
    auth: PanelAuth<User>,
    slug: String,
}

impl<User: Authenticatable> Middleware for Guard<User> {
    async fn handle(&self, mut request: Request, next: Next) -> laravel::Result<Response> {
        let configuration = &self.auth.accounts.multi_factor;
        let setup = self.slug == configuration.setup_slug();
        let mut pending = None;
        let user = if let Some(user) = request.user::<User>().await? {
            user
        } else if setup {
            return Ok(self.auth.redirect_guest(&request, None)?.into_response());
        } else {
            let login = request
                .session()?
                .get::<PendingLogin<User::Id>>(&self.auth.session_key("multiFactor.login"))
                .filter(|login| login.expires > now())
                .or_abort(401)?;
            let services = services(request.extensions_mut())?;
            let definition = services.resolve::<Registry>().await?.definition::<User>()?;
            let user = (definition.provider)(services)
                .await?
                .find(&login.id)
                .await?
                .or_abort(401)?;
            pending = Some(login);
            user
        };
        self.auth.accounts.authorize(&user)?;
        if setup && self.auth.accounts.needs_verification(&user) {
            if request.method() != "GET" || request.expects_json() {
                return Err(laravel::abort(403));
            }
            return Ok(Redirect::to(self.auth.panel.route(PROMPT)).into_response());
        }
        let state = Authentication::new(configuration, &user).await?;
        if let Some(login) = &pending
            && login.fingerprint != state.fingerprint(&request)?
        {
            return Err(laravel::abort(401));
        }
        if state
            .screen(configuration, &request, pending.is_none())?
            .as_ref()
            != Some(&self.slug)
        {
            return Err(laravel::abort(403));
        }
        if request.method() == "POST" {
            require_json_response(&request)?;
        }
        request
            .extensions_mut()
            .insert(Arc::clone(&self.auth.accounts));
        request.extensions_mut().insert(state);
        Ok(next.run(request).await)
    }
}

// Reject HTML before method validation can flash nested passwords or codes as old input.
pub(super) fn require_json_response(request: &Request) -> laravel::Result<()> {
    if !request.expects_json() {
        return Err(laravel::abort(406));
    }
    Ok(())
}

pub(super) fn routes<User: Authenticatable>(
    router: &mut Router,
    auth: &PanelAuth<User>,
    page: &Arc<Page>,
) {
    let url = auth.panel.url(page);
    let show = auth.clone();
    let get_page = Arc::clone(page);
    let guard = || Guard {
        auth: auth.clone(),
        slug: page.slug().to_owned(),
    };
    router
        .get(&url, move |request: Request| async move {
            let context = Context::for_page(request, Arc::clone(&show.panel), &get_page).await?;
            let props = get_page.props(show.panel.url(&get_page), &context).await?;
            let signed_in = context.request().user::<User>().await?.is_some();
            show.panel
                .render_page(&context, props, None, signed_in)
                .await
        })
        .middleware(guard());

    let submit = auth.clone();
    let post_page = Arc::clone(page);
    router
        .post(&url, move |parts: Parts, mut request: Request| async move {
            request.extensions_mut().insert(AccountRequest {
                accounts: submit.accounts,
                parts,
            });
            let context = Context::for_page(request, submit.panel, &post_page).await?;
            let mut response = dispatch(&post_page, &context, Host::Page(None))
                .await?
                .or_abort(404)?;
            response
                .headers_mut()
                .insert("cache-control", "no-store".parse()?);
            Ok::<_, laravel::Error>(response)
        })
        .middleware(guard())
        .middleware(method_middleware(page, &auth.panel));
}

#[cfg(feature = "database")]
/// The built-in method management section for a custom profile page layout.
#[must_use]
pub fn multi_factor_authentication_section<User: Authenticatable>() -> Section {
    Section::new(Prop::translated(
        "filament-panels::auth/pages/edit-profile.multi_factor_authentication.label",
    ))
    .compact(true)
    .secondary(true)
    .visible(has_providers::<User>)
    .schema([component::<User>(super::PROFILE)])
}

#[cfg(feature = "database")]
async fn has_providers<User: Authenticatable>(context: Context) -> laravel::Result<bool> {
    let request = context.request();
    if request.uri().path() != context.panel.route(super::PROFILE) {
        return Ok(false);
    }
    let Some(accounts) = request.extension::<Arc<Accounts<User>>>() else {
        return Ok(false);
    };
    let user = request.user::<User>().await?.or_abort(401)?;
    Ok(accounts.profile.is_some() && !accounts.multi_factor.providers.resolve(&user).empty())
}

fn component<User: Authenticatable>(mode: &'static str) -> CustomComponent {
    CustomComponent::new(
        "multi-factor-authentication",
        move |context: Context| async move {
            let accounts = context
                .request()
                .extension::<Arc<Accounts<User>>>()
                .or_abort(403)?;
            let state = Authentication::<User>::current(&context).await?;
            Ok(state.props(mode, accounts.revealable_passwords.resolve(&context).await?))
        },
    )
    .key("multiFactorAuthentication")
    .write_method("authenticate", move |context: Context, input| async move {
        if mode == super::PROFILE
            && context.request().uri().path() != context.panel.route(super::PROFILE)
        {
            return Err(laravel::abort(403));
        }
        Authentication::<User>::current(&context)
            .await?
            .authenticate(&context, mode, input)
            .await
    })
}
