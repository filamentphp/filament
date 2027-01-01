//! Tenant registration and profile forms.

use std::collections::BTreeSet;
use std::fmt;
use std::sync::{Arc, OnceLock};

use laravel::auth::{Ability, Access};
use laravel::config::filesystems::Filesystems;
use laravel::http::{IntoResponse, Redirect, Request, Response};
use laravel::model::{Column, Model};
use laravel::routing::Router;
use laravel::{OrAbort, inertia};

use super::{HasTenants, Panel, Settings, continuation};
use crate::actions::Action;
use crate::forms::{BoxFuture, CallbackFuture, FieldName, Form, TextInput};
use crate::notifications::Notification;
use crate::panel::auth::AuthPage;
use crate::panel::auth::pages::fields;
use crate::panel::{Host, auth, dispatch, method_middleware, register_slug};
use crate::persistence::{ModelPersistence, Operation};
use crate::props::Prop;
use crate::resources::valid_segment;
use crate::schemas::SimpleHeader;
use crate::{Context, Page, Schema, Subject};

fields!(TenantFields { name: TextInput });

/// A simple page for creating a new tenant.
pub type RegisterTenant<T> = TenantFormPage<T, true>;
/// A panel page for updating the verified tenant.
pub type EditTenantProfile<T> = TenantFormPage<T, false>;

type Check = Arc<dyn Fn(Context) -> CallbackFuture<Access> + Send + Sync>;

/// Shared configuration for [`RegisterTenant`] and [`EditTenantProfile`].
#[derive(Clone)]
pub struct TenantFormPage<T: Model, const REGISTER: bool> {
    slug: String,
    label: Option<String>,
    title: Option<String>,
    submit_label: Option<Prop<String>>,
    name: TextInput,
    form: AuthPage<TenantFields>,
    persistence: ModelPersistence<T>,
    authorize: Option<Check>,
    redirect: Option<Prop<String>>,
}

impl<T: Model, const REGISTER: bool> TenantFormPage<T, REGISTER> {
    /// Maps the required name field to the tenant's name column.
    #[must_use]
    pub fn new<V>(name: Column<T, V>) -> Self
    where
        FieldName: From<Column<T, V>>,
    {
        let mut form = AuthPage::new(if REGISTER {
            "filament-panels::pages/tenancy/register-tenant.label"
        } else {
            "filament-panels::pages/tenancy/edit-tenant-profile.label"
        })
        .header(SimpleHeader::without_logo);
        form.simple = REGISTER;
        let persistence =
            ModelPersistence::new().authorize_using(|context, operation| async move {
                if REGISTER {
                    if operation != Operation::Create {
                        return Err(laravel::abort(403));
                    }
                } else if !matches!(operation, Operation::Read | Operation::Update)
                    || T::META.key.get(context.tenant::<T>()?)
                        != T::META
                            .key
                            .get(context.subject::<T>()?.or_abort(403)?.as_ref())
                {
                    return Err(laravel::abort(403));
                }
                Ok(())
            });
        Self {
            slug: if REGISTER { "new" } else { "profile" }.to_owned(),
            label: None,
            title: None,
            submit_label: None,
            name: TextInput::new("name")
                .label(Prop::translated(if REGISTER {
                    "filament-panels::pages/tenancy/register-tenant.form.name.label"
                } else {
                    "filament-panels::pages/tenancy/edit-tenant-profile.form.name.label"
                }))
                .attribute(name)
                .required(true)
                .max_length(255)
                .autofocus(true),
            form,
            persistence,
            authorize: None,
            redirect: None,
        }
    }

    /// Replaces the URL segment for this page.
    #[must_use]
    pub fn slug(mut self, slug: impl Into<String>) -> Self {
        self.slug = slug.into();
        self
    }

    /// Sets the menu label and default page title.
    #[must_use]
    pub fn label(mut self, label: impl Into<String>) -> Self {
        self.label = Some(label.into());
        self
    }

    /// Sets a page title different from the menu label.
    #[must_use]
    pub fn title(mut self, title: impl Into<String>) -> Self {
        self.title = Some(title.into());
        self
    }

    /// Sets the submit button's label.
    #[must_use]
    pub fn submit_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.submit_label = Some(label.into());
        self
    }

    /// Replaces or configures the default fields.
    #[must_use]
    pub fn form<S: Into<Schema>>(
        mut self,
        configure: impl Fn(TenantFields) -> S + Send + Sync + 'static,
    ) -> Self {
        self.form = self.form.form(configure);
        self
    }

    /// Configures the form, including its submit action.
    #[must_use]
    pub fn form_content_component(
        mut self,
        configure: impl Fn(Form) -> Form + Send + Sync + 'static,
    ) -> Self {
        self.form = self.form.form_content_component(configure);
        self
    }

    /// Replaces the default page layout.
    #[must_use]
    pub fn content<S: Into<Schema>>(
        mut self,
        configure: impl Fn(SimpleHeader, Form) -> S + Send + Sync + 'static,
    ) -> Self {
        self.form = self.form.content(configure);
        self
    }

    /// Configures model writes and relationship hooks before membership verification.
    #[must_use]
    pub fn persistence(
        mut self,
        configure: impl FnOnce(ModelPersistence<T>) -> ModelPersistence<T>,
    ) -> Self {
        self.persistence = configure(self.persistence);
        self
    }

    /// Further restricts access after the panel's policy allows it.
    #[must_use]
    pub fn authorize_using<Fut>(
        mut self,
        authorize: impl Fn(Context) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<Access>> + Send + 'static,
    {
        self.authorize = Some(Arc::new(move |context| Box::pin(authorize(context))));
        self
    }

    /// Removes the additional check without changing the panel's policy.
    #[must_use]
    pub fn without_authorize_using(mut self) -> Self {
        self.authorize = None;
        self
    }

    /// Redirects after saving. The saved tenant is the callback's subject.
    #[must_use]
    pub fn redirect_url(mut self, url: impl Into<Prop<String>>) -> Self {
        self.redirect = Some(url.into());
        self
    }

    /// Restores the new tenant's home or the current profile as the destination.
    #[must_use]
    pub fn without_redirect_url(mut self) -> Self {
        self.redirect = None;
        self
    }

    fn build<User: HasTenants<T>>(self) -> Handler {
        let fields = TenantFields { name: self.name };
        let persistence = self.persistence.with_before_commit(|context| async move {
            let tenant = context.subject::<T>()?.or_abort(403)?;
            if REGISTER
                && !context
                    .request()
                    .user::<User>()
                    .await?
                    .or_abort(401)?
                    .can_access_tenant(&tenant)
                    .await?
            {
                return Err(laravel::abort(403));
            }
            context
                .request()
                .extension::<Arc<OnceLock<Arc<T>>>>()
                .or_abort(403)?
                .set(tenant)
                .map_err(|_| laravel::abort(403))
        });
        let mut form = self.form;
        if let Some(title) = self.title.or_else(|| self.label.clone()) {
            form = form.title(title);
        }
        let label = self.label.map_or_else(
            || {
                Prop::translated(if REGISTER {
                    "filament-panels::pages/tenancy/register-tenant.label"
                } else {
                    "filament-panels::pages/tenancy/edit-tenant-profile.label"
                })
            },
            Prop::from,
        );
        let page = form
            .submit_action_label(self.submit_label.unwrap_or_else(|| {
                Prop::translated(if REGISTER {
                    "filament-panels::pages/tenancy/register-tenant.form.actions.register.label"
                } else {
                    "filament-panels::pages/tenancy/edit-tenant-profile.form.actions.save.label"
                })
            }))
            .build_form(&self.slug, Schema::default(), fields, |form| {
                let form = form.persistence(persistence);
                if REGISTER {
                    form.subject(Subject::of::<T>())
                } else {
                    form.subject(
                        Subject::of::<T>()
                            .resolve_using(|context| async move { context.tenant::<T>().cloned() }),
                    )
                    .submit_action(|action: Action| action.key_bindings(["mod+s"]))
                }
            });
        Handler {
            page,
            label,
            registration: REGISTER,
            authorize: self.authorize,
            redirect: self.redirect,
            serve: |handler, panel, request| Box::pin(serve::<User, T>(handler, panel, request)),
        }
    }
}

impl<T: Model, const REGISTER: bool> fmt::Debug for TenantFormPage<T, REGISTER> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("TenantFormPage")
            .field("slug", &self.slug)
            .finish_non_exhaustive()
    }
}

impl<User: HasTenants<T>, T: Model> Panel<User, T> {
    /// Enables registration outside the tenant routes.
    #[must_use]
    pub fn tenant_registration(mut self, page: RegisterTenant<T>) -> Self {
        self.tenancy_mut().pages.registration = Some(page.build::<User>());
        self
    }

    /// Removes the registration page and its menu link.
    #[must_use]
    pub fn without_tenant_registration(mut self) -> Self {
        self.tenancy_mut().pages.registration = None;
        self
    }

    /// Enables a profile page inside each tenant's routes.
    #[must_use]
    pub fn tenant_profile(mut self, page: EditTenantProfile<T>) -> Self {
        self.tenancy_mut().pages.profile = Some(page.build::<User>());
        self
    }

    /// Removes the tenant profile and its menu link.
    #[must_use]
    pub fn without_tenant_profile(mut self) -> Self {
        self.tenancy_mut().pages.profile = None;
        self
    }

    /// Checks the tenant model's create policy independently of the configured page.
    #[must_use]
    pub fn authorize_tenant_creation_using<Marker: 'static>(
        mut self,
        policy: impl Ability<User, (), Marker> + 'static,
    ) -> Self {
        self.tenancy_mut().pages.create = Some(Arc::new(move |context| {
            Box::pin(async move {
                let user = context.request().user::<User>().await?.or_abort(401)?;
                policy.check(Some(&user), ()).await
            })
        }));
        self
    }

    /// Checks the update policy on the verified tenant independently of the configured page.
    #[must_use]
    pub fn authorize_tenant_update_using<Marker: 'static>(
        mut self,
        policy: impl for<'a> Ability<User, &'a T, Marker> + 'static,
    ) -> Self {
        self.tenancy_mut().pages.update = Some(Arc::new(move |context| {
            Box::pin(async move {
                let user = context.request().user::<User>().await?.or_abort(401)?;
                policy.check(Some(&user), context.tenant::<T>()?).await
            })
        }));
        self
    }

    /// The registration URL, if enabled.
    #[must_use]
    pub fn tenant_registration_url(&self) -> Option<String> {
        self.settings
            .tenancy
            .as_ref()?
            .pages
            .registration
            .as_ref()
            .map(|handler| self.settings.url(&handler.page))
    }

    /// Builds the tenant home URL, including its domain when configured.
    ///
    /// # Errors
    /// Fails for an invalid tenant key or origin.
    pub fn tenant_url(&self, context: &Context, tenant: &T) -> laravel::Result<String> {
        self.settings
            .resource_prefix(Some(tenant), &context.request().origin(), false)
    }

    /// Builds the profile URL for an explicit tenant.
    ///
    /// # Errors
    /// Fails for an invalid tenant URL or when no tenant profile is registered.
    pub fn tenant_profile_url(&self, context: &Context, tenant: &T) -> laravel::Result<String> {
        let profile = self
            .settings
            .tenancy
            .as_ref()
            .and_then(|tenancy| tenancy.pages.profile.as_ref())
            .or_abort(404)?;
        Ok(format!(
            "{}/{}",
            self.tenant_url(context, tenant)?.trim_end_matches('/'),
            profile.page.slug()
        ))
    }
}

#[derive(Clone, Default)]
pub(in crate::panel) struct Pages {
    pub(super) registration: Option<Handler>,
    pub(super) profile: Option<Handler>,
    create: Option<Check>,
    update: Option<Check>,
}

impl Pages {
    pub(super) fn is_empty(&self) -> bool {
        self.registration.is_none()
            && self.profile.is_none()
            && self.create.is_none()
            && self.update.is_none()
    }

    pub(super) async fn redirect_to_registration(
        &self,
        context: Context,
    ) -> laravel::Result<Response> {
        let registration = self.registration.as_ref().or_abort(404)?;
        if !registration.access(&context).await?.allowed() {
            return Err(laravel::abort(404));
        }
        Ok(Redirect::to(context.panel.url(&registration.page)).into_response())
    }

    pub(in crate::panel) async fn home(
        &self,
        context: &Context,
    ) -> laravel::Result<Option<&Arc<Page>>> {
        if let Some(profile) = &self.profile
            && profile.access(context).await?.allowed()
        {
            return Ok(Some(&profile.page));
        }
        Ok(None)
    }

    pub(in crate::panel) async fn validate<'a>(
        &'a self,
        panel: &Settings,
        filesystems: &Filesystems,
        slugs: &mut BTreeSet<&'a str>,
        problems: &mut Vec<String>,
    ) -> laravel::Result<()> {
        for handler in [&self.registration, &self.profile].into_iter().flatten() {
            let slug = handler.page.slug();
            let location = format!("panel \"{}\", page \"{slug}\"", panel.id);
            let personal = !handler.registration
                && slug == auth::PROFILE
                && panel.tenant_routes.domain().is_none()
                && !panel.pages.iter().any(|page| page.slug() == slug)
                && self
                    .registration
                    .as_ref()
                    .is_none_or(|registration| registration.page.slug() != slug);
            if !valid_segment(slug) {
                problems.push(format!("{location}: invalid tenant page slug"));
            }
            if !personal && let Err(problem) = register_slug(slugs, slug) {
                problems.push(format!("{location}: {problem}"));
            }
            if handler.redirect.as_ref().is_some_and(Prop::is_expression) {
                problems.push(format!(
                    "{location}: redirect_url() takes a fixed value or a closure, not an expression"
                ));
            }
            for problem in handler.page.problems(filesystems).await? {
                problems.push(format!("{location}{problem}"));
            }
        }
        Ok(())
    }
}

#[derive(Clone)]
pub(super) struct Handler {
    pub(super) label: Prop<String>,
    pub(super) page: Arc<Page>,
    registration: bool,
    authorize: Option<Check>,
    redirect: Option<Prop<String>>,
    serve: fn(&Self, Arc<Settings>, Request) -> BoxFuture<'_, Response>,
}

impl Handler {
    async fn access(&self, context: &Context) -> laravel::Result<Access> {
        let pages = &context.panel.tenancy.as_ref().expect("tenant panel").pages;
        let policy = if self.registration {
            &pages.create
        } else {
            &pages.update
        };
        if let Some(policy) = policy {
            let access = policy(context.clone()).await?;
            if !access.allowed() {
                return Ok(access);
            }
        }
        match &self.authorize {
            Some(check) => check(context.clone()).await,
            None => Ok(Access::allow()),
        }
    }

    pub(super) async fn visible(&self, context: Option<&Context>) -> laravel::Result<bool> {
        match context {
            Some(context) => Ok(self.access(context).await?.allowed()),
            None => Ok(true),
        }
    }

    pub(super) fn routes(&self, router: &mut Router, panel: &Arc<Settings>, path: &str) {
        let url = format!("{}/{}", path.trim_end_matches('/'), self.page.slug());
        let handler = self.clone();
        let settings = Arc::clone(panel);
        let serve = move |request: Request| async move {
            (handler.serve)(&handler, settings, request).await
        };
        router.get(&url, serve.clone());
        router
            .post(&url, serve)
            .middleware(method_middleware(&self.page, panel));
    }
}

async fn serve<User: HasTenants<T>, T: Model>(
    handler: &Handler,
    panel: Arc<Settings>,
    mut request: Request,
) -> laravel::Result<Response> {
    let url = if handler.registration {
        let user = request.user::<User>().await?.or_abort(401)?;
        continuation(
            &mut request,
            &panel.id,
            ("tenant-registration", user.auth_id()),
            404,
        )?
    } else {
        panel.url_with_query(&handler.page, &request)
    };
    let saved = Arc::new(OnceLock::<Arc<T>>::new());
    request.extensions_mut().insert(Arc::clone(&saved));
    let context = Context::new(request, Arc::clone(&panel));
    handler.access(&context).await?.authorize()?;
    if context.request().method() != "POST" {
        let props = handler.page.props(url, &context).await?;
        return panel
            .render_page(
                &context,
                props,
                (!handler.registration).then_some(&handler.page),
                true,
            )
            .await;
    }
    if let Some(response) = dispatch(&handler.page, &context, Host::Page(Some("form"))).await? {
        return Ok(response);
    }
    let request = context.request();
    let mut location = url;
    if let Some(tenant) = saved.get() {
        if !handler.registration {
            Notification::new()
                .title(crate::localization::get(
                    "filament-panels::pages/tenancy/edit-tenant-profile.notifications.saved.title",
                ))
                .success()
                .send(context.request())
                .await?;
        }
        location = match &handler.redirect {
            Some(redirect) => {
                redirect
                    .resolve(&context.for_record(Some((**tenant).clone())))
                    .await?
            }
            None => String::new(),
        };
        if location.trim().is_empty() {
            location = panel.resource_prefix(Some(tenant.as_ref()), &request.origin(), false)?;
            if !handler.registration {
                location = format!("{}/{}", location.trim_end_matches('/'), handler.page.slug());
                if let Some(query) = request.uri().query() {
                    location.push('?');
                    location.push_str(query);
                }
            }
        }
    }
    if panel.tenant_routes.domain().is_some()
        && !location.starts_with('/')
        && !location.starts_with(&format!("{}/", request.origin()))
    {
        return inertia::location(location).map(IntoResponse::into_response);
    }
    Ok(Redirect::to(location).into_response())
}
