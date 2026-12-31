use std::collections::BTreeMap;
use std::sync::{Arc, OnceLock};

use laravel::auth::{Auth, Authenticatable};
use laravel::axum::{RequestPartsExt, http::request::Parts};
use laravel::hash::{self, Password};
use laravel::http::{IntoResponse, Redirect, Request, Response};
use laravel::model::{Column, Model, UpdateBuilder};
use laravel::routing::Router;
use laravel::time::Timestamp;
use laravel::validation::InvalidInput;
use laravel::{OrAbort, db};
use laravel_http::session::SessionInternals;
use serde_json::{Map, Value};

use super::{
    AccountRequest, Accounts, AuthPage, Panel, Settings, account_request, email, fields,
    user_provider,
};
use crate::actions::Action;
use crate::expression::state;
use crate::forms::{Hidden, TextInput};
use crate::notifications::Notification;
use crate::panel::auth::{
    AccountPost, PROFILE, PROMPT, PanelAuth, Profile, email_change, multi_factor,
};
use crate::panel::{Host, continuation, dispatch, method_middleware, validation_redirect};
use crate::persistence::{ModelPersistence, Operation};
use crate::props::Prop;
use crate::{Context, Page, Schema, Subject};

fields!(ProfileFields {
    name: TextInput,
    email: TextInput,
    password: TextInput,
    password_confirmation: TextInput,
    current_password: TextInput
});

impl Default for AuthPage<ProfileFields> {
    fn default() -> Self {
        Self::new("filament-panels::auth/pages/edit-profile.label").submit_action_label(
            Prop::translated("filament-panels::auth/pages/edit-profile.form.actions.save.label"),
        )
    }
}

impl AuthPage<ProfileFields> {
    /// Redirects after saving unless the user must verify the new address first.
    /// A callback receives the saved account as the context's subject.
    #[must_use]
    pub fn redirect_url(mut self, url: impl Into<Prop<String>>) -> Self {
        self.redirect_url = Some(url.into());
        self
    }

    /// Returns users to the profile after saving unless verification is required.
    #[must_use]
    pub fn without_redirect_url(mut self) -> Self {
        self.redirect_url = None;
        self
    }
}

impl<User> Accounts<User> {
    pub(in crate::panel) fn profile_problem(&self) -> Option<&'static str> {
        if self.profile.is_none()
            && (self.profile_action.is_some() || self.email_change.condition.is_some())
        {
            return Some("profile_action() and email_change_verification() require profile()");
        }
        if self
            .profile
            .as_ref()
            .is_some_and(|profile| profile.missing_verification_column)
        {
            return Some(
                "profile() requires the email verification timestamp as its third column for a model with email_verified_at or MustVerifyEmail",
            );
        }
        if self
            .pages
            .profile
            .redirect_url
            .as_ref()
            .is_some_and(Prop::is_expression)
        {
            return Some("redirect_url() takes a fixed value or a closure, not an expression");
        }
        None
    }
}

/// The name, email and optional verification timestamp of a profile's user model.
#[derive(Clone, Debug)]
pub struct ProfileColumns<User> {
    name: Column<User, String>,
    pub(in crate::panel::auth) email: Column<User, String>,
    pub(in crate::panel::auth) verified_at: Option<Column<User, Option<Timestamp>>>,
}

impl<User> From<(Column<User, String>, Column<User, String>)> for ProfileColumns<User> {
    fn from((name, email): (Column<User, String>, Column<User, String>)) -> Self {
        Self {
            name,
            email,
            verified_at: None,
        }
    }
}

impl<User>
    From<(
        Column<User, String>,
        Column<User, String>,
        Column<User, Option<Timestamp>>,
    )> for ProfileColumns<User>
{
    fn from(
        (name, email, verified_at): (
            Column<User, String>,
            Column<User, String>,
            Column<User, Option<Timestamp>>,
        ),
    ) -> Self {
        Self {
            name,
            email,
            verified_at: Some(verified_at),
        }
    }
}

impl<User: Authenticatable + Model, Tenant> Panel<User, Tenant> {
    /// Enables the signed-in user's profile. Include the verification timestamp if the model has one.
    #[must_use]
    pub fn profile(mut self, columns: impl Into<ProfileColumns<User>>) -> Self {
        let columns = columns.into();
        let fields = columns.clone();
        let accounts = self.accounts_mut();
        accounts.pages.profile.simple = true;
        accounts.profile = Some(Profile {
            #[cfg(feature = "agents")]
            name: columns.name,
            #[cfg(feature = "agents")]
            requester: crate::panel::auth::RequesterCheck::model::<User>(),
            missing_verification_column: columns.verified_at.is_none()
                && (laravel_http::auth::verify_of::<User>().is_some()
                    || User::META.columns.iter().any(|column| {
                        column.field == "email_verified_at" || column.name == "email_verified_at"
                    })),
            page: Arc::new(move |accounts, panel| fields.page(accounts, panel)),
            routes: Arc::new(move |router, handler, page| {
                routes(router, &handler, &page, columns.email);
                email_change::routes(router, &handler, &columns);
            }),
        });
        self
    }

    /// Removes the profile page, action and email change routes.
    #[must_use]
    pub fn without_profile(mut self) -> Self {
        let accounts = self.accounts_mut();
        accounts.profile = None;
        accounts.pages.profile = AuthPage::default();
        accounts.profile_action = None;
        accounts.email_change.condition = None;
        self
    }

    /// Returns the profile page URL when this panel has a profile.
    #[must_use]
    pub fn profile_url(&self) -> Option<String> {
        self.accounts.as_ref()?.profile.as_ref()?;
        Some(self.settings.route(PROFILE))
    }

    /// Customizes the profile page and its default fields.
    #[must_use]
    pub fn profile_page(
        mut self,
        configure: impl FnOnce(AuthPage<ProfileFields>) -> AuthPage<ProfileFields>,
    ) -> Self {
        let page = &mut self.accounts_mut().pages.profile;
        *page = configure(AuthPage {
            simple: page.simple,
            ..AuthPage::default()
        });
        self
    }

    /// Uses a centered profile card instead of the panel layout.
    #[must_use]
    pub fn simple_profile_page(mut self, simple: bool) -> Self {
        self.accounts_mut().pages.profile.simple = simple;
        self
    }

    /// Customizes the profile link on protected pages.
    #[must_use]
    pub fn profile_action(
        mut self,
        configure: impl Fn(Action) -> Action + Send + Sync + 'static,
    ) -> Self {
        self.accounts_mut().profile_action = Some(Arc::new(configure));
        self
    }

    /// Restores the default profile link without changing the profile page.
    #[must_use]
    pub fn without_profile_action(mut self) -> Self {
        self.accounts_mut().profile_action = None;
        self
    }
}

impl<User: Authenticatable + Model> ProfileColumns<User> {
    fn page(&self, accounts: &Accounts<User>, panel: &Settings) -> Arc<Page> {
        let address = self.email;
        let changing_password = state("password").is_filled();
        let fields = ProfileFields {
            name: TextInput::new("name")
                .attribute(self.name)
                .label(Prop::translated(
                    "filament-panels::auth/pages/edit-profile.form.name.label",
                ))
                .autocomplete("name")
                .required(true)
                .max_length(255)
                .autofocus(true),
            email: email()
                .label(Prop::translated(
                    "filament-panels::auth/pages/edit-profile.form.email.label",
                ))
                .attribute(address)
                .not_regex("[<>]")
                .max_length(255)
                .unique(address)
                .unique_ignore_record(true),
            password: accounts
                .new_password()
                .label(Prop::translated(
                    "filament-panels::auth/pages/edit-profile.form.password.label",
                ))
                .fill_using(|_, _| async { Ok(Value::Null) })
                .required(false)
                .show_all_validation_messages(true)
                .submitted(changing_password.clone()),
            password_confirmation: accounts
                .password_confirmation()
                .label(Prop::translated(
                    "filament-panels::auth/pages/edit-profile.form.password_confirmation.label",
                ))
                .visible(changing_password.clone()),
            current_password: accounts
                .password("current_password")
                .label(Prop::translated(
                    "filament-panels::auth/pages/edit-profile.form.current_password.label",
                ))
                .autocomplete("current-password")
                .current_password()
                .validation_messages(|_: Context| async {
                    Ok(BTreeMap::from([(
                        "current_password".to_owned(),
                        crate::localization::get(
                            "filament-panels::auth/validation.current_password",
                        ),
                    )]))
                })
                .visible(changing_password.or(state("email").is_not(state("original_email"))))
                .submitted(false),
        };
        let back = if panel.pages.is_empty() {
            Schema::default()
        } else {
            Schema::center(
                Action::new("back")
                    .label(Prop::translated(
                        "filament-panels::auth/pages/edit-profile.actions.back.label",
                    ))
                    .link()
                    .url(panel.path.clone()),
            )
        };
        let mut profile = accounts.pages.profile.clone();
        if profile.content.is_none() && accounts.multi_factor.enabled() {
            let simple = profile.simple;
            profile = profile.content(move |header, form| {
                super::default_content(
                    simple,
                    header,
                    form,
                    Some(multi_factor::multi_factor_authentication_section::<User>()),
                )
            });
        }
        profile.build_form(PROFILE, back, fields, |mut form| {
            let original_email = Hidden::new("original_email")
                .label(Prop::translated(
                    "filament-panels::auth/pages/edit-profile.form.original_email.label",
                ))
                .default(move |context: Context| async move {
                    let user = context.request().user::<User>().await?.or_abort(401)?;
                    Ok(Value::String(address.get(&user).clone()))
                })
                .disabled(true)
                .submitted(false);
            Arc::make_mut(&mut form.schema.components).push(original_email.into());
            form.subject(Subject::of::<User>().resolve_using(|context| async move {
                context.request().user::<User>().await?.or_abort(401)
            }))
            .persistence(self.persistence())
            .submit_action(|action: Action| {
                action.key_bindings(["mod+s"]).reset_form_after_submit([])
            })
        })
    }

    fn persistence(&self) -> ModelPersistence<User> {
        let email = self.email;
        let verified_at = self.verified_at;
        let columns = self.clone();
        ModelPersistence::new()
            .authorize_using(|context, operation| async move {
                let user = context.request().user::<User>().await?.or_abort(401)?;
                let subject = context.subject::<User>()?.or_abort(403)?;
                if !matches!(operation, Operation::Read | Operation::Update)
                    || subject.auth_id() != user.auth_id()
                {
                    return Err(laravel::abort(403));
                }
                Ok(())
            })
            .mutate_data_before_save_using(move |context, values| {
                prepare::<User>(context, values, email, verified_at)
            })
            .after_update(move |context, values| async move {
                let mut user = (*context.subject::<User>()?.or_abort(403)?).clone();
                let changes = changes::<User>(&context);
                let previous = context.request().user::<User>().await?.or_abort(401)?;
                if email.get(&user) != email.get(&previous) {
                    if changes.direct.get() != Some(email.get(&user)) {
                        return Err(laravel::abort(403));
                    }
                    if let Some(verified_at) = verified_at
                        && verified_at.get(&user).is_some()
                    {
                        #[expect(clippy::disallowed_methods, reason = "clear verification on the account just saved by profile persistence")]
                        UpdateBuilder::new(&mut user)
                            .set(verified_at, None::<Timestamp>)
                            .await?;
                    }
                }
                if changes.pending.get().is_some() || email.get(&user) != email.get(&previous) {
                    let reservation = email_change::Reservation::reserve(&user).await?;
                    changes.reservation.get_or_init(|| reservation);
                }
                if let Some(password) = values.get("password").and_then(Value::as_str) {
                    // `Auth::update_password` also regenerates the session immediately, even
                    // when an outer transaction later rolls back. Defer that part until commit.
                    let (_, parts) = account_request::<User>(&context);
                    let provider = user_provider::<User>(&parts).await?;
                    let hash = hash::make(password).await?;
                    provider.update_password(&user, &hash).await?;
                    user = provider.find(&user.auth_id()).await?.or_abort(403)?;
                    if user.auth_password() != Some(&hash) {
                        return Err(laravel::abort(403));
                    }
                }
                changes.saved.get_or_init(|| user);
                Ok(())
            })
            .after_save(move |context| {
                let columns = columns.clone();
                async move {
                    let (accounts, mut parts) = account_request::<User>(&context);
                    let changes = changes::<User>(&context);
                    let user = changes.saved.get().or_abort(403)?;
                    let previous = context.request().user::<User>().await?.or_abort(401)?;
                    if user.auth_password() != previous.auth_password() {
                        parts.extract::<Auth<User>>().await?.login(user).await?;
                        context
                            .request()
                            .session()?
                            .destroy_other_sessions(serde_json::to_value(user.auth_id())?);
                    }
                    if let Some(new_email) = changes.pending.get() {
                        if !email_change::send(
                            &context,
                            &accounts.email_change,
                            &columns,
                            user,
                            new_email,
                            changes.reservation.get().or_abort(403)?,
                        )
                        .await?
                        {
                            return Ok(());
                        }
                        return email_change::requested_notification(new_email)
                            .send(context.request()).await;
                    }
                    if let Some(reservation) = changes.reservation.get()
                        && !reservation.publish(user, columns.email, None).await?
                    {
                        return Ok(());
                    }
                    if columns.email.get(user) != columns.email.get(&previous)
                        && let Some(verification) = &accounts.verification
                        && !(verification.verified)(user)
                    {
                        (verification.send)(&mut parts, user, &context.panel.id).await?;
                    }
                    Notification::new()
                        .title(crate::localization::get("filament-panels::auth/pages/edit-profile.notifications.saved.title"))
                        .success()
                        .send(context.request()).await
                }
            })
    }
}

// The form is shared by all requests. Only this submission's hooks share these values.
struct Changes<User> {
    pending: OnceLock<String>,
    direct: OnceLock<String>,
    reservation: OnceLock<email_change::Reservation>,
    saved: OnceLock<User>,
}

fn changes<User: Authenticatable>(context: &Context) -> &Changes<User> {
    context
        .request()
        .extension::<Arc<Changes<User>>>()
        .expect("profile submission")
}

#[laravel::input]
#[validate(authenticated)]
struct CurrentPassword {
    #[validate(required, current_password)]
    current_password: Password,
}

#[laravel::input]
#[validate(authenticated)]
struct ConfirmedPassword {
    #[validate(required, password, confirmed)]
    password: Password,
}

#[laravel::input]
#[validate(authenticated)]
struct ChangedEmail {
    #[validate(required, email, max_length(255), not_regex("[<>]"))]
    email: String,
}

async fn prepare<User: Authenticatable + Model>(
    context: Context,
    mut values: Map<String, Value>,
    email: Column<User, String>,
    verified_at: Option<Column<User, Option<Timestamp>>>,
) -> laravel::Result<Map<String, Value>> {
    let user = context.subject::<User>()?.or_abort(403)?;
    let (accounts, _) = account_request::<User>(&context);
    let locked = context
        .new_query::<User>()?
        .lock_for_update()
        .find(User::META.key.get(&user).clone())
        .await?
        .or_abort(403)?;
    accounts.authorize(&locked)?;
    if accounts.needs_verification(&locked)
        || email.get(&locked) != email.get(&user)
        || verified_at
            .is_some_and(|column| column.get(&locked).is_some() != column.get(&user).is_some())
        || locked.auth_password() != user.auth_password()
    {
        return Err(laravel::abort(403));
    }
    // Replacement schemas may omit the current password or transform a confirmed value.
    let changing_email = values
        .get("email")
        .is_some_and(|value| value.as_str() != Some(email.get(&user)));
    if changing_email || values.contains_key("password") {
        context.request().validate::<CurrentPassword>().await?;
    }
    if let Some(value) = values.get("password") {
        let password = context
            .request()
            .validate::<ConfirmedPassword>()
            .await?
            .password;
        if value.as_str() != Some(password.as_str()) {
            return Err(InvalidInput::new()
                .with(
                    "password",
                    crate::localization::get("filament-panels::auth/validation.password_unchanged"),
                )
                .into());
        }
    }
    if changing_email {
        let address = context.request().validate::<ChangedEmail>().await?.email;
        if values["email"].as_str() != Some(&address) {
            return Err(InvalidInput::new()
                .with(
                    "email",
                    crate::localization::get("filament-panels::auth/validation.email_unchanged"),
                )
                .into());
        }
        if accounts.email_change.enabled(&locked) {
            changes::<User>(&context).pending.get_or_init(|| address);
            values.remove("email");
        } else {
            changes::<User>(&context).direct.get_or_init(|| address);
        }
    }
    Ok(values)
}

fn routes<User: Authenticatable + Model>(
    router: &mut Router,
    handler: &PanelAuth<User>,
    page: &Arc<Page>,
    email: Column<User, String>,
) {
    let url = handler.panel.route(PROFILE);
    let show = handler.clone();
    let get_page = Arc::clone(page);
    router
        .get(&url, move |mut request: Request| async move {
            let user = request.user::<User>().await?.or_abort(401)?;
            // The page uses its methods URL to preserve edits across validation redirects.
            let url = continuation(&mut request, &show.panel.id, (PROFILE, user.auth_id()), 403)?;
            let context = Context::for_page(request, Arc::clone(&show.panel), &get_page).await?;
            let props = get_page.props(url, &context).await?;
            let current = (!show.accounts.pages.profile.simple && !show.panel.has_tenancy())
                .then_some(get_page.as_ref());
            show.panel.render_page(&context, props, current, true).await
        })
        .middleware(handler.clone());

    let submit = handler.clone();
    let post_page = Arc::clone(page);
    router
        .post(&url, move |parts: Parts, request: Request| async move {
            submit_profile(submit, &post_page, parts, request, email).await
        })
        .middleware(handler.clone())
        .middleware(AccountPost {
            auth: handler.clone(),
            slug: PROFILE.to_owned(),
        })
        .middleware(method_middleware(page, &handler.panel));
}

async fn submit_profile<User: Authenticatable + Model>(
    handler: PanelAuth<User>,
    page: &Page,
    parts: Parts,
    mut request: Request,
    email: Column<User, String>,
) -> laravel::Result<Response> {
    let user = request.user::<User>().await?.or_abort(401)?;
    request.extensions_mut().insert(AccountRequest {
        accounts: Arc::clone(&handler.accounts),
        parts,
    });
    let changes = Arc::new(Changes::<User> {
        pending: OnceLock::new(),
        direct: OnceLock::new(),
        reservation: OnceLock::new(),
        saved: OnceLock::new(),
    });
    request.extensions_mut().insert(Arc::clone(&changes));
    let context = Context::for_page(request, Arc::clone(&handler.panel), page).await?;
    match dispatch(page, &context, Host::Page(Some("form"))).await {
        Ok(Some(mut response)) if handler.accounts.multi_factor.enabled() => {
            response
                .headers_mut()
                .insert("cache-control", "no-store".parse()?);
            return Ok(response);
        }
        Ok(Some(response)) => return Ok(response),
        Ok(None) => (),
        Err(error) => {
            if db::is_unique_violation(&error)
                && let Some(address) = changes.direct.get()
                && email_change::taken(&user, email, address).await?
            {
                return validation_redirect(context.request(), super::email_taken().into())
                    .map(IntoResponse::into_response);
            }
            return Err(error);
        }
    }
    let saved = changes.saved.get().unwrap_or(&user);
    // Return to the profile with the application's query, without the continuation.
    let profile = context
        .request()
        .uri()
        .path_and_query()
        .map_or_else(|| handler.panel.route(PROFILE), ToString::to_string);
    let url = if handler.accounts.needs_verification(saved) {
        handler.panel.route(PROMPT)
    } else if let Some(url) = &handler.accounts.pages.profile.redirect_url {
        url.clone()
            .or_if_blank(profile)
            .resolve(&context.for_record(Some(saved.clone())))
            .await?
    } else {
        profile
    };
    Ok(Redirect::to(url).into_response())
}
