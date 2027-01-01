use std::sync::Arc;

use laravel::auth::Authenticatable;
use laravel::http::{Redirect, Request};
use laravel::mail::{self, Address, Mailable, Message};
use laravel::model::{self, Model, UpdateBuilder};
use laravel::rate_limit::{self, Limit};
use laravel::routing::Router;
use laravel::time::ToSpan;
use laravel::{OrAbort, cache, crypt, db, event};
use laravel_http::routing::signed;

use super::{PROFILE, Panel, PanelAccess, PanelAuth, ProfileColumns, digest};
use crate::Context;
use crate::notifications::Notification;

fn stale_notification() -> Notification {
    Notification::new()
        .title(crate::localization::get("filament-panels::auth/http/controllers/email-change-verification-controller.notifications.stale.title"))
        .danger()
}

fn unavailable_notification() -> Notification {
    Notification::new()
        .title(crate::localization::get("filament-panels::auth/http/controllers/email-change-verification-controller.notifications.unavailable.title"))
        .body(crate::localization::get("filament-panels::auth/http/controllers/email-change-verification-controller.notifications.unavailable.body"))
        .danger()
}

pub(super) fn requested_notification(email: &str) -> Notification {
    Notification::new()
        .title(crate::localization::get("filament-panels::auth/pages/edit-profile.notifications.email_change_verification_sent.title"))
        .body(crate::localization::replace("filament-panels::auth/pages/edit-profile.notifications.email_change_verification_sent.body", &[("email", email.to_owned())]))
        .success()
}

fn blocked_notification(email: &str) -> Notification {
    Notification::new()
        .title(crate::localization::get("filament-panels::auth/http/controllers/block-email-change-verification-controller.notifications.blocked.title"))
        .body(crate::localization::replace("filament-panels::auth/http/controllers/block-email-change-verification-controller.notifications.blocked.body", &[("email", email.to_owned())]))
        .success()
        .persistent(true)
}

fn changed_notification(email: &str) -> Notification {
    Notification::new()
        .title(crate::localization::get("filament-panels::auth/http/controllers/email-change-verification-controller.notifications.verified.title"))
        .body(crate::localization::replace("filament-panels::auth/http/controllers/email-change-verification-controller.notifications.verified.body", &[("email", email.to_owned())]))
        .success()
}

/// Dispatched after a confirmed email address change commits.
#[derive(Clone, Debug)]
pub struct EmailChangeVerified<User> {
    /// The saved account with its new address.
    pub user: User,
    /// The address before the change.
    pub previous_email: String,
}

/// A confirmation message addressed to the proposed email address.
#[derive(Debug)]
pub struct VerifyEmailChange {
    /// The temporary signed confirmation link.
    pub url: String,
}

impl Mailable for VerifyEmailChange {
    fn build(&self) -> laravel::Result<Message> {
        let line = |name: &str| {
            crate::localization::get(&format!(
                "filament-panels::auth/notifications/verify-email-change.{name}"
            ))
        };
        Ok(Message::new().subject(line("subject")).text(
            [
                line("lines.0"),
                format!("{}: {}", line("action"), self.url),
                line("lines.1"),
            ]
            .join("\n\n"),
        ))
    }
}

/// A notice sent to the original address before a pending change takes effect.
#[derive(Debug)]
pub struct NoticeOfEmailChangeRequest {
    /// The proposed address.
    pub new_email: String,
    /// The temporary signed cancellation link.
    pub url: String,
}

impl Mailable for NoticeOfEmailChangeRequest {
    fn build(&self) -> laravel::Result<Message> {
        let line = |name: &str| {
            crate::localization::replace(
                &format!(
                    "filament-panels::auth/notifications/notice-of-email-change-request.{name}"
                ),
                &[("email", self.new_email.clone())],
            )
        };
        Ok(Message::new().subject(line("subject")).text(
            [
                line("lines.0"),
                line("lines.1"),
                format!("{}: {}", line("action"), self.url),
            ]
            .join("\n\n"),
        ))
    }
}

#[derive(Clone)]
pub(super) struct Settings<User> {
    pub(super) condition: Option<Arc<dyn PanelAccess<User>>>,
    recipient: Option<fn(&User) -> Address>,
    prefix: String,
    slug: String,
}

impl<User: Authenticatable> Settings<User> {
    pub(super) fn enabled(&self, user: &User) -> bool {
        self.condition
            .as_ref()
            .is_some_and(|condition| condition.allows(user))
    }

    fn path(&self, panel: &super::Settings) -> String {
        panel.route(&format!("{}/{}", self.prefix, self.slug))
    }
}

impl<User> Default for Settings<User> {
    fn default() -> Self {
        Self {
            condition: None,
            recipient: None,
            prefix: "email-change-verification".to_owned(),
            slug: "verify".to_owned(),
        }
    }
}

impl<User: Authenticatable + Model, Tenant> Panel<User, Tenant> {
    /// Requires confirmation at the new address before a profile email change takes effect.
    #[must_use]
    pub fn email_change_verification(mut self, condition: impl PanelAccess<User>) -> Self
    where
        for<'a> &'a User: Into<Address>,
    {
        let settings = &mut self.accounts_mut().email_change;
        settings.condition = if condition.disabled() {
            None
        } else {
            Some(Arc::new(condition))
        };
        settings.recipient = Some(|user| user.into());
        self
    }

    /// Changes the route prefix shared by confirmation and cancellation links.
    #[must_use]
    pub fn email_change_verification_route_prefix(mut self, prefix: impl AsRef<str>) -> Self {
        prefix
            .as_ref()
            .trim_matches('/')
            .clone_into(&mut self.accounts_mut().email_change.prefix);
        self
    }

    /// Changes the verification route slug under the email change prefix.
    #[must_use]
    pub fn email_change_verification_route_slug(mut self, slug: impl AsRef<str>) -> Self {
        slug.as_ref()
            .trim_matches('/')
            .clone_into(&mut self.accounts_mut().email_change.slug);
        self
    }
}

// Panels sharing a user table also share one pending change per account.
fn account<User: Model>(user: &User) -> laravel::Result<String> {
    let connection = User::META
        .connection
        .map_or_else(db::default_connection, db::connection)?;
    let identity = serde_json::to_vec(&(
        connection.name(),
        User::META.table,
        User::META.key.get(user),
    ))?;
    Ok(digest(identity))
}

// Reserve in account row lock order. After-commit callbacks may run out of order.
pub(super) struct Reservation {
    key: String,
    version: u64,
}

type Pending = (u64, Option<String>);

impl Reservation {
    pub(super) async fn reserve<User: Model>(user: &User) -> laravel::Result<Self> {
        let key = format!("filament:auth:email_change:{}", account(user)?);
        let sequence = format!("{key}:sequence");
        let (committed, _) = cache::get::<Pending>(&key).await?.unwrap_or_default();
        let version = cache::get::<u64>(&sequence)
            .await?
            .unwrap_or_default()
            .max(committed)
            + 1;
        cache::put(&sequence, version, 2.hours()).await?;
        Ok(Self { key, version })
    }

    pub(super) async fn publish<User: Model>(
        &self,
        user: &User,
        email: model::Column<User, String>,
        pending: Option<String>,
    ) -> laravel::Result<bool> {
        cache::lock(&format!("{}:lock", self.key), 60.seconds())?
            .block(5.seconds())
            .get(async || {
                if cache::get::<Pending>(&self.key)
                    .await?
                    .is_some_and(|(version, _)| version >= self.version)
                {
                    return Ok(false);
                }
                // Another confirmation or direct edit may have committed before this callback.
                let current = account_query::<User>()
                    .use_write_connection()
                    .find(User::META.key.get(user).clone())
                    .await?
                    .is_some_and(|account| email.get(&account) == email.get(user));
                let change = (self.version, pending.filter(|_| current));
                cache::put(&self.key, change, 60.minutes()).await?;
                Ok(current)
            })
            .await
    }
}

fn account_query<User: Model>() -> db::Builder<User> {
    #[expect(
        clippy::disallowed_methods,
        reason = "account identities and login addresses are shared by every tenant"
    )]
    let query = model::__query::<User>();
    query
}

pub(super) async fn taken<User: Model>(
    user: &User,
    column: model::Column<User, String>,
    email: &str,
) -> laravel::Result<bool> {
    account_query::<User>()
        .filter(User::META.key.ne(User::META.key.get(user).clone()))
        .filter(column.eq(email.to_owned()))
        .exists()
        .await
}

pub(super) async fn send<User: Authenticatable + Model>(
    context: &Context,
    settings: &Settings<User>,
    columns: &ProfileColumns<User>,
    user: &User,
    new_email: &str,
    reservation: &Reservation,
) -> laravel::Result<bool> {
    let original = (settings.recipient.expect("email change recipient"))(user);
    let previous = columns.email.get(user);
    let mut recipient = Address::new(new_email);
    if original.email() == previous
        && let Some(name) = original.name()
    {
        recipient = recipient.with_name(name);
    }
    let identity = account(user)?;
    let pending = crypt::encrypt((&context.panel.id, previous, new_email))?;
    let token = digest(&pending);
    let path = format!("{}/{identity}/{token}", settings.path(&context.panel));
    let expires = laravel::now().timestamp().as_second() + 3600;
    let link = |suffix: &str| {
        signed::sign_path(
            &laravel::config().app,
            &context.request().origin(),
            &format!("{path}{suffix}?expires={expires}"),
        )
    };
    let notice = NoticeOfEmailChangeRequest {
        new_email: new_email.to_owned(),
        url: link("/block")?,
    };
    let verify = VerifyEmailChange { url: link("")? };
    if !reservation
        .publish(user, columns.email, Some(pending))
        .await?
    {
        return Ok(false);
    }
    mail::to(original).queue(notice).await?;
    mail::to(recipient).queue(verify).await?;
    Ok(true)
}

pub(super) fn routes<User: Authenticatable + Model>(
    router: &mut Router,
    handler: &PanelAuth<User>,
    columns: &ProfileColumns<User>,
) {
    let settings = &handler.accounts.email_change;
    if settings.condition.is_none() {
        return;
    }
    for suffix in ["", "/block"] {
        let path = format!(
            "{}/{{account}}/{{token}}{suffix}",
            settings.path(&handler.panel)
        );
        let change = handler.clone();
        let columns = columns.clone();
        router
            .get(&path, move |request: Request| async move {
                fulfill(&request, &change, &columns, !suffix.is_empty()).await
            })
            .middleware(handler.clone());
    }
}

async fn fulfill<User: Authenticatable + Model>(
    request: &Request,
    handler: &PanelAuth<User>,
    columns: &ProfileColumns<User>,
    block: bool,
) -> laravel::Result<Redirect> {
    let user = request.user::<User>().await?.or_abort(401)?;
    let identity = account(&user)?;
    if !request.has_valid_signature()
        || request.route("account") != Some(&identity)
        || !handler.accounts.email_change.enabled(&user)
    {
        return Err(laravel::abort(403));
    }
    rate_limit::attempt(
        &format!(
            "filament:auth:email-change:{identity}:{}",
            request.ip_network()
        ),
        Limit::per_minute(6),
    )
    .await??;
    let key = format!("filament:auth:email_change:{identity}");
    let result = cache::lock(&format!("{key}:lock"), 60.seconds())?
        .get(async || {
            let Some((version, Some(pending))) = cache::get::<Pending>(&key).await? else {
                return Ok(stale_notification());
            };
            let token = digest(&pending);
            let (panel, previous, email): (String, String, String) = crypt::decrypt(&pending)?;
            if panel != handler.panel.id || request.route("token") != Some(&token) {
                return Ok(stale_notification());
            }
            cache::put(&key, (version, None::<String>), 60.minutes()).await?;
            let connection = User::META
                .connection
                .map_or_else(db::default_connection, db::connection)?;
            let result = connection
                .transaction(async |transaction| {
                    let id = User::META.key.get(&user).clone();
                    let mut fresh = account_query::<User>()
                        .lock_for_update()
                        .find(id.clone())
                        .await?
                        .or_abort(403)?;
                    handler.accounts.authorize(&fresh)?;
                    if handler.accounts.needs_verification(&fresh)
                        || !handler.accounts.email_change.enabled(&fresh)
                    {
                        return Err(laravel::abort(403));
                    }
                    if columns.email.get(&fresh) != &previous || previous == email {
                        return Ok(stale_notification());
                    }
                    if block {
                        return Ok(blocked_notification(&email));
                    }
                    if taken(&fresh, columns.email, &email).await? {
                        return Ok(unavailable_notification());
                    }
                    #[expect(
                        clippy::disallowed_methods,
                        reason = "update only the signed-in account locked and authorized above"
                    )]
                    let mut update =
                        UpdateBuilder::new(&mut fresh).set(columns.email, email.clone());
                    if let Some(column) = columns.verified_at {
                        update = update.set(column, Some(laravel::now().timestamp()));
                    }
                    update.await?;
                    let user = account_query::<User>().find_or_fail(id).await?;
                    if columns.email.get(&user) != &email
                        || columns
                            .verified_at
                            .is_some_and(|column| column.get(&user).is_none())
                    {
                        return Err(laravel::abort(403));
                    }
                    let event = EmailChangeVerified {
                        user,
                        previous_email: previous,
                    };
                    transaction
                        .after_commit(move || event::dispatch(event))
                        .await?;
                    Ok(changed_notification(&email))
                })
                .await;
            match result {
                Err(error)
                    if db::is_unique_violation(&error)
                        && taken(&user, columns.email, &email).await? =>
                {
                    Ok(unavailable_notification())
                }
                result => result,
            }
        })
        .await?
        .unwrap_or_else(stale_notification);
    result.send(request).await?;
    Ok(Redirect::to(handler.panel.route(PROFILE)))
}
