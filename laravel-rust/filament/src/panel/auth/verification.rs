use std::collections::HashMap;
use std::sync::{Arc, Mutex, PoisonError};

use laravel::OrAbort;
use laravel::auth::{Auth, EmailVerification, MustVerifyEmail, VerificationEmail};
use laravel::http::{Redirect, Request};
use laravel::mail::{self, Address};
use laravel::routing::Router;
use laravel_http::routing::signed;
use url::{Position, Url};

use super::{Accounts, PROMPT, PanelAuth, REGISTER, Settings, Throttle};

#[derive(Clone)]
pub(in crate::panel) struct Verification<User> {
    pub(super) verified: fn(&User) -> bool,
    pub(super) routes: fn(&mut Router, &PanelAuth<User>),
}

impl<User: MustVerifyEmail> Verification<User>
where
    for<'a> &'a User: Into<Address>,
{
    pub(super) fn new() -> Self {
        Self {
            verified: User::has_verified_email,
            routes: routes::<User>,
        }
    }
}

pub(in crate::panel) struct VerificationPanels<User>(Mutex<HashMap<String, PanelAuth<User>>>);

impl<User> VerificationPanels<User> {
    pub(in crate::panel) fn insert(&self, panel: Settings, accounts: Accounts<User>) {
        self.0
            .lock()
            .unwrap_or_else(PoisonError::into_inner)
            .insert(
                panel.id.clone(),
                PanelAuth {
                    panel: Arc::new(panel),
                    accounts: Arc::new(accounts),
                },
            );
    }
}

impl<User> Default for VerificationPanels<User> {
    fn default() -> Self {
        Self(Mutex::default())
    }
}

/// Handles panel links on the application's `#[laravel::auth::page(verify_email)]` route.
/// Returns `None` for the application's own links so the handler can process those as usual.
///
/// # Errors
///
/// Rejects invalid links and users without panel access. Propagates session and provider errors.
pub async fn verify_email<User: MustVerifyEmail>(
    request: &Request,
    verification: &EmailVerification<User>,
) -> laravel::Result<Option<Redirect>> {
    let Some(id) = request.query::<VerificationLink>().await?.filament_panel else {
        return Ok(None);
    };
    if !request.has_valid_signature() {
        return Err(laravel::abort(403));
    }
    let panels = laravel::resolve::<VerificationPanels<User>>().await?;
    let handler = panels
        .0
        .lock()
        .unwrap_or_else(PoisonError::into_inner)
        .get(&id)
        .cloned()
        .or_abort(404)?;
    let Some(user) = request.user::<User>().await? else {
        return handler
            .redirect_guest(request, Some("verification"))
            .map(Some);
    };
    handler.accounts.authorize(&user)?;
    let verified = verification.verify().await?;
    handler.redirect(request, &verified).map(Some)
}

#[laravel::query]
struct VerificationLink {
    filament_panel: Option<String>,
}

fn routes<User: MustVerifyEmail>(route: &mut Router, handler: &PanelAuth<User>)
where
    for<'a> &'a User: Into<Address>,
{
    if handler.accounts.registration.is_some() {
        let register = handler.clone();
        route
            .post(
                &handler.panel.route(REGISTER),
                move |auth: Auth<User>, verification: EmailVerification<User>, request: Request| {
                    let handler = register.clone();
                    async move {
                        handler
                            .register(auth, request, async |user| {
                                send(&verification, user, &handler.panel.id).await
                            })
                            .await
                    }
                },
            )
            .middleware(Throttle(REGISTER));
    }

    let resend = handler.clone();
    route
        .post(
            &handler.panel.route(PROMPT),
            move |verification: EmailVerification<User>, request: Request| {
                let handler = resend.clone();
                async move {
                    let user = request.user::<User>().await?.or_abort(401)?;
                    handler.accounts.authorize(&user)?;
                    if user.has_verified_email() {
                        return handler.redirect(&request, &user);
                    }
                    send(&verification, &user, &handler.panel.id).await?;
                    Ok(Redirect::to(handler.panel.route(PROMPT)).with(
                        handler.session_key("status"),
                        "A new verification link has been sent.",
                    ))
                }
            },
        )
        .middleware(Throttle(PROMPT));
}

async fn send<User: MustVerifyEmail>(
    verification: &EmailVerification<User>,
    user: &User,
    panel: &str,
) -> laravel::Result<()>
where
    for<'a> &'a User: Into<Address>,
{
    // Laravel has a single verification handler and no extra parameters on `url()`. Keep its
    // ID, hash and expiry and let Laravel sign the panel ID along with them.
    let mut url = Url::parse(&verification.url(user)?)?;
    let parameters: Vec<_> = url
        .query_pairs()
        .filter(|(name, _)| name != "signature")
        .map(|(key, value)| (key.into_owned(), value.into_owned()))
        .collect();
    url.query_pairs_mut()
        .clear()
        .extend_pairs(parameters)
        .append_pair("filament_panel", panel);
    let url = signed::sign_path(
        &laravel::config().app,
        &url[..Position::BeforePath],
        &url[Position::BeforePath..],
    )?;
    mail::to(user).queue(VerificationEmail { url }).await
}
