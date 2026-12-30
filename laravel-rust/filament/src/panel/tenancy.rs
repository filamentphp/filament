mod menu;
pub mod pages;

use std::any::{Any, TypeId, type_name};
use std::collections::HashMap;
use std::fmt;
use std::marker::PhantomData;
use std::sync::{Arc, OnceLock};

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::db::Builder;
use laravel::http::{IntoMiddleware, Middleware, MiddlewareGroup, Next, Request, Response};
use laravel::model::Model;
use laravel::routing::{__Parameter, RouteModel, Router};
use laravel::str::Str;
use laravel::url::RouteParam;
use percent_encoding::{AsciiSet, NON_ALPHANUMERIC, utf8_percent_encode};
use url::Url;

use super::{Panel, Settings, TenantRoute, continuation};
use crate::Context;
use crate::forms::{BoxFuture, CallbackFuture};
use crate::models::{TenantOwnership, TenantScope};
use crate::resources::{AttributeName, data_routes};
use crate::subject::Instance;
pub(crate) use menu::MenuProps;
pub use menu::TenantMenuItems;

const SEGMENT: &AsciiSet = &NON_ALPHANUMERIC
    .remove(b'-')
    .remove(b'_')
    .remove(b'.')
    .remove(b'~');

/// Memberships of a user authenticated by the panel's guard.
pub trait HasTenants<Tenant>: Authenticatable {
    /// The user's tenants in the order in which the panel should offer them.
    fn get_tenants(&self, panel: &str)
    -> impl Future<Output = laravel::Result<Vec<Tenant>>> + Send;

    /// The preferred tenant, falling back to the first membership when absent.
    fn get_default_tenant(
        &self,
        _panel: &str,
    ) -> impl Future<Output = laravel::Result<Option<Tenant>>> + Send {
        async { Ok(None) }
    }

    /// Whether the user may enter this tenant, checked on every request.
    fn can_access_tenant(
        &self,
        tenant: &Tenant,
    ) -> impl Future<Output = laravel::Result<bool>> + Send;

    /// Overrides the name field or route key shown by the switcher.
    fn get_tenant_name(&self, _tenant: &Tenant) -> Option<String> {
        None
    }

    /// Overrides the tenant's `avatar_url` field.
    fn get_tenant_avatar_url(&self, _tenant: &Tenant) -> Option<String> {
        None
    }

    /// Text above the active tenant's name, such as "Active team".
    fn get_current_tenant_label(&self, _tenant: &Tenant) -> Option<String> {
        None
    }
}

impl<User: Authenticatable, Current: 'static> Panel<User, Current> {
    /// Resolves a tenant on each panel request, excluding account routes.
    ///
    /// # Panics
    /// Configure tenancy before registering scoped resources. Changing the tenant type after
    /// configuring a typed resolver or scoped models would invalidate their bindings.
    #[must_use]
    pub fn tenant<T: Model + RouteModel + RouteParam>(mut self) -> Panel<User, T>
    where
        User: HasTenants<T>,
    {
        self.settings.check_tenant_change();
        let identify: Identify =
            |panel, request, api| Box::pin(identify::<User, T>(panel, request, api));
        if let Some(tenancy) = &mut self.settings.tenancy {
            assert!(
                TypeId::of::<Current>() == TypeId::of::<T>()
                    || (tenancy.models.is_empty()
                        && tenancy.resolve.is_none()
                        && tenancy.pages.is_empty()),
                "choose the tenant type before configuring a resolver or scoped models"
            );
            tenancy.identify = identify;
            tenancy.render_menu = |context| Box::pin(menu::render::<User, T>(context));
            tenancy.route_key = route_key::<T>;
            tenancy.slug = None;
            tenancy.relationship = T::META.name.snake();
        } else {
            self.settings.tenancy = Some(Tenancy {
                identify,
                route_key: route_key::<T>,
                slug: None,
                relationship: T::META.name.snake(),
                models: HashMap::new(),
                resolve: None,
                menu: menu::Menu::default(),
                render_menu: |context| Box::pin(menu::render::<User, T>(context)),
                pages: pages::Pages::default(),
            });
        }
        Panel {
            settings: self.settings,
            accounts: self.accounts,
            tenant: PhantomData,
        }
    }
}

impl<User, T: Model> Panel<User, T> {
    fn tenancy_mut(&mut self) -> &mut Tenancy {
        self.settings.tenancy.as_mut().expect("tenant panel")
    }

    /// Removes tenancy and its model bindings, retaining authentication, route prefix,
    /// domain and tenant middleware.
    ///
    /// # Panics
    /// Remove tenancy before registering scoped resources.
    #[must_use]
    pub fn without_tenant(mut self) -> Panel<User> {
        self.settings.check_tenant_change();
        self.settings.tenancy = None;
        Panel {
            settings: self.settings,
            accounts: self.accounts,
            tenant: PhantomData,
        }
    }

    /// Uses this model field instead of the tenant's route key.
    #[must_use]
    pub fn tenant_slug_attribute(mut self, attribute: impl Into<AttributeName<String>>) -> Self {
        self.tenancy_mut().slug = Some(attribute.into());
        self
    }

    /// Restores the domain's binding field or the model's route key.
    #[must_use]
    pub fn without_tenant_slug_attribute(mut self) -> Self {
        self.tenancy_mut().slug = None;
        self
    }

    /// Overrides the inferred `belongs_to` relationship on scoped models.
    #[must_use]
    pub fn tenant_ownership_relationship(mut self, name: impl Into<String>) -> Self {
        self.tenancy_mut().relationship = name.into();
        self
    }

    /// Restores the ownership relationship inferred from the tenant model.
    #[must_use]
    pub fn without_tenant_ownership_relationship(mut self) -> Self {
        self.tenancy_mut().relationship = T::META.name.snake();
        self
    }

    /// Scopes this model to the tenant using the panel's default ownership relationship.
    #[must_use]
    pub fn scope_model_to_tenant<M: Model>(mut self) -> Self {
        self.tenancy_mut().scope_model::<M, T>(None);
        self
    }

    /// Scopes this model using the given relationship for persistence and resource reads.
    #[must_use]
    pub fn scope_model_to_tenant_ownership_relationship<M: Model>(
        mut self,
        name: impl Into<String>,
    ) -> Self {
        self.tenancy_mut().scope_model::<M, T>(Some(name.into()));
        self
    }

    /// Starts a query for this tenant even when `M` isn't registered on the panel.
    /// This neither verifies membership nor changes the current tenant.
    ///
    /// # Errors
    /// Fails if the configured ownership relationship is invalid.
    pub fn new_query_for_tenant<M: Model>(&self, tenant: &T) -> laravel::Result<Builder<M>> {
        let tenancy = self.settings.tenancy.as_ref().or_abort(403)?;
        let relationship = tenancy
            .scope::<M>()
            .and_then(|scope| scope.relationship.as_deref())
            .unwrap_or(&tenancy.relationship);
        let ownership = TenantOwnership::<M>::resolve(tenant, relationship)?;
        Ok(ownership.new_query())
    }

    /// Inserts a path prefix before the tenant parameter.
    #[must_use]
    pub fn tenant_route_prefix(mut self, prefix: impl AsRef<str>) -> Self {
        prefix
            .as_ref()
            .trim_matches('/')
            .clone_into(&mut self.settings.tenant_routes.prefix);
        self
    }

    /// Removes the prefix before the tenant parameter.
    #[must_use]
    pub fn without_tenant_route_prefix(self) -> Self {
        self.tenant_route_prefix("")
    }

    /// Uses a domain such as `{tenant}.example.com` instead of a path parameter.
    ///
    /// # Panics
    /// The domain must contain a tenant placeholder.
    #[must_use]
    pub fn tenant_domain(mut self, domain: impl Into<String>) -> Self {
        let mut domain = domain.into();
        self.settings.tenant_routes.domain_field = if let Some(start) = domain.find("{tenant:") {
            let end = start
                + domain[start..]
                    .find('}')
                    .expect("unclosed tenant parameter");
            let field = domain[start + "{tenant:".len()..end].to_owned();
            domain.replace_range(start..=end, "{tenant}");
            Some(field)
        } else {
            None
        };
        assert!(
            domain.contains("{tenant}"),
            "the tenant domain must contain a tenant parameter"
        );
        self.settings.tenant_routes.domain = Some(domain);
        self
    }

    /// Restores path-based tenant routing.
    #[must_use]
    pub fn without_tenant_domain(mut self) -> Self {
        self.settings.tenant_routes.domain = None;
        self.settings.tenant_routes.domain_field = None;
        self
    }

    /// Resolves explicit tenant keys from the request before membership verification.
    #[must_use]
    pub fn resolve_tenant_using<F, Fut>(mut self, resolve: F) -> Self
    where
        F: Fn(&Request, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<T>>> + Send + 'static,
    {
        self.tenancy_mut().resolve = Some(Arc::new(move |request, key| {
            let tenant = resolve(request, key);
            Box::pin(async move { Ok(Arc::new(tenant.await?.or_abort(404)?) as Instance) })
        }));
        self
    }

    /// Restores native route model binding.
    #[must_use]
    pub fn without_resolve_tenant_using(mut self) -> Self {
        self.tenancy_mut().resolve = None;
        self
    }

    /// Appends middleware after membership verification on tenant routes.
    #[must_use]
    pub fn tenant_middleware(mut self, middleware: impl IntoMiddleware) -> Self {
        self.settings.tenant_routes.middleware.append(middleware);
        self
    }
}

impl Settings {
    pub(crate) fn list_column<M: Model>(
        &self,
        relationship: Option<&str>,
    ) -> laravel::Result<&'static str> {
        let tenancy = self.tenancy.as_ref().or_abort(403)?;
        let scope = tenancy.scope::<M>().or_abort(403)?;
        (scope.list_column)(
            relationship
                .or(scope.relationship.as_deref())
                .unwrap_or(&tenancy.relationship),
        )
    }

    fn check_tenant_change(&self) {
        assert!(
            !self
                .resources
                .iter()
                .any(|resource| resource.is_scoped_to_tenant),
            "configure tenancy before registering tenant-scoped resources"
        );
    }
}

impl Context {
    /// Returns the tenant that the guard's user may access on this request.
    ///
    /// # Errors
    /// Fails outside tenant pages or when `T` isn't the panel's tenant type.
    pub fn tenant<T: Model>(&self) -> laravel::Result<&T> {
        self.request()
            .extension::<Verified>()
            .and_then(|tenant| tenant.model.downcast_ref())
            .or_abort(403)
    }
}

type Identify = for<'a> fn(&'a Arc<Settings>, &'a mut Request, bool) -> BoxFuture<'a, bool>;
type Resolve = dyn Fn(&Request, String) -> CallbackFuture<Instance> + Send + Sync;

#[derive(Clone)]
pub(super) struct Tenancy {
    pub(super) identify: Identify,
    route_key: fn(&Settings, &dyn Any) -> laravel::Result<String>,
    slug: Option<AttributeName<String>>,
    relationship: String,
    pub(super) models: HashMap<TypeId, Instance>,
    resolve: Option<Arc<Resolve>>,
    pub(super) menu: menu::Menu,
    pub(super) render_menu: fn(&Context) -> BoxFuture<'_, Option<MenuProps>>,
    pub(super) pages: pages::Pages,
}

impl Tenancy {
    fn scope<M: Model>(&self) -> Option<&TenantScope<M>> {
        self.models.get(&TypeId::of::<M>())?.downcast_ref()
    }

    fn scope_model<M: Model, T: Model>(&mut self, relationship: Option<String>) {
        self.models.insert(
            TypeId::of::<M>(),
            Arc::new(TenantScope::<M>::new::<T>(relationship)),
        );
    }
}

impl fmt::Debug for Tenancy {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Tenancy")
            .field("relationship", &self.relationship)
            .finish_non_exhaustive()
    }
}

#[derive(Clone, Debug, Default)]
pub(super) struct TenantRoutes {
    prefix: String,
    domain: Option<String>,
    domain_field: Option<String>,
    middleware: MiddlewareGroup,
}

impl TenantRoutes {
    pub(super) fn path(&self, panel: &Settings, key: &str) -> String {
        if self.domain.is_some() {
            return panel.path.clone();
        }
        let path = panel.path.trim_end_matches('/');
        if self.prefix.is_empty() {
            format!("{path}/{key}")
        } else {
            format!("{path}/{}/{key}", self.prefix)
        }
    }

    pub(super) fn routes(
        &self,
        route: &mut Router,
        panel: &Arc<Settings>,
        middleware: MiddlewareGroup,
        pages: impl FnOnce(&mut Router, &str),
    ) {
        let pages_config = &panel.tenancy.as_ref().expect("tenant panel").pages;
        if let Some(registration) = &pages_config.registration {
            route.middleware(middleware.clone()).group(|route| {
                registration.routes(route, panel, &panel.path);
            });
        }
        // A data request names its tenant like an API request, without a page continuation.
        let identify = IdentifyTenant {
            panel: Arc::clone(panel),
            api: true,
        };
        let mut data = route.middleware(
            middleware
                .clone()
                .with(identify)
                .with(self.middleware.clone()),
        );
        if let Some(domain) = &self.domain
            && domain != "{tenant}"
        {
            data = data.domain(domain);
        }
        data.group(|route| data_routes(route, &self.path(panel, "{tenant}"), panel));
        let middleware = middleware.with(IdentifyTenant {
            panel: Arc::clone(panel),
            api: false,
        });
        let mut group = route.middleware(middleware.clone().with(self.middleware.clone()));
        if let Some(domain) = &self.domain
            && domain != "{tenant}"
        {
            group = group.domain(domain);
        }
        group.group(|route| {
            let path = self.path(panel, "{tenant}");
            pages(route, &path);
            if let Some(profile) = &pages_config.profile {
                profile.routes(route, panel, &path);
            }
        });
        if self.domain.as_deref() != Some("{tenant}") {
            route
                .middleware(middleware)
                .group(|route| panel.home(route, &panel.path));
        }
    }

    /// Mounts API routes under the tenant's path segment or domain, with its middleware, but
    /// without page continuations or a fallback to the user's default tenant.
    pub(super) fn api_routes(
        &self,
        route: &mut Router,
        panel: &Arc<Settings>,
        routes: impl FnOnce(&mut Router, &str),
    ) {
        let prefix = self.api_mount(&panel.id);
        let identify = IdentifyTenant {
            panel: Arc::clone(panel),
            api: true,
        };
        let mut group = route.middleware(
            MiddlewareGroup::new()
                .with(identify)
                .with(self.middleware.clone()),
        );
        if let Some(domain) = &self.domain
            && domain != "{tenant}"
        {
            group = group.domain(domain);
        }
        group.group(|route| routes(route, &prefix));
    }

    /// The domain pattern of tenant routes, such as `{tenant}.example.com`.
    pub(super) fn domain(&self) -> Option<&str> {
        self.domain.as_deref()
    }

    /// The path that the panel's API routes start with, after the application's API prefix.
    pub(super) fn api_mount(&self, panel: &str) -> String {
        let base = format!("/{panel}");
        match (&self.domain, self.prefix.as_str()) {
            (Some(_), _) => base,
            (None, "") => format!("{base}/{{tenant}}"),
            (None, prefix) => format!("{base}/{prefix}/{{tenant}}"),
        }
    }
}

#[derive(Clone)]
struct IdentifyTenant {
    panel: Arc<Settings>,
    api: bool,
}

impl Middleware for IdentifyTenant {
    async fn handle(&self, mut request: Request, next: Next) -> laravel::Result<Response> {
        let tenancy = self.panel.tenancy.as_ref().expect("tenant panel");
        if !(tenancy.identify)(&self.panel, &mut request, self.api).await? {
            return tenancy
                .pages
                .redirect_to_registration(Context::new(request, Arc::clone(&self.panel)))
                .await;
        }
        Ok(next.run(request).await)
    }
}

#[derive(Clone)]
pub(crate) struct Verified {
    pub(crate) panel: Arc<Settings>,
    pub(crate) model: Instance,
    pub(crate) key: String,
    pub(crate) identity: String,
    pub(crate) approval_identity: fn(&Instance) -> laravel::Result<(&'static str, String)>,
    pub(crate) allows:
        for<'a> fn(&'a (dyn Any + Sync), &'a (dyn Any + Sync)) -> BoxFuture<'a, bool>,
}

impl Verified {
    fn new<User: HasTenants<T>, T: Model>(
        panel: &Arc<Settings>,
        tenant: &T,
    ) -> laravel::Result<Self> {
        Ok(Self {
            panel: Arc::clone(panel),
            model: Arc::new(tenant.clone()),
            key: T::META.key.get(tenant).to_string(),
            identity: serde_json::to_string(&(T::META.table, T::META.key.get(tenant)))?,
            approval_identity: |model| {
                let tenant = model.downcast_ref::<T>().or_abort(403)?;
                Ok((type_name::<T>(), crate::history::subject(tenant)?))
            },
            allows: |user, tenant| {
                let user = (user as &dyn Any).downcast_ref::<User>();
                let tenant = (tenant as &dyn Any).downcast_ref::<T>();
                Box::pin(async move {
                    user.or_abort(403)?
                        .can_access_tenant(tenant.or_abort(403)?)
                        .await
                })
            },
        })
    }

    pub(crate) fn current() -> Option<Self> {
        Self::slot()?.get().cloned()
    }

    fn remember(self, request: &mut Request) -> laravel::Result<()> {
        Self::slot()
            .or_abort(403)?
            .set(self.clone())
            .map_err(|_| laravel::abort(403))?;
        request.extensions_mut().insert(self);
        Ok(())
    }

    fn slot() -> Option<Arc<OnceLock<Self>>> {
        super::panel_local()
    }

    pub(crate) fn scope<M: Model>(&self) -> Option<&TenantScope<M>> {
        self.panel.tenancy.as_ref()?.scope::<M>()
    }

    pub(crate) fn relationship(&self) -> &str {
        &self
            .panel
            .tenancy
            .as_ref()
            .expect("verified tenant")
            .relationship
    }
}

impl Settings {
    pub(crate) fn resource_prefix(
        &self,
        tenant: Option<&(dyn Any + Send + Sync)>,
        origin: &str,
        absolute: bool,
    ) -> laravel::Result<String> {
        let mut prefix = if absolute {
            origin.trim_end_matches('/').to_owned()
        } else {
            String::new()
        };
        if let Some(tenancy) = &self.tenancy {
            let tenant =
                tenant.ok_or_else(|| laravel::Error::msg("supply a tenant for this panel"))?;
            let key = (tenancy.route_key)(self, tenant)?;
            if let Some(domain) = self.tenant_routes.domain() {
                prefix = tenant_origin(origin, domain, &key)?;
            }
            prefix.push_str(&self.tenant_routes.path(self, &segment(&key)?));
        } else {
            prefix.push_str(&self.path);
        }
        Ok(prefix)
    }

    /// The origin and path that the panel's API routes have for the tenant, without the
    /// application's API prefix.
    #[cfg(feature = "agents")]
    pub(crate) fn tenant_api_mount(
        &self,
        tenant: &(dyn Any + Send + Sync),
        origin: &str,
    ) -> laravel::Result<(String, String)> {
        let tenancy = self.tenancy.as_ref().or_abort(404)?;
        let key = (tenancy.route_key)(self, tenant)?;
        let mount = self.tenant_routes.api_mount(&self.id);
        match self.tenant_routes.domain() {
            Some(domain) => Ok((tenant_origin(origin, domain, &key)?, mount)),
            None => Ok((
                origin.to_owned(),
                mount.replace("{tenant}", &segment(&key)?),
            )),
        }
    }
}

fn route_key<T: Model + RouteParam>(panel: &Settings, tenant: &dyn Any) -> laravel::Result<String> {
    let field = panel
        .tenancy
        .as_ref()
        .and_then(|tenancy| tenancy.slug.as_ref())
        .map(AttributeName::resolve::<T>)
        .transpose()?
        .or(panel.tenant_routes.domain_field.as_deref());
    tenant
        .downcast_ref::<T>()
        .ok_or_else(|| laravel::Error::msg("wrong tenant model for this panel"))?
        .__to_route_field(field)
        .map_err(laravel::Error::msg)
}

pub(crate) fn segment(key: &str) -> laravel::Result<String> {
    if matches!(key, "" | "." | "..") || key.contains(['/', '\\']) {
        return Err(laravel::abort(404));
    }
    Ok(utf8_percent_encode(key, SEGMENT).to_string())
}

fn tenant_origin(origin: &str, domain: &str, key: &str) -> laravel::Result<String> {
    let host = domain.replace("{tenant}", key);
    if !host
        .bytes()
        .all(|byte| byte.is_ascii_alphanumeric() || b".-_".contains(&byte))
    {
        return Err(laravel::abort(404));
    }
    let mut origin = Url::parse(origin)?;
    origin.set_host(Some(&host))?;
    Ok(origin.origin().ascii_serialization())
}

async fn identify<User: HasTenants<T>, T: Model + RouteModel + RouteParam>(
    panel: &Arc<Settings>,
    request: &mut Request,
    api: bool,
) -> laravel::Result<bool> {
    let tenancy = panel.tenancy.as_ref().expect("tenant panel");
    let routes = &panel.tenant_routes;
    let user = request.user::<User>().await?.or_abort(401)?;
    let field = tenancy
        .slug
        .as_ref()
        .map(AttributeName::resolve::<T>)
        .transpose()?
        .or(routes.domain_field.as_deref());
    let key = if routes.domain.as_deref() == Some("{tenant}") {
        Some(request.host())
    } else {
        request.route("tenant").map(str::to_owned)
    };
    let tenant = match key {
        // An API route always names its tenant.
        None if api => return Err(laravel::abort(404)),
        None => match user.get_default_tenant(&panel.id).await? {
            Some(tenant) => tenant,
            None => match user.get_tenants(&panel.id).await?.into_iter().next() {
                Some(tenant) => tenant,
                None => return Ok(false),
            },
        },
        Some(key) => {
            if let Some(resolve) = &tenancy.resolve {
                resolve(request, key)
                    .await?
                    .downcast_ref::<T>()
                    .or_abort(404)?
                    .clone()
            } else {
                let parameter = __Parameter {
                    name: "tenant".to_owned(),
                    value: key,
                    field: field.map(str::to_owned),
                    // Extractors only matter when parent parameters scope the lookup.
                    extractors: Arc::from([]),
                };
                #[expect(
                    clippy::disallowed_methods,
                    reason = "resolve the candidate tenant before checking membership"
                )]
                let tenant = T::__find_in_route(&parameter, &[]).await?;
                tenant.or_abort(404)?
            }
        }
    };
    if !user.can_access_tenant(&tenant).await? {
        return Err(laravel::abort(404));
    }

    let verified = Verified::new::<User, T>(panel, &tenant)?;
    if api {
        verified.remember(request)?;
        request.extensions_mut().insert(tenant);
        return Ok(true);
    }

    let key = tenant
        .__to_route_field(field)
        .map_err(laravel::Error::msg)?;
    let origin = if let Some(domain) = &routes.domain {
        tenant_origin(&request.origin(), domain, &key)?
    } else {
        String::new()
    };
    let key = segment(&key)?;
    let path = routes.path(panel, &key);
    let viewer = serde_json::to_string(&(
        type_name::<User>(),
        user.auth_id(),
        type_name::<T>(),
        T::META.key.get(&tenant),
    ))?;
    let methods_url = continuation(request, &panel.id, &viewer, 404)?;
    verified.remember(request)?;
    request.extensions_mut().insert(tenant);
    request.extensions_mut().insert(TenantRoute {
        path,
        methods_url,
        origin,
        viewer,
    });
    Ok(true)
}
