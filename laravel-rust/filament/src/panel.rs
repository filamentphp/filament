#[cfg(feature = "agents")]
pub(crate) mod agent_tools;
pub mod auth;
mod embedding;
#[cfg(feature = "database")]
mod global_search;
#[cfg(feature = "database")]
pub(crate) mod inspection;
#[cfg(feature = "database")]
pub(crate) mod json_api;
#[cfg(feature = "database")]
pub(crate) mod origin;
mod plugin;
#[cfg(feature = "database")]
mod realtime_navigation;
#[cfg(feature = "database")]
pub(crate) mod tenancy;

#[cfg(feature = "database")]
use std::any::Any;
use std::any::TypeId;
use std::borrow::Cow;
use std::collections::{BTreeMap, BTreeSet};
#[cfg(feature = "database")]
use std::fmt;
use std::marker::PhantomData;
use std::sync::{Arc, Mutex, OnceLock};

use laravel::OrAbort;
use laravel::auth::Authenticatable;
#[cfg(feature = "database")]
use laravel::axum::extract::OriginalUri;
use laravel::config::filesystems::Filesystems;
use laravel::container::{Container, Registrar};
use laravel::foundation::ServiceProvider;
use laravel::http::middleware::{LimitBody, LimitUploads};
use laravel::http::{
    IntoMiddleware, IntoResponse, Json, MiddlewareGroup, Redirect, Request, Response,
};
use laravel::inertia::{self, props};
use laravel::routing::Router;
use laravel::validation::InvalidInput;
#[cfg(feature = "database")]
use laravel_core::context::{Context as LaravelContext, Internals, RequestState};
#[cfg(feature = "database")]
use laravel_core::crypt::hmac;
use laravel_core::lang;
use laravel_http::http::identity::Identify;
use percent_encoding::percent_decode_str;
use serde::Serialize;
use serde_json::{Map, Value};
#[cfg(feature = "database")]
use url::form_urlencoded;

use self::auth::{Accounts, PanelAccess};
pub use self::plugin::Plugin;
use self::plugin::RegisteredPlugin;
#[cfg(feature = "database")]
use crate::actions::files::Download;
use crate::actions::{Action, Actions, RegisteredAction};
#[cfg(feature = "agents")]
use crate::agents::{Agent, Conversations, RegisteredAgent};
#[cfg(feature = "database")]
use crate::collaboration::audience::{PageSlug, Participant};
#[cfg(feature = "database")]
use crate::database_notifications::{self, Mailbox};
use crate::error_notifications::ErrorNotifications;
use crate::navigation::{GroupProps, Navigation, NavigationGroup, NavigationItem, setting};
use crate::notifications::broadcast;
use crate::page::{Page, PageProps, ResourcePage, filled};
#[cfg(feature = "database")]
use crate::pages::SubNavigationPosition;
use crate::props::Prop;
#[cfg(feature = "database")]
use crate::realtime::Realtime;
use crate::realtime::Subscription;
#[cfg(feature = "database")]
use crate::resources::pages::Kind;
#[cfg(feature = "database")]
use crate::resources::{
    RegisteredResource, Registration, Resource, ResourceRecord, open_api, valid_segment,
};
use crate::schemas::{Dispatch, Node};
use crate::tree::{self, Mode};
use crate::upload::{FORM_OVERHEAD, PendingUpload, UploadThrottle};
use crate::{Context, Schema};

/// The theme of panels that don't set their own, which the Vite plugin adds to the app's build.
const DEFAULT_THEME: &str = "node_modules/@filament-hq/ui/core/theme.css";

/// The frontend component that renders every panel page.
const PAGE_COMPONENT: &str = "node_modules/@filament-hq/ui/react/pages/page.tsx";

/// The baseline should not reduce the space available for the form's values.
pub(crate) const MAX_METHOD_BODY: usize = 512 * 1024;

/// How many levels deep the body of a request that calls a component's method may nest: the
/// body's object is the first level, and each list or object inside it opens another, so a
/// value directly in `state` is at the second.
const MAX_METHOD_DEPTH: usize = 64;

/// The longest component key or method name in a method request, in bytes.
pub(crate) const MAX_ADDRESS_BYTES: usize = 1024;

const MAX_LOADED_SCHEMAS: usize = 500;

/// What a request over one of the limits of a method request gets, with a `413`, as Laravel's
/// own body limit answers.
const TOO_LARGE: &str = "filament-forms::uploads.errors.too_large";

/// A panel without a session guard.
#[derive(Clone, Debug)]
pub struct Public;

/// A Filament panel: a set of pages under one path, such as `/admin`.
///
/// Register each panel as a service provider:
///
/// ```no_run
/// use filament::{Page, Panel};
/// use laravel::Application;
///
/// Application::configure()
///     .with_providers(|providers| {
///         providers.add(
///             Panel::new("admin")
///                 .pages([Page::new("settings")]),
///         );
///     });
/// ```
///
/// When the app boots, the panel checks its pages, forms, and fields, and stops the app with a
/// list of every mistake, such as two fields of a form with the same name.
#[derive(Clone, Debug)]
pub struct Panel<User = Public, Tenant = Public> {
    pub(crate) settings: Settings,
    accounts: Option<Accounts<User>>,
    tenant: PhantomData<Tenant>,
}

impl Panel {
    /// Creates a panel served at `/{id}`, with the app's name as its brand name and one empty
    /// "Dashboard" page.
    #[must_use]
    pub fn new(id: impl Into<String>) -> Self {
        let id = id.into();

        Self {
            settings: Settings {
                path: normalize_path(&id),
                id,
                brand_name: None,
                notifications: None,
                error_notifications: ErrorNotifications::default(),
                broadcasting: true.into(),
                #[cfg(feature = "database")]
                database_notifications: None,
                #[cfg(feature = "agents")]
                agent: None,
                #[cfg(feature = "database")]
                origin_routes: OnceLock::new(),
                vite_theme: None,
                middleware_group: None,
                middleware: MiddlewareGroup::new(),
                #[cfg(feature = "database")]
                api_middleware: MiddlewareGroup::new(),
                #[cfg(feature = "database")]
                open_api: false,
                #[cfg(feature = "database")]
                modify_open_api: None,
                pages: vec![Arc::new(Page::new("dashboard"))],
                embeddable_schemas: Vec::new(),
                #[cfg(feature = "database")]
                resources: Vec::new(),
                #[cfg(feature = "database")]
                read_only_relation_managers: true.into(),
                #[cfg(feature = "database")]
                global_search: global_search::Settings::default(),
                #[cfg(feature = "database")]
                realtime_navigation_badges: Vec::new(),
                #[cfg(feature = "database")]
                tenancy: None,
                #[cfg(feature = "database")]
                tenant_routes: tenancy::TenantRoutes::default(),
                top_navigation: false.into(),
                unsaved_changes_alerts: false.into(),
                sidebar_collapsible_on_desktop: false.into(),
                sidebar_fully_collapsible_on_desktop: false.into(),
                collapsible_navigation_groups: true.into(),
                #[cfg(feature = "database")]
                sub_navigation_position: SubNavigationPosition::Start.into(),
                navigation_groups: Vec::new(),
                navigation_items: Vec::new(),
                profile_action: OnceLock::new(),
                actions: OnceLock::new(),
                shared_actions: Actions::default(),
                plugins: Vec::new(),
                registering_plugin: None,
            },
            accounts: None,
            tenant: PhantomData,
        }
    }

    /// Adds a login page and POST logout route using the application's session guard.
    /// Set `can_access_panel()` explicitly to choose which users may enter.
    #[must_use]
    pub fn login<User: Authenticatable>(self) -> Panel<User> {
        Panel {
            settings: self.settings,
            accounts: Some(Accounts::new(true)),
            tenant: PhantomData,
        }
    }

    /// Checks the session guard's user on every request without registering account routes.
    #[must_use]
    pub fn can_access_panel<User: Authenticatable>(
        self,
        condition: impl PanelAccess<User>,
    ) -> Panel<User> {
        Panel::<User> {
            settings: self.settings,
            accounts: Some(Accounts::new(false)),
            tenant: PhantomData,
        }
        .can_access_panel(condition)
    }
}

impl<User, Tenant> Panel<User, Tenant> {
    /// Whether relation managers on View pages block writes unless overridden.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn read_only_relation_managers_on_resource_view_pages_by_default(
        mut self,
        condition: impl Into<Prop<bool>>,
    ) -> Self {
        self.settings.read_only_relation_managers = condition.into();
        self
    }

    /// Serves the panel at another path, such as `/` or `/app`. It gets a leading `/` and loses
    /// any trailing one.
    #[must_use]
    pub fn path(mut self, path: impl AsRef<str>) -> Self {
        self.settings.path = normalize_path(path.as_ref());
        self
    }

    /// Sets the name shown at the top of the panel instead of the app's name, `APP_NAME`.
    #[must_use]
    pub fn brand_name(mut self, brand_name: impl Into<String>) -> Self {
        self.settings.brand_name = filled(brand_name.into());
        self
    }

    /// Sets the default popup duration in milliseconds.
    #[must_use]
    pub fn notification_duration(mut self, milliseconds: u32) -> Self {
        self.settings.notifications.get_or_insert_default().duration = Some(milliseconds);
        self
    }

    /// Sets the default agent for authenticated panel pages.
    #[cfg(feature = "agents")]
    #[must_use]
    pub fn agent(mut self, agent: Agent<impl laravel::ai::Agent<Output = String> + Clone>) -> Self {
        self.settings.agent = Some(agent.register());
        self
    }

    /// Removes the panel's default agent.
    #[cfg(feature = "agents")]
    #[must_use]
    pub fn without_agent(mut self) -> Self {
        self.settings.agent = None;
        self
    }

    /// Sets whether regular panel pages receive live notifications. Enabled by default.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn broadcasting(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        assert!(
            !condition.is_expression(),
            "broadcast notifications do not support form expressions"
        );
        self.settings.broadcasting = condition;
        self
    }

    /// Shows the signed-in user's database notifications on panel pages.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn database_notifications(
        mut self,
        condition: impl Into<crate::props::Prop<bool>>,
    ) -> Self {
        let condition = condition.into();
        assert!(
            !condition.is_expression(),
            "database notifications do not support form expressions"
        );
        self.settings.database_notifications =
            (condition.value() != Some(&false)).then_some(condition);
        self
    }

    /// Replaces the browser's error page with a notification when a request fails, outside debug
    /// mode. It's on by default.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn error_notifications(mut self, condition: impl Into<crate::props::Prop<bool>>) -> Self {
        let condition = condition.into();
        assert!(
            !condition.is_expression(),
            "error notifications do not support form expressions"
        );
        self.settings.error_notifications.enabled = Some(condition);
        self
    }

    /// Sets the notification shown when a request fails with a status code that has none of its
    /// own. An empty body shows only the title.
    #[must_use]
    pub fn register_error_notification(
        mut self,
        title: impl Into<crate::props::Prop<String>>,
        body: impl Into<crate::props::Prop<String>>,
    ) -> Self {
        self.settings
            .error_notifications
            .register(None, title.into(), body.into());
        self
    }

    /// Sets the notification shown when a request fails with this HTTP status code.
    #[must_use]
    pub fn register_error_notification_for(
        mut self,
        status_code: u16,
        title: impl Into<crate::props::Prop<String>>,
        body: impl Into<crate::props::Prop<String>>,
    ) -> Self {
        self.settings
            .error_notifications
            .register(Some(status_code), title.into(), body.into());
        self
    }

    /// Shows nothing when a request fails with this HTTP status code.
    #[must_use]
    pub fn hidden_error_notification(mut self, status_code: u16) -> Self {
        self.settings.error_notifications.hide(status_code);
        self
    }

    /// Leaves a request that fails with this HTTP status code to the browser's own error
    /// handling.
    #[must_use]
    pub fn disabled_error_notification(mut self, status_code: u16) -> Self {
        self.settings.error_notifications.disable(status_code);
        self
    }

    /// Places popups horizontally, by default at the end of the reading direction.
    #[must_use]
    pub fn notifications_alignment(mut self, alignment: crate::Alignment) -> Self {
        self.settings
            .notifications
            .get_or_insert_default()
            .alignment = Some(alignment);
        self
    }

    /// Places popups vertically, by default at the top.
    #[must_use]
    pub fn notifications_vertical_alignment(mut self, alignment: crate::VerticalAlignment) -> Self {
        self.settings
            .notifications
            .get_or_insert_default()
            .vertical_alignment = Some(alignment);
        self
    }

    /// Loads this CSS file, a Vite input of the app, on the panel's pages instead of Filament's
    /// default theme. It usually imports `@filament-hq/ui/theme.css` and overrides parts of it.
    #[must_use]
    pub fn vite_theme(mut self, path: impl Into<String>) -> Self {
        self.settings.vite_theme = Some(path.into());
        self
    }

    /// Replaces the inherited `web` middleware on this panel's routes. The group must provide
    /// cookies, sessions, request-forgery protection and Inertia integration. Global middleware
    /// and additions from `middleware()` still run. Each call replaces the previous group.
    #[must_use]
    pub fn middleware_group(mut self, middleware: MiddlewareGroup) -> Self {
        self.settings.middleware_group = Some(middleware);
        self
    }

    /// Appends middleware to every route of the panel, after its base middleware group, such as
    /// `laravel::auth::Authenticate` to let only logged-in users in. This also runs on any
    /// built-in account pages, including login.
    #[must_use]
    pub fn middleware(mut self, middleware: impl IntoMiddleware) -> Self {
        self.settings.middleware.append(middleware);
        self
    }

    /// Replaces the panel's pages. They appear in the navigation in this order unless they set
    /// [`Page::navigation_sort`], and the panel's own path redirects to the first listed page
    /// the user can access. Pages from [plugins](Plugin) stay. Inside [`Plugin::register`], this replaces the
    /// plugin's pages instead.
    #[must_use]
    pub fn pages(mut self, pages: impl IntoIterator<Item = Page>) -> Self {
        let pages = pages.into_iter().map(Page::prepare).collect();
        if let Some(index) = self.settings.registering_plugin {
            self.settings.plugins[index].pages = pages;
            return self;
        }
        self.settings.pages = pages;
        #[cfg(feature = "database")]
        for resource in &self.settings.resources {
            self.settings.pages.extend(resource.pages.iter().cloned());
        }
        self
    }

    /// Replaces the panel's shared actions without adding routes.
    ///
    /// # Panics
    /// Panics for blank or duplicate names.
    #[must_use]
    pub fn actions<const N: usize>(mut self, actions: [&dyn RegisteredAction<Self>; N]) -> Self {
        self.settings.shared_actions = Actions::new(actions);
        self
    }

    /// Copies the action's UI settings for a placement.
    ///
    /// # Errors
    /// Returns an error if the name is not registered.
    pub fn action(&self, name: &str) -> laravel::Result<Action> {
        self.settings.shared_actions.get(name)
    }

    /// Appends middleware to API routes before the panel's shared middleware.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn api_middleware(mut self, middleware: impl IntoMiddleware) -> Self {
        self.settings.api_middleware.append(middleware);
        self
    }

    /// Publishes an `OpenAPI` document for the authenticated caller at `/api/{panel}/openapi.json`.
    ///
    /// # Panics
    /// Panics if the panel ID isn't a valid API path segment.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn open_api(mut self, condition: bool) -> Self {
        let id = &self.settings.id;
        assert!(
            !condition || valid_segment(id),
            "invalid API panel ID [{id}]"
        );
        self.settings.open_api = condition;
        self
    }

    /// Replaces the callback that adjusts each caller's generated `OpenAPI` document.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn modify_open_api_using(
        mut self,
        modify: impl Fn(&Request, Value) -> Value + Send + Sync + 'static,
    ) -> Self {
        self.settings.modify_open_api = Some(ModifyOpenApi(Arc::new(modify)));
        self
    }

    /// Restores the unmodified `OpenAPI` document.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_modify_open_api_using(mut self) -> Self {
        self.settings.modify_open_api = None;
        self
    }

    /// Adds resources with their registered pages and API routes.
    ///
    /// # Panics
    ///
    /// Panics for duplicate slugs or record audience checks, invalid API route segments, unknown or duplicate API lists,
    /// attribute schemas for columns from another model, invalid parent route parameters or
    /// relationships of a nested resource, or if the same resource instance is registered both
    /// with and without tenant scoping.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn resources(
        mut self,
        resources: impl IntoIterator<Item = impl Into<RegisteredResource<Tenant>>>,
    ) -> Self {
        for resource in resources {
            let resource = resource.into().registration;
            if let Some(tenancy) = &mut self.settings.tenancy
                && let Some((model, scope)) = &resource.tenant_scope
            {
                tenancy
                    .models
                    .entry(*model)
                    .or_insert_with(|| Arc::clone(scope));
            }
            self.settings.pages.extend(resource.pages.iter().cloned());
            self.settings.resources.push(resource);
        }
        let mut slugs = BTreeSet::new();
        let mut audiences = BTreeSet::new();
        for resource in &self.settings.resources {
            resource.definition.validate_api(&self.settings.id);
            assert!(
                slugs.insert(&resource.slug),
                "duplicate resource slug [{}] in panel [{}]",
                resource.slug,
                self.settings.id
            );
            for name in resource.participants.keys() {
                assert!(
                    audiences.insert((resource.model, name)),
                    "panel [{}] has more than one participant check for the model of [{}] and audience {name:?}",
                    self.settings.id,
                    resource.slug
                );
            }
        }
        self
    }

    /// Looks up a resource by slug for the given model and access type.
    ///
    /// # Errors
    ///
    /// Returns an error if the slug isn't registered or either type differs.
    #[cfg(feature = "database")]
    pub fn resource<M: ResourceRecord, A: 'static>(
        &self,
        slug: &str,
    ) -> laravel::Result<&Resource<M, A>> {
        self.settings.resource(slug)
    }

    /// Displays navigation in the topbar instead of the sidebar on desktop.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn top_navigation(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.settings.top_navigation = setting(condition);
        self
    }

    /// Asks before navigation discards unsaved edits on create and edit pages, and in open
    /// modals that don't choose for themselves. Disabled by default.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn unsaved_changes_alerts(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.settings.unsaved_changes_alerts = setting(condition);
        self
    }

    /// Lets users collapse the sidebar to icons on desktop.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn sidebar_collapsible_on_desktop(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.settings.sidebar_collapsible_on_desktop = setting(condition);
        self
    }

    /// Lets users hide the entire sidebar on desktop.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn sidebar_fully_collapsible_on_desktop(
        mut self,
        condition: impl Into<Prop<bool>>,
    ) -> Self {
        self.settings.sidebar_fully_collapsible_on_desktop = setting(condition);
        self
    }

    /// Sets whether users can collapse sidebar groups by default. Enabled by default.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn collapsible_navigation_groups(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.settings.collapsible_navigation_groups = setting(condition);
        self
    }

    /// Sets where resource record pages show their sub-navigation, unless their resource or the
    /// page sets a position. Defaults to [`SubNavigationPosition::Start`].
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed position or a context callback.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn sub_navigation_position(
        mut self,
        position: impl Into<Prop<SubNavigationPosition>>,
    ) -> Self {
        self.settings.sub_navigation_position = setting(position);
        self
    }

    /// Registers groups for the panel's navigation, after any that earlier calls registered.
    /// They come after ungrouped pages, in this order, and before groups that aren't
    /// registered. A page joins one with [`Page::navigation_group`] and its label, and the
    /// group's icon shows beside it.
    #[must_use]
    pub fn navigation_groups(
        mut self,
        groups: impl IntoIterator<Item = impl Into<NavigationGroup>>,
    ) -> Self {
        self.settings
            .navigation_groups
            .extend(groups.into_iter().map(Into::into));
        self
    }

    /// Appends custom links and parents. At equal sort positions they precede page links.
    #[must_use]
    pub fn navigation_items(mut self, items: impl IntoIterator<Item = NavigationItem>) -> Self {
        self.settings.navigation_items.extend(items);
        self
    }
}

#[derive(Clone, Debug)]
pub(crate) struct Settings {
    pub(crate) id: String,
    pub(crate) path: String,
    brand_name: Option<String>,
    notifications: Option<crate::notifications::Settings>,
    error_notifications: ErrorNotifications,
    pub(crate) broadcasting: Prop<bool>,
    #[cfg(feature = "database")]
    pub(crate) database_notifications: Option<crate::props::Prop<bool>>,
    #[cfg(feature = "agents")]
    pub(crate) agent: Option<RegisteredAgent>,
    #[cfg(feature = "database")]
    origin_routes: OnceLock<laravel::axum::Router>,
    vite_theme: Option<String>,
    middleware_group: Option<MiddlewareGroup>,
    middleware: MiddlewareGroup,
    #[cfg(feature = "database")]
    api_middleware: MiddlewareGroup,
    #[cfg(feature = "database")]
    open_api: bool,
    #[cfg(feature = "database")]
    modify_open_api: Option<ModifyOpenApi>,
    pub(crate) pages: Vec<Arc<Page>>,
    embeddable_schemas: Vec<Schema>,
    #[cfg(feature = "database")]
    pub(crate) resources: Vec<Registration>,
    #[cfg(feature = "database")]
    pub(crate) read_only_relation_managers: Prop<bool>,
    #[cfg(feature = "database")]
    global_search: global_search::Settings,
    #[cfg(feature = "database")]
    realtime_navigation_badges: Vec<String>,
    #[cfg(feature = "database")]
    tenancy: Option<tenancy::Tenancy>,
    #[cfg(feature = "database")]
    tenant_routes: tenancy::TenantRoutes,
    top_navigation: Prop<bool>,
    pub(crate) unsaved_changes_alerts: Prop<bool>,
    sidebar_collapsible_on_desktop: Prop<bool>,
    sidebar_fully_collapsible_on_desktop: Prop<bool>,
    pub(crate) collapsible_navigation_groups: Prop<bool>,
    #[cfg(feature = "database")]
    pub(crate) sub_navigation_position: Prop<SubNavigationPosition>,
    navigation_groups: Vec<NavigationGroup>,
    navigation_items: Vec<NavigationItem>,
    profile_action: OnceLock<(Arc<Page>, Schema)>,
    actions: OnceLock<Schema>,
    pub(crate) shared_actions: Actions,
    plugins: Vec<RegisteredPlugin>,
    /// The index in `plugins` of the plugin whose registration is running.
    registering_plugin: Option<usize>,
}

impl Settings {
    #[cfg(feature = "database")]
    pub(crate) fn resource<M: ResourceRecord, A: 'static>(
        &self,
        slug: &str,
    ) -> laravel::Result<&Resource<M, A>> {
        self.resources
            .iter()
            .find(|resource| resource.slug == slug)
            .and_then(|resource| (resource.definition.as_ref() as &dyn Any).downcast_ref())
            .ok_or_else(|| {
                laravel::Error::msg(format!(
                    "no matching resource [{slug}] in panel [{}]",
                    self.id
                ))
            })
    }

    pub(crate) fn resource_page(&self, slug: &str, name: &str) -> Option<&Page> {
        self.pages
            .iter()
            .find(|page| {
                page.resource
                    .as_ref()
                    .is_some_and(|resource| resource.slug == slug && resource.name == name)
            })
            .map(AsRef::as_ref)
    }

    #[cfg_attr(
        not(feature = "database"),
        expect(
            clippy::unused_self,
            reason = "only database-backed panels can have tenants"
        )
    )]
    pub(crate) fn has_tenancy(&self) -> bool {
        #[cfg(feature = "database")]
        return self.tenancy.is_some();
        #[cfg(not(feature = "database"))]
        false
    }

    pub(crate) fn current_path<'a>(&'a self, request: &'a Request) -> &'a str {
        if !self.has_tenancy() {
            return &self.path;
        }
        request
            .extension::<TenantRoute>()
            .map_or(&self.path, |route| &route.path)
    }

    fn home(self: &Arc<Self>, route: &mut Router, path: &str) {
        if !self.pages.is_empty() || !self.navigation_items.is_empty() || self.has_tenancy() {
            let panel = Arc::clone(self);
            route.get(path, move |request: Request| async move {
                let context = Context::new(request, Arc::clone(&panel));
                let mut first = panel.navigation(&context).await?.first_page();
                if first.is_none() {
                    for page in &panel.pages {
                        if page.resource.as_ref().is_none_or(|resource| {
                            #[cfg(feature = "database")]
                            if !resource.ancestors.is_empty() {
                                return false;
                            }
                            resource.name == "index"
                        }) && page.can_access(&context).await?
                        {
                            first = Some(page);
                            break;
                        }
                    }
                }
                #[cfg(feature = "database")]
                let first = match (first, &panel.tenancy) {
                    (None, Some(tenancy)) => tenancy.pages.home(&context).await?,
                    _ => first,
                };
                let slug = first.or_abort(403)?.slug();
                let request = context.request();
                let origin = request
                    .extension::<TenantRoute>()
                    .map_or("", |route| &route.origin);
                let path = panel.current_path(request).trim_end_matches('/');
                let destination = format!("{origin}{path}/{slug}");
                if !origin.is_empty() && origin != request.origin() {
                    return inertia::location(destination).map(IntoResponse::into_response);
                }
                Ok(Redirect::to(destination).into_response())
            });
        }
    }

    fn url(&self, page: &Page) -> String {
        self.route(page.slug())
    }

    fn url_with_query(&self, page: &Page, request: &Request) -> String {
        if let Some(route) = request.extension::<TenantRoute>() {
            return route.methods_url.clone();
        }
        let mut url = if page.resource.is_some() {
            request.path().to_owned()
        } else {
            self.url(page)
        };
        if let Some(query) = request.uri().query() {
            url.push('?');
            url.push_str(query);
        }
        url
    }

    fn route(&self, slug: &str) -> String {
        format!("{}/{slug}", self.path.trim_end_matches('/'))
    }

    async fn navigation(&self, context: &Context) -> laravel::Result<Navigation<'_>> {
        Navigation::resolve(
            context,
            &self.pages,
            &self.navigation_items,
            &self.navigation_groups,
        )
        .await
    }

    async fn navigation_props(
        &self,
        context: &Context,
        page: &Page,
    ) -> laravel::Result<Vec<GroupProps>> {
        let path = self.current_path(context.request());
        self.navigation(context)
            .await?
            .props(page, path, context, &self.collapsible_navigation_groups)
            .await
    }

    fn brand_name(&self) -> String {
        self.brand_name
            .clone()
            .unwrap_or_else(|| laravel::config().app.name.clone())
    }

    #[cfg_attr(
        feature = "database",
        expect(
            clippy::too_many_lines,
            reason = "the page resolves panel props and drains eligible notifications in one request"
        )
    )]
    async fn render_page(
        &self,
        context: &Context,
        mut page: PageProps,
        current: Option<&Page>,
        protected: bool,
    ) -> laravel::Result<Response> {
        page.error_notifications = ErrorNotifications::props(
            &self.error_notifications,
            current.map(|page| &page.error_notifications),
            context,
        )
        .await?;
        let profile = if protected
            && current.is_some_and(|page| page.slug() != auth::PROFILE || self.has_tenancy())
            && let Some((page, action)) = self.profile_action.get()
            && page.can_access(context).await?
        {
            Some(action)
        } else {
            None
        };
        let mut actions = Vec::new();
        for schema in [profile, self.actions.get()]
            .into_iter()
            .flatten()
            .filter(|_| protected)
        {
            let tree = tree::root(schema, context).await?;
            actions.extend(
                tree.render_all(&tree.roots, context, context.state())
                    .await?,
            );
        }
        let path = self.current_path(context.request());
        #[cfg(feature = "database")]
        let mailbox = Mailbox::current(context).await?;
        let show_navigation = current.is_some_and(|page| !page.is_simple);
        let panel = PanelProps {
            id: self.id.clone(),
            path: path.to_owned(),
            brand_name: self.brand_name(),
            notifications: self.notifications,
            broadcast_notifications: if show_navigation {
                broadcast::subscription(context).await?
            } else {
                None
            },
            #[cfg(feature = "database")]
            database_notifications: match &mailbox {
                Some(mailbox) => Some(mailbox.props().await?),
                None => None,
            },
            #[cfg(feature = "database")]
            global_search: match current {
                Some(page) if context.has_global_search(page).await? => {
                    Some(self.global_search.props(context).await?)
                }
                _ => None,
            },
            #[cfg(feature = "agents")]
            agent: match current {
                Some(page) => Conversations::current(context, page)
                    .await?
                    .map(|agent| agent.props()),
                None => None,
            },
            #[cfg(feature = "database")]
            realtime_navigation_badges: match current {
                Some(page) => context.realtime_navigation_subscriptions(page).await?,
                None => Vec::new(),
            },
            navigation: match current {
                Some(page) => self.navigation_props(context, page).await?,
                None => Vec::new(),
            },
            top_navigation: show_navigation && self.top_navigation.resolve(context).await?,
            sidebar_collapsible_on_desktop: show_navigation
                && self.sidebar_collapsible_on_desktop.resolve(context).await?,
            sidebar_fully_collapsible_on_desktop: show_navigation
                && self
                    .sidebar_fully_collapsible_on_desktop
                    .resolve(context)
                    .await?,
            unsaved_changes_alerts: current.is_some()
                && self.unsaved_changes_alerts.resolve(context).await?,
            actions: (!actions.is_empty()).then_some(actions),
            #[cfg(feature = "database")]
            tenant_menu: match &self.tenancy {
                Some(tenancy) if context.tenant_viewer().is_some() => {
                    (tenancy.render_menu)(context).await?
                }
                _ => None,
            },
        };
        let mut response = inertia::render(
            "filament/Page",
            props! { panel, page, localization => inertia::always(crate::localization::props()) },
        )
        .with_view_data("filament", self.view_data());
        let request = context.request();
        if request.method() == "GET"
            && !request.prefetch()
            && request.header("x-inertia-partial-component").is_none()
        {
            let messages = crate::notifications::pull(request);
            #[cfg(feature = "database")]
            let messages = match mailbox {
                Some(mailbox) => mailbox.drain(messages).await?,
                None => messages,
            };
            if let Some(messages) = messages {
                response = response.flash("filamentNotifications", messages);
            }
        }
        if protected {
            response = response.encrypt_history(true);
        }
        Ok(response.into_response())
    }

    fn view_data(&self) -> ViewData {
        ViewData {
            theme: self
                .vite_theme
                .clone()
                .unwrap_or_else(|| DEFAULT_THEME.to_owned()),
            page: PAGE_COMPONENT,
        }
    }

    /// What's wrong with the setup of the panel's pages, forms, and fields, each with its
    /// location, such as `panel "admin", page "settings", form "settings", field "owner": ...`.
    /// Every page and form is checked, even a duplicate, and each line appears once, in
    /// definition order.
    #[expect(
        clippy::too_many_lines,
        reason = "every startup check reports through one ordered list"
    )]
    async fn problems<User: 'static>(
        &self,
        filesystems: &Filesystems,
        accounts: Option<&Accounts<User>>,
    ) -> laravel::Result<Vec<String>> {
        let panel = format!("panel \"{}\"", self.id);
        let mut problems = Vec::new();
        if let Some(settings) = self.notifications {
            if matches!(
                settings.alignment,
                Some(crate::Alignment::Justify | crate::Alignment::Between)
            ) {
                problems.push(format!("{panel}: invalid notification alignment"));
            }
            if settings
                .duration
                .is_some_and(|duration| !(1..=2_147_483_647).contains(&duration))
            {
                problems.push(format!("{panel}: invalid notification duration"));
            }
        }
        let mut slugs = BTreeSet::new();
        if accounts.is_some_and(|accounts| accounts.login) {
            slugs.insert("logout");
        }
        for (name, actions) in [
            (
                "profile_action",
                self.profile_action.get().map(|(_, schema)| schema),
            ),
            ("logout_action", self.actions.get()),
        ] {
            let Some(actions) = actions else { continue };
            let tree = tree::resolve(actions, &[], &[], Mode::Static(false)).await?;
            for problem in Page::tree_problems(&tree, None).await? {
                problems.push(format!("{panel}, {name}(){problem}"));
            }
        }
        if accounts.is_some_and(|accounts| accounts.access.is_none()) {
            problems.push(format!(
                "{panel}: login() requires an explicit can_access_panel() decision"
            ));
        }
        if accounts.is_some_and(|accounts| !accounts.login && accounts.requires_login) {
            problems.push(format!("{panel}: built-in account pages require login()"));
        }
        if let Some(problem) = accounts.and_then(|accounts| accounts.multi_factor.problem()) {
            problems.push(format!("{panel}: {problem}"));
        }
        #[cfg(feature = "database")]
        if let Some(problem) = accounts.and_then(Accounts::profile_problem) {
            problems.push(format!("{panel}: {problem}"));
        }
        #[cfg(feature = "database")]
        for resource in &self.resources {
            if let Some(ancestor) = resource.ancestors.last()
                && !self.resources.iter().any(|registered| {
                    Arc::ptr_eq(&registered.identity, &ancestor.resource.identity)
                        && registered.route_path == ancestor.resource.route_path
                })
            {
                problems.push(format!(
                    "{panel}, resource \"{}\": register its parent resource \"{}\" on the panel, with the slug it had when as_parent() was called",
                    resource.slug, ancestor.resource.slug
                ));
            }
        }
        if accounts.is_some_and(|accounts| accounts.revealable_passwords.is_expression()) {
            problems.push(format!(
                "{panel}: revealable_passwords() takes a fixed value or a closure, not an expression"
            ));
        }

        let account_pages = accounts
            .into_iter()
            .flat_map(|accounts| accounts.pages(self));
        for schema in &self.embeddable_schemas {
            let page = Page::new(schema.embedding_name()).content(schema.clone());
            for problem in page.problems(filesystems).await? {
                problems.push(format!("{panel}, schema \"{}\"{problem}", page.slug()));
            }
        }
        for page in account_pages.chain(&self.pages) {
            let location = format!("{panel}, page \"{}\"", page.slug());

            if let Err(problem) = register_slug(&mut slugs, page.slug()) {
                problems.push(format!("{location}: {problem}"));
            }

            for problem in page.problems(filesystems).await? {
                problems.push(format!("{location}{problem}"));
            }
        }

        #[cfg(feature = "database")]
        for slug in &self.realtime_navigation_badges {
            if !self
                .resources
                .iter()
                .any(|resource| resource.slug == *slug && resource.list_channel.is_some())
            {
                problems.push(format!(
                    "{panel}: realtime_navigation_badges() requires a registered model-backed resource with a table, not [{slug}]"
                ));
            }
        }

        #[cfg(feature = "database")]
        if let Some(tenancy) = &self.tenancy {
            tenancy
                .pages
                .validate(self, filesystems, &mut slugs, &mut problems)
                .await?;
            tenancy.menu.validate(self, &mut problems).await?;
        }

        let mut seen = BTreeSet::new();
        problems.retain(|problem| seen.insert(problem.clone()));
        Ok(problems)
    }
}

#[cfg(feature = "database")]
type OpenApiModifier = dyn Fn(&Request, Value) -> Value + Send + Sync;

#[cfg(feature = "database")]
#[derive(Clone)]
struct ModifyOpenApi(Arc<OpenApiModifier>);

#[cfg(feature = "database")]
impl fmt::Debug for ModifyOpenApi {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ModifyOpenApi")
            .finish_non_exhaustive()
    }
}

#[cfg(feature = "database")]
#[derive(Clone)]
pub(crate) struct CurrentPanel(Arc<Settings>);

#[cfg(feature = "database")]
impl CurrentPanel {
    fn slot() -> Option<Arc<OnceLock<Self>>> {
        panel_local()
    }

    pub(crate) fn restore(panel: Arc<Settings>) -> laravel::Result<()> {
        Self::slot()
            .or_abort(403)?
            .set(Self(panel))
            .map_err(|_| laravel::abort(403))
    }

    pub(crate) fn settings() -> Option<Arc<Settings>> {
        Self::slot()?.get().map(|panel| Arc::clone(&panel.0))
    }

    pub(crate) fn id() -> Option<String> {
        Self::slot()?.get().map(|panel| panel.0.id.clone())
    }
}

// A queued file runs in a fresh application context, not an HTTP request. Keep its
// verified state local to that unit of work, including when dispatched synchronously.
#[cfg(feature = "database")]
pub(crate) fn panel_local<T: Default + Send + Sync + 'static>() -> Option<Arc<T>> {
    LaravelContext::current().map(|context| {
        context
            .request()
            .map_or_else(|| context.local(), RequestState::local)
    })
}

#[cfg(feature = "database")]
impl laravel::http::Middleware for CurrentPanel {
    async fn handle(
        &self,
        request: Request,
        next: laravel::http::Next,
    ) -> laravel::Result<Response> {
        Self::slot()
            .or_abort(403)?
            .set(self.clone())
            .map_err(|_| laravel::abort(403))?;
        Ok(next.run(request).await)
    }
}

#[cfg(feature = "database")]
fn register_resources<User>(
    app: &mut Registrar,
    panel: Arc<Settings>,
    accounts: Option<&Arc<Accounts<User>>>,
) {
    for resource in &panel.resources {
        if let Some(observe) = resource.observe_creates {
            observe(app.events());
        }
        resource.panels.lock().expect("resource panels").insert(
            panel.id.clone(),
            (Arc::downgrade(&panel), app.config().app.url.clone()),
        );
    }

    let mut middleware = MiddlewareGroup::new()
        .with(CurrentPanel(Arc::clone(&panel)))
        .with(panel.api_middleware.clone())
        .with(auth::require_api_user)
        .with(panel.middleware.clone());
    if let Some(accounts) = accounts {
        (accounts.protect_api)(&mut middleware, Arc::clone(&panel), Arc::clone(accounts));
    }
    app.routing().api(move |route| {
        // On a tenant panel, the API follows the same tenant route, domain and middleware as
        // pages, outside page routing and its continuation signing.
        let mount = |route: &mut Router, routes: &dyn Fn(&mut Router, &str)| {
            if panel.has_tenancy() {
                panel.tenant_routes.api_routes(route, &panel, routes);
            } else {
                routes(route, &format!("/{}", panel.id));
            }
        };
        if panel.open_api {
            route
                .middleware(json_api::document)
                .middleware(middleware.clone())
                .group(|route| {
                    mount(route, &|route, prefix| {
                        let panel = Arc::clone(&panel);
                        route.get(
                            &format!("{prefix}/openapi.json"),
                            move |request: Request| async move {
                                let context = Context::new(request, Arc::clone(&panel));
                                let mut document = open_api::document(
                                    &context,
                                    &panel.id,
                                    &panel.resources,
                                    panel.tenant_routes.domain(),
                                )
                                .await?;
                                if let Some(modify) = &panel.modify_open_api {
                                    document = (modify.0)(context.request(), document);
                                }
                                Ok::<_, laravel::Error>(Json(document))
                            },
                        );
                    });
                });
        }
        route
            .middleware(json_api::negotiate)
            .middleware(middleware)
            .group(|route| {
                mount(route, &|route, prefix| {
                    for resource in &panel.resources {
                        Arc::clone(&resource.definition).api_routes(route, prefix, &panel);
                    }
                });
            });
    });
}

#[derive(Clone)]
struct TenantRoute {
    path: String,
    methods_url: String,
    origin: String,
    viewer: String,
}

// Sign the served path (not a resolver's canonical slug) and the original query bytes.
// On POST, restore that exact URI before edit baselines, live updates or app callbacks see it.
#[cfg(feature = "database")]
fn continuation(
    request: &mut Request,
    panel: &str,
    viewer: impl Serialize,
    denied: u16,
) -> laravel::Result<String> {
    let query = request.uri().query();
    let (query, signature) = if request.method() == "POST" {
        let query = query.or_abort(denied)?;
        let (query, last) = query
            .rsplit_once('&')
            .map_or((None, query), |(query, last)| (Some(query), last));
        (
            query,
            Some(last.strip_prefix("_filament=").or_abort(denied)?),
        )
    } else {
        (query, None)
    };
    if form_urlencoded::parse(query.unwrap_or_default().as_bytes())
        .any(|(name, _)| name == "_filament")
    {
        return Err(laravel::abort(denied));
    }
    let mut url = request.path().to_owned();
    if let Some(query) = query {
        url.push('?');
        url.push_str(query);
    }
    let payload = serde_json::to_vec(&(panel, viewer, &url))?;
    let key = request.encrypter()?.key();
    if let Some(signature) = signature {
        if !hmac::verify(key, [payload], signature) {
            return Err(laravel::abort(denied));
        }
        let mut uri = request.uri().clone().into_parts();
        uri.path_and_query = Some(url.parse()?);
        request
            .extensions_mut()
            .insert(OriginalUri(uri.try_into()?));
    } else {
        url.push(if query.is_some() { '&' } else { '?' });
        url.push_str("_filament=");
        url.push_str(&hmac::sign(key, [payload]));
    }
    Ok(url)
}

impl Context {
    pub(crate) async fn for_page(
        request: Request,
        panel: Arc<Settings>,
        page: &Page,
    ) -> laravel::Result<Self> {
        let context = Self::page_context(request, panel, page);
        // A nested page needs an accessible parent before anything else about it.
        #[cfg(feature = "database")]
        if let Some(resource) = &page.resource {
            crate::resources::resolve_parent_page(
                &context,
                resource,
                page.slug().contains("{record}"),
            )
            .await?;
        }
        let (context, access) = page.bind(context).await?;
        access.authorize()?;
        Ok(context)
    }

    fn page_context(mut request: Request, panel: Arc<Settings>, page: &Page) -> Self {
        #[cfg(feature = "database")]
        if page.bind_record.is_some()
            || page
                .resource
                .as_ref()
                .is_some_and(|resource| resource.creating || !resource.ancestors.is_empty())
            || ((request.extension::<Participant>().is_some()
                || panel
                    .resources
                    .iter()
                    .any(|resource| resource.global_search.is_some())
                || panel
                    .pages
                    .iter()
                    .any(|page| matches!(page.route_kind, Some(Kind::View(_)))))
                && panel
                    .pages
                    .iter()
                    .any(|registered| std::ptr::eq(registered.as_ref(), page)))
        {
            origin::remember(&mut request, page);
        } else if panel.has_action_pages() {
            origin::remember_viewer(&mut request);
        }
        #[cfg(feature = "database")]
        request
            .extensions_mut()
            .insert(PageSlug(page.slug().to_owned()));
        if let Some(resource) = &page.resource {
            request.extensions_mut().insert(resource.clone());
        }
        Self::new(request, panel)
    }

    /// The resource slug of the current page, if any.
    #[must_use]
    pub fn resource_slug(&self) -> Option<&str> {
        self.request()
            .extension::<ResourcePage>()
            .map(|page| page.slug.as_str())
    }

    /// The registered resource page name, such as `index` or `history`.
    #[must_use]
    pub fn resource_page_name(&self) -> Option<&str> {
        self.request()
            .extension::<ResourcePage>()
            .map(|page| page.name.as_str())
    }

    pub(crate) fn tenant_viewer(&self) -> Option<&str> {
        self.request()
            .extension::<TenantRoute>()
            .map(|route| route.viewer.as_str())
    }

    pub(crate) async fn viewer_key(&self) -> laravel::Result<Option<String>> {
        // A domain or slug can change owners while a draft or subscription is open.
        if let Some(viewer) = self.tenant_viewer() {
            return Ok(Some(viewer.to_owned()));
        }
        laravel::container::resolve::<dyn Identify>()
            .await?
            .user_key(self.request())
            .await
    }
}

impl<User: Clone + Send + Sync + 'static, Tenant: Clone + Send + Sync + 'static> ServiceProvider
    for Panel<User, Tenant>
{
    /// Registers the panel's routes.
    #[expect(
        clippy::too_many_lines,
        reason = "registration wires every panel service in the order boot depends on"
    )]
    fn register(&self, app: &mut Registrar) {
        crate::register_translations(app);
        app.views().minijinja(|environment| {
            environment.add_function("filament_vite", crate::vite::render);
        });

        app.singleton(|_| async { Ok(PanelIds::default()) });
        #[cfg(feature = "agents")]
        app.singleton(|_| async { Ok(agent_tools::ToolPanels::default()) });
        #[cfg(feature = "database")]
        {
            app.singleton(|_| async { Ok(inspection::InspectedPanels::default()) });
            app.commands().add::<crate::inspection::InspectCommand>();
        }

        let accounts = self.accounts.as_ref().map(|accounts| {
            // Build once so boot validates the same schemas the routes serve.
            accounts.pages(&self.settings);
            if let Some(action) = accounts.profile_action(&self.settings) {
                self.settings.profile_action.get_or_init(|| action);
            }
            if accounts.login {
                self.settings
                    .actions
                    .get_or_init(|| accounts.actions(&self.settings));
            }
            Arc::new(accounts.clone())
        });
        let panel = Arc::new(self.settings.with_plugin_pages());
        if accounts
            .as_ref()
            .is_some_and(|accounts| accounts.verification.is_some())
        {
            app.singleton(|_| async { Ok(auth::VerificationPanels::<User>::default()) });
        }
        let inherits_web_middleware = panel.middleware_group.is_none();

        #[cfg(feature = "database")]
        if panel.open_api || !panel.resources.is_empty() {
            register_resources(app, Arc::clone(&panel), accounts.as_ref());
        }

        let register = move |route: &mut Router| {
            let mut middleware = panel
                .middleware_group
                .clone()
                .unwrap_or_default()
                .with(panel.middleware.clone());
            #[cfg(feature = "database")]
            middleware.prepend(CurrentPanel(Arc::clone(&panel)));
            let protected = accounts.is_some();
            if let Some(accounts) = &accounts {
                route.middleware(middleware.clone()).group(|route| {
                    (accounts.routes)(route, &panel, accounts, &mut middleware);
                });
            }

            let register_pages = |route: &mut Router, path: &str| {
                embedding::routes(route, path, &panel);
                panel.home(route, path);

                // Register only the first route for each slug. `problems()` reports collisions.
                let mut posts = BTreeSet::new();
                if let Some(accounts) = &accounts {
                    if accounts.login {
                        posts.insert("logout");
                    }
                    posts.extend(accounts.pages(&panel).iter().map(|page| page.slug()));
                }
                for page in &panel.pages {
                    if register_slug(&mut posts, page.slug()).is_err() {
                        continue;
                    }
                    let url = format!("{}/{}", path.trim_end_matches('/'), page.slug());
                    let post_page = Arc::clone(page);
                    let post_panel = Arc::clone(&panel);
                    route
                        .post(&url, move |request: Request| async move {
                            let context =
                                Context::for_page(request, post_panel, &post_page).await?;
                            let response = dispatch(&post_page, &context, Host::Page(None)).await?;
                            Ok::<_, laravel::Error>(response.unwrap_or_else(|| {
                                Redirect::to(
                                    context.panel.url_with_query(&post_page, context.request()),
                                )
                                .into_response()
                            }))
                        })
                        .middleware(method_middleware(page, &panel));

                    let panel = Arc::clone(&panel);
                    let page = Arc::clone(page);

                    route.get(&url, move |request: Request| async move {
                        #[cfg(feature = "database")]
                        let (request, download) = Download::prepare(request)?;
                        let url = panel.url_with_query(&page, &request);
                        let context = Context::for_page(request, Arc::clone(&panel), &page).await?;
                        #[cfg(feature = "database")]
                        if let Some(download) = download {
                            return download.serve(&context, &page).await;
                        }
                        let props = page.props(url, &context).await?;
                        panel
                            .render_page(&context, props, Some(&page), protected)
                            .await
                    });
                }
            };

            #[cfg(feature = "database")]
            if panel.has_tenancy() {
                panel
                    .tenant_routes
                    .routes(route, &panel, middleware, register_pages);
                return;
            }
            route
                .middleware(middleware)
                .group(|route| register_pages(route, &panel.path));
        };

        if inherits_web_middleware {
            app.routing().web(register);
        } else {
            app.routing().routes(register);
        }
    }

    /// Stops the app from starting when another panel has the same ID, or a page, form, or field
    /// can't work as configured, such as a select that searches the server without
    /// `get_option_labels_using()`, so the mistake shows at startup instead of on a request.
    fn boot(&self, app: &Container) -> impl Future<Output = laravel::Result<()>> + Send {
        let panel = self.settings.with_plugin_pages();
        let accounts = self.accounts.clone();

        async move {
            let ids = app.resolve::<PanelIds>().await?;
            if ids
                .0
                .lock()
                .expect("panel IDs lock")
                .insert(
                    panel.id.clone(),
                    PanelTypes {
                        user: TypeId::of::<User>(),
                        tenant: panel.has_tenancy().then(TypeId::of::<Tenant>),
                    },
                )
                .is_some()
            {
                return Err(laravel::Error::msg(format!(
                    "panel \"{}\": another panel has the same ID",
                    panel.id
                )));
            }

            #[cfg(feature = "database")]
            app.resolve::<inspection::InspectedPanels>().await?.insert(
                inspection::InspectedPanel::new(Arc::new(panel.clone()), accounts.clone()),
            );
            #[cfg(feature = "agents")]
            if !panel.resources.is_empty() {
                app.resolve::<agent_tools::ToolPanels>()
                    .await?
                    .insert(Arc::new(panel.clone()), accounts.clone().map(Arc::new))?;
            }
            #[cfg(feature = "database")]
            if let Ok(realtime) = app.resolve::<Realtime>().await {
                for resource in &panel.resources {
                    (resource.register_list)(&realtime, &panel, &resource.slug);
                }
            }
            let problems = panel
                .problems(&app.config().filesystems, accounts.as_ref())
                .await?;
            if let Some(accounts) = accounts.filter(|accounts| accounts.verification.is_some()) {
                app.resolve::<auth::VerificationPanels<User>>()
                    .await?
                    .insert(panel, accounts);
            }

            if problems.is_empty() {
                Ok(())
            } else {
                Err(laravel::Error::msg(problems.join("\n")))
            }
        }
    }
}

/// Registered panel IDs and their user and tenant types.
#[derive(Default)]
pub(crate) struct PanelIds(pub(crate) Mutex<BTreeMap<String, PanelTypes>>);

#[derive(PartialEq, Eq)]
pub(crate) struct PanelTypes {
    pub(crate) user: TypeId,
    pub(crate) tenant: Option<TypeId>,
}

fn register_slug<'a>(slugs: &mut BTreeSet<&'a str>, slug: &'a str) -> Result<(), String> {
    if !slugs.insert(slug) {
        return Err("another page in the panel has the same slug".to_owned());
    }
    // Laravel gives static routes priority. Two templates must not match the same path unless one
    // is at least as specific at every segment where they differ, such as a nested create page
    // beside a record page. Neither wins when each has a literal where the other has a parameter.
    if slug.contains('{')
        && let Some(other) = slugs.iter().copied().find(|other| {
            *other != slug
                && other.contains('{')
                && other.split('/').count() == slug.split('/').count()
                && overlaps(other, slug)
        })
    {
        return Err(format!("dynamic route overlaps page \"{other}\""));
    }
    Ok(())
}

/// Whether two templates with the same number of segments match a path without one being at
/// least as specific at every segment where they differ and more specific at one.
fn overlaps(left: &str, right: &str) -> bool {
    let (mut left_wins, mut right_wins) = (false, false);
    for (left, right) in left.split('/').zip(right.split('/')) {
        match (left.starts_with('{'), right.starts_with('{')) {
            // Different literals never match the same path.
            (false, false) if left != right => return false,
            (true, false) => right_wins = true,
            (false, true) => left_wins = true,
            _ => {}
        }
    }
    left_wins == right_wins
}

/// `path` with a leading `/` and without a trailing one, or `/` when it's empty.
fn normalize_path(path: &str) -> String {
    format!("/{}", path.trim_matches('/'))
}

enum Host<'a> {
    Page(Option<&'a str>),
    Embedded,
}

fn form_header(request: &Request) -> laravel::Result<Option<Cow<'_, str>>> {
    let mut headers = request.headers().get_all("x-filament-form").iter();
    let Some(header) = headers.next() else {
        return Ok(None);
    };
    if headers.next().is_some() {
        return Err(laravel::abort(404));
    }
    let key = header.to_str().ok().or_abort(404)?;
    let key = percent_decode_str(key).decode_utf8().ok().or_abort(404)?;
    if key.is_empty() || key.len() > MAX_ADDRESS_BYTES {
        return Err(laravel::abort(404));
    }
    Ok(Some(key))
}

/// Returns `None` for a successful direct submission so the route can choose its redirect.
#[cfg_attr(
    feature = "database",
    expect(
        clippy::too_many_lines,
        reason = "one match routes every panel-level component before the page's own"
    )
)]
async fn dispatch(
    page: &Page,
    context: &Context,
    host: Host<'_>,
) -> laravel::Result<Option<Response>> {
    let request = context.request();
    let (dispatch, default_form) = match host {
        Host::Page(form) => (Dispatch::Page, form),
        Host::Embedded => {
            if request.headers().contains_key("x-filament-form")
                || request.headers().contains_key("x-filament-upload")
            {
                return Err(laravel::abort(403));
            }
            (Dispatch::Embedded, None)
        }
    };
    if let Some(upload) = request.extension::<Arc<PendingUpload>>() {
        return upload.handle().await.map(Some);
    }
    let form = form_header(request)?;

    let input = request.parse()?;
    limit_body(&input)?;
    if request.content().is_none() {
        limit_multipart_text(&input)?;
    } else if let Some(content) = request
        .content()
        .filter(|body| body.len() > MAX_METHOD_BODY)
    {
        let size = if form.is_none() && default_form.is_none() && is_json(request) {
            size_without_edit_tokens(content.len(), &input)
        } else {
            content.len()
        };
        if size > MAX_METHOD_BODY {
            return Err(laravel::abort_with(
                413,
                crate::localization::get(TOO_LARGE),
            ));
        }
    }
    let fallback = default_form.filter(|_| {
        !input.contains_key("component") || !input.contains_key("method") || !is_json(request)
    });
    if let Some(key) = form.as_deref().or(fallback) {
        // Boxed, like `call()` below, so every route that awaits `dispatch()` stays within the
        // future size limit.
        return match Box::pin(page.submit_once(context, key, &input)).await {
            Ok(()) => Ok(None),
            Err(error) => {
                validation_redirect(request, error).map(|redirect| Some(redirect.into_response()))
            }
        };
    }

    require_method_request(request)?;

    // Laravel accepts numeric-keyed objects as vectors. The wire format requires a JSON list.
    if input.get("loadedSchemas").is_some_and(Value::is_object) {
        return Err(InvalidInput::new()
            .with(
                "loadedSchemas",
                crate::localization::get("filament-panels::requests.errors.loaded_schemas"),
            )
            .into());
    }
    let input: MethodRequest = request.parse()?;
    input.require()?;
    match (input.component.as_str(), dispatch) {
        (broadcast::COMPONENT, Dispatch::Page) if !page.is_simple => {
            return broadcast::respond(context, input).await.map(Some);
        }
        (broadcast::COMPONENT, _) => return Err(laravel::abort(404)),
        #[cfg(feature = "database")]
        ("filament:globalSearch", Dispatch::Page) => {
            return Box::pin(global_search::respond(context, page, input))
                .await
                .map(Some);
        }
        #[cfg(feature = "database")]
        ("filament:globalSearch", _) => return Err(laravel::abort(404)),
        #[cfg(feature = "database")]
        (realtime_navigation::COMPONENT, Dispatch::Page) => {
            return realtime_navigation::respond(context, page, input)
                .await
                .map(Some);
        }
        #[cfg(feature = "database")]
        (realtime_navigation::COMPONENT, _) => return Err(laravel::abort(404)),
        #[cfg(feature = "agents")]
        ("filament:agent", Dispatch::Page) => {
            return Box::pin(Conversations::respond(context, page, input))
                .await
                .map(Some);
        }
        #[cfg(feature = "agents")]
        ("filament:agent", _) => return Err(laravel::abort(403)),
        #[cfg(feature = "database")]
        (database_notifications::COMPONENT, Dispatch::Page) => {
            return Mailbox::respond(context, input).await.map(Some);
        }
        #[cfg(feature = "database")]
        (database_notifications::COMPONENT, _) => return Err(laravel::abort(404)),
        _ => {}
    }
    let mut response = Box::pin(page.call(context, input, dispatch))
        .await?
        .or_abort(404)?;
    if let Some(messages) = crate::notifications::pull(request) {
        response["notifications"] = Value::Array(messages);
    }
    Ok(Some(Json(response).into_response()))
}

fn size_without_edit_tokens(mut size: usize, mut target: &Map<String, Value>) -> usize {
    loop {
        if let Some(Value::String(baseline)) = target.get("editBaseline") {
            size = size.saturating_sub(baseline.len());
            if let Some(Value::Object(choices)) = target.get("resolutions") {
                for choice in choices.values() {
                    if let Some(token) = choice["token"].as_str() {
                        size = size.saturating_sub(token.len());
                    }
                }
            }
        }
        if !matches!(
            target.get("method").and_then(Value::as_str),
            Some("surface" | "readSurface" | "applySurface")
        ) {
            return size;
        }
        let Some(nested) = target
            .get("arguments")
            .and_then(|arguments| arguments["request"].as_object())
        else {
            return size;
        };
        target = nested;
    }
}

/// Laravel's default validation redirect would flash sensitive fields as old input.
fn validation_redirect(request: &Request, error: laravel::Error) -> laravel::Result<Redirect> {
    if !request.expects_json()
        && matches!(error.status().as_u16(), 422 | 429)
        && let Some(invalid) = error.downcast_ref::<InvalidInput>()
    {
        return Ok(Redirect::back().with_errors(invalid));
    }
    Err(error)
}

fn method_middleware(page: &Arc<Page>, panel: &Arc<Settings>) -> MiddlewareGroup {
    let throttle = UploadThrottle {
        page: Arc::clone(page),
        panel: Arc::clone(panel),
    };
    let upload_limit = page
        .upload_limit()
        .saturating_add(FORM_OVERHEAD)
        .saturating_add(MAX_METHOD_BODY);
    MiddlewareGroup::new()
        .with(LimitBody::bytes(2 * MAX_METHOD_BODY))
        .with(LimitUploads::bytes(upload_limit))
        .with(throttle)
}

// Multipart files stream to disk. Only text fields share the in-memory budget.
pub(crate) fn limit_multipart_text(input: &Map<String, Value>) -> laravel::Result<()> {
    let mut remaining = MAX_METHOD_BODY;
    let mut pending: Vec<_> = input.values().collect();
    while let Some(value) = pending.pop() {
        match value {
            Value::String(text) => remaining = remaining.checked_sub(text.len()).or_abort(413)?,
            Value::Array(items) => pending.extend(items),
            Value::Object(fields) => pending.extend(fields.values()),
            _ => {}
        }
    }
    Ok(())
}

pub(crate) fn is_json(request: &Request) -> bool {
    let media_type = request
        .header("content-type")
        .and_then(|value| value.split(';').next())
        .unwrap_or_default()
        .trim()
        .to_ascii_lowercase();

    media_type == "application/json" || media_type.ends_with("+json")
}

/// Method calls use JSON outside the Inertia protocol.
fn require_method_request(request: &Request) -> laravel::Result<()> {
    if !is_json(request) {
        return Err(laravel::abort_with(
            415,
            crate::localization::get("filament-panels::requests.errors.json_required"),
        ));
    }
    if request.header("x-inertia").is_some() {
        return Err(laravel::abort_with(
            400,
            crate::localization::get("filament-panels::requests.errors.inertia_method"),
        ));
    }
    Ok(())
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
#[expect(
    clippy::struct_excessive_bools,
    reason = "each flag is an independent wire setting the browser reads"
)]
struct PanelProps {
    id: String,
    path: String,
    brand_name: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    notifications: Option<crate::notifications::Settings>,
    #[serde(skip_serializing_if = "Option::is_none")]
    broadcast_notifications: Option<Subscription>,
    #[cfg(feature = "database")]
    #[serde(skip_serializing_if = "Option::is_none")]
    database_notifications: Option<Value>,
    #[cfg(feature = "database")]
    #[serde(skip_serializing_if = "Option::is_none")]
    global_search: Option<Value>,
    #[cfg(feature = "agents")]
    #[serde(skip_serializing_if = "Option::is_none")]
    agent: Option<Value>,
    #[cfg(feature = "database")]
    #[serde(skip_serializing_if = "Vec::is_empty")]
    realtime_navigation_badges: Vec<Subscription>,
    navigation: Vec<GroupProps>,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    top_navigation: bool,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    sidebar_collapsible_on_desktop: bool,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    sidebar_fully_collapsible_on_desktop: bool,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    unsaved_changes_alerts: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    actions: Option<Vec<Node>>,
    #[cfg(feature = "database")]
    #[serde(skip_serializing_if = "Option::is_none")]
    tenant_menu: Option<tenancy::MenuProps>,
}

/// What the root view loads on a panel page, in place of the app's CSS and page file.
#[derive(Serialize)]
struct ViewData {
    theme: String,
    page: &'static str,
}

/// Fails with a `413` when `body`, a method request's, holds more values than the app's
/// `server.max_input_vars`, counting each member of an object and each item of a list, its own
/// members too, or with a `400` when it nests more than [`MAX_METHOD_DEPTH`] levels deep.
pub(crate) fn limit_body(body: &Map<String, Value>) -> laravel::Result<()> {
    let max = laravel::config().server.max_input_vars;
    let mut count = 0;
    // Each value with the level it's at: the body's members are at the first.
    let mut pending: Vec<(&Value, usize)> = body.values().map(|value| (value, 1)).collect();

    while let Some((value, depth)) = pending.pop() {
        count += 1;

        if count > max {
            return Err(laravel::abort_with(
                413,
                crate::localization::get(TOO_LARGE),
            ));
        }

        let inner = match value {
            Value::Array(list) => list.iter().collect(),
            Value::Object(values) => values.values().collect(),
            _ => Vec::new(),
        };

        // A list or an object opens a level of its own.
        if (value.is_array() || value.is_object()) && depth + 1 > MAX_METHOD_DEPTH {
            return Err(laravel::abort_with(
                400,
                crate::localization::replace(
                    "filament-panels::requests.errors.depth",
                    &[("max", MAX_METHOD_DEPTH.to_string())],
                ),
            ));
        }

        pending.extend(inner.into_iter().map(|value| (value, depth + 1)));
    }

    Ok(())
}

/// The body of a request that calls a component's method, such as a select's search.
#[laravel::input]
pub(crate) struct MethodRequest {
    /// The component's absolute key, such as `settings.city`.
    pub(crate) component: String,
    /// The absolute key of the form containing the component, if specified.
    pub(crate) form: Option<String>,
    pub(crate) table: Option<Map<String, Value>>,
    pub(crate) method: String,
    pub(crate) arguments: Option<Map<String, Value>>,
    /// The values of the form around the component, as the browser has them.
    pub(crate) state: Option<Map<String, Value>>,
    #[serde(rename = "loadedSchemas")]
    pub(crate) loaded_schemas: Option<Vec<String>>,
    #[serde(rename = "editBaseline")]
    pub(crate) edit_baseline: Option<Value>,
    pub(crate) resolutions: Option<Value>,
    /// For a form's `afterStateUpdated` and `submit`, the state paths of the fields the user
    /// changed since the browser's last request, in the order of their last change, whose hooks
    /// run. Other methods ignore it.
    pub(crate) updated: Option<Vec<String>>,
    /// The value each field in `updated` had when the server last saw it.
    pub(crate) old: Option<Map<String, Value>>,
}

impl MethodRequest {
    /// A request that runs the action at `component` without any browser input.
    pub(crate) fn action_without_input(component: String) -> Self {
        Self {
            component,
            form: None,
            table: None,
            method: "action".to_owned(),
            arguments: None,
            state: None,
            loaded_schemas: None,
            edit_baseline: None,
            resolutions: None,
            updated: None,
            old: None,
        }
    }

    /// Checks addresses and loaded schema limits for both page and surface requests.
    pub(crate) fn require(&self) -> laravel::Result<()> {
        let mut invalid = InvalidInput::new();
        let too_long = |name: &str| {
            lang::replace(
                &lang::translate("The :attribute field must not be greater than :max bytes."),
                &[
                    ("attribute", lang::translate(name).into_owned()),
                    ("max", MAX_ADDRESS_BYTES.to_string()),
                ],
            )
        };

        for (name, value) in [("component", &self.component), ("method", &self.method)] {
            if value.is_empty() {
                invalid = invalid.with(
                    name,
                    lang::replace(
                        &lang::translate("The :attribute field is required."),
                        &[("attribute", lang::translate(name).into_owned())],
                    ),
                );
            } else if value.len() > MAX_ADDRESS_BYTES {
                invalid = invalid.with(name, too_long(name));
            }
        }

        if let Some(keys) = &self.loaded_schemas {
            if keys.len() > MAX_LOADED_SCHEMAS {
                invalid = invalid.with(
                    "loadedSchemas",
                    lang::replace(
                        &lang::translate(
                            "The :attribute field must not have more than :max items.",
                        ),
                        &[
                            ("attribute", lang::translate("loadedSchemas").into_owned()),
                            ("max", MAX_LOADED_SCHEMAS.to_string()),
                        ],
                    ),
                );
            } else if let Some(index) = keys.iter().position(|key| key.len() > MAX_ADDRESS_BYTES) {
                let name = format!("loadedSchemas.{index}");
                invalid = invalid.with(&name, too_long(&name));
            }
        }

        if invalid.is_empty() {
            Ok(())
        } else {
            Err(invalid.into())
        }
    }
}
