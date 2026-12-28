use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Auth, TwoFactor, TwoFactorAuthenticatable};
use laravel::axum::{RequestPartsExt, http::request::Parts};
use laravel::container::Registrar;
use laravel::hash::Password;
use laravel::http::Request;
use laravel::mail::Address;
use laravel_core::context::{Context, Internals};
use laravel_http::auth::{AuthCache, RequestUser};
use percent_encoding::{NON_ALPHANUMERIC, utf8_percent_encode};
use serde_json::{Value, json};

use super::super::digest;
use crate::forms::BoxFuture;

/// Laravel's authenticator app, with recovery codes disabled by default.
#[derive(Clone, Copy, Debug)]
pub struct AppAuthentication {
    pub(super) recoverable: bool,
    pub(super) regenerable: bool,
}

impl AppAuthentication {
    /// Offers six-digit authenticator codes.
    #[must_use]
    pub fn new() -> Self {
        Self {
            recoverable: false,
            regenerable: true,
        }
    }

    /// Shows newly issued recovery codes and allows each to be used once.
    #[must_use]
    pub fn recoverable(mut self, condition: bool) -> Self {
        self.recoverable = condition;
        self
    }

    /// Allows replacing the whole set when recovery codes are enabled.
    #[must_use]
    pub fn regenerable_recovery_codes(mut self, condition: bool) -> Self {
        self.regenerable = condition;
        self
    }
}

impl Default for AppAuthentication {
    fn default() -> Self {
        Self::new()
    }
}

pub(super) enum Operation {
    Begin,
    Confirm(Password, String),
    Verify(Password),
    Disable,
    Regenerate,
}

type Native<User> = fn(Parts, User, Operation) -> BoxFuture<'static, (User, Value)>;

async fn native<User: TwoFactorAuthenticatable>(
    mut parts: Parts,
    user: User,
    operation: Operation,
) -> laravel::Result<(User, Value)> {
    if matches!(operation, Operation::Disable | Operation::Regenerate) {
        // `verify()` consumes the code without updating the guard's cached user. Use its
        // returned credentials for Laravel's compare-and-swap on the following write.
        parts.extensions.insert(AuthCache::default());
        // tenantquery:allow insert: Set the user in the request extensions.
        RequestUser::insert(&mut parts.extensions, user.clone());
    }
    let factor = parts.extract::<TwoFactor<User>>().await?;
    match operation {
        Operation::Verify(code) => return Ok((factor.verify(&user, &code).await?, json!({}))),
        Operation::Begin => {
            // Discard any earlier unconfirmed key, including setup on another panel.
            factor.disable().await?;
            factor.enable().await?;
            let pending = factor.pending()?.or_abort(403)?;
            let svg = pending.qr_code_svg()?;
            let image = utf8_percent_encode(&svg, NON_ALPHANUMERIC);
            return Ok((
                user,
                json!({"secret": pending.secret(), "qrCode": format!("data:image/svg+xml,{image}")}),
            ));
        }
        Operation::Confirm(code, expected) => {
            if digest(factor.pending()?.or_abort(403)?.secret()) != expected {
                return Err(laravel::abort(403));
            }
            factor.confirm(&code).await?;
        }
        Operation::Disable => factor.disable().await?,
        Operation::Regenerate => factor.regenerate_recovery_codes().await?,
    }
    let updated = parts
        .extract::<Auth<User>>()
        .await?
        .user()
        .await?
        .or_abort(403)?;
    Ok((updated, json!({})))
}

/// The application's enrollment store and single-use email code service.
pub trait EmailCodeProvider<User>: Send + Sync + 'static {
    /// Whether this account has enabled email codes, independently of email verification.
    fn is_enabled(&self, user: &User) -> impl Future<Output = laravel::Result<bool>> + Send;
    /// Issues a fresh, time-limited code for this account and session.
    fn send(
        &self,
        request: &Request,
        user: &User,
    ) -> impl Future<Output = laravel::Result<()>> + Send;
    /// Verifies and consumes a code in the same account and session.
    fn verify(
        &self,
        request: &Request,
        user: &User,
        code: &str,
    ) -> impl Future<Output = laravel::Result<bool>> + Send;
    /// Persists enrollment after a successful confirmation.
    fn enable(&self, user: &User) -> impl Future<Output = laravel::Result<()>> + Send;
    /// Removes enrollment and invalidates outstanding codes.
    fn disable(&self, user: &User) -> impl Future<Output = laravel::Result<()>> + Send;
}

pub(super) enum EmailOperation<'a> {
    Enabled,
    Send(&'a Request),
    Verify(&'a Request, &'a str),
    Enable,
    Disable,
}

type EmailHandler<User> =
    dyn for<'a> Fn(&'a User, EmailOperation<'a>) -> BoxFuture<'a, bool> + Send + Sync;

pub(super) struct EmailService<User> {
    pub(super) handle: Arc<EmailHandler<User>>,
    pub(super) address: fn(&User) -> Address,
}

impl<User: 'static> EmailService<User> {
    pub(super) fn registered() -> Option<Arc<Self>> {
        Context::expect("email authentication").services().built()
    }
}

/// Email authentication backed by an application-supplied code service.
#[derive(Clone, Copy, Debug, Default)]
pub struct EmailAuthentication;

impl EmailAuthentication {
    /// Offers email codes on this panel.
    #[must_use]
    pub fn new() -> Self {
        Self
    }

    /// Registers the application's enrollment store and code service for every panel.
    pub fn register<User: Send + Sync + 'static>(
        services: &mut Registrar,
        provider: impl EmailCodeProvider<User>,
    ) where
        for<'a> &'a User: Into<Address>,
    {
        let provider = Arc::new(provider);
        services.instance(EmailService::<User> {
            address: |user| user.into(),
            handle: Arc::new(move |user, operation| {
                let provider = Arc::clone(&provider);
                Box::pin(async move {
                    match operation {
                        EmailOperation::Enabled => return provider.is_enabled(user).await,
                        EmailOperation::Send(request) => provider.send(request, user).await?,
                        EmailOperation::Verify(request, code) => {
                            return provider.verify(request, user, code).await;
                        }
                        EmailOperation::Enable => provider.enable(user).await?,
                        EmailOperation::Disable => provider.disable(user).await?,
                    }
                    Ok(true)
                })
            }),
        });
    }
}

/// A single method, a pair in display order, or a callback selecting methods for the user.
#[derive(Clone)]
pub struct MultiFactorProviders<User> {
    pub(super) app: Option<AppAuthentication>,
    pub(super) native: Option<Native<User>>,
    pub(super) account: Option<fn(&User) -> &str>,
    pub(super) email: Option<EmailAuthentication>,
    pub(super) email_first: bool,
    select: Option<Arc<Selector<User>>>,
}

type Selector<User> = dyn Fn(&User) -> MultiFactorProviders<User> + Send + Sync;

impl<User> MultiFactorProviders<User> {
    pub(super) fn empty(&self) -> bool {
        self.select.is_none() && self.app.is_none() && self.email.is_none()
    }

    pub(super) fn resolve(&self, user: &User) -> Self
    where
        User: Clone,
    {
        match &self.select {
            Some(select) => select(user),
            None => self.clone(),
        }
    }
}

impl<User> fmt::Debug for MultiFactorProviders<User> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("MultiFactorProviders")
            .field("app", &self.app)
            .field("email", &self.email)
            .finish_non_exhaustive()
    }
}

impl<User> Default for MultiFactorProviders<User> {
    fn default() -> Self {
        Self {
            app: None,
            native: None,
            account: None,
            email: None,
            email_first: false,
            select: None,
        }
    }
}

impl<User: TwoFactorAuthenticatable> From<AppAuthentication> for MultiFactorProviders<User> {
    fn from(app: AppAuthentication) -> Self {
        Self {
            app: Some(app),
            native: Some(|parts, user, operation| Box::pin(native(parts, user, operation))),
            account: Some(User::two_factor_account),
            ..Self::default()
        }
    }
}

impl<User> From<EmailAuthentication> for MultiFactorProviders<User> {
    fn from(email: EmailAuthentication) -> Self {
        Self {
            email: Some(email),
            ..Self::default()
        }
    }
}

impl<User: TwoFactorAuthenticatable> From<(AppAuthentication, EmailAuthentication)>
    for MultiFactorProviders<User>
{
    fn from((app, email): (AppAuthentication, EmailAuthentication)) -> Self {
        Self {
            email: Some(email),
            ..app.into()
        }
    }
}

impl<User: TwoFactorAuthenticatable> From<(EmailAuthentication, AppAuthentication)>
    for MultiFactorProviders<User>
{
    fn from((email, app): (EmailAuthentication, AppAuthentication)) -> Self {
        Self {
            email_first: true,
            ..(app, email).into()
        }
    }
}

impl<User, F, Methods> From<F> for MultiFactorProviders<User>
where
    F: Fn(&User) -> Methods + Send + Sync + 'static,
    Methods: Into<Self>,
{
    fn from(select: F) -> Self {
        Self {
            select: Some(Arc::new(move |user| select(user).into())),
            ..Self::default()
        }
    }
}
