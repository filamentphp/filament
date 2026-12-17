pub mod auth;
#[cfg(feature = "database")]
mod json_api;

#[cfg(feature = "database")]
use std::any::Any;
use std::collections::BTreeSet;
#[cfg(feature = "database")]
use std::fmt;
use std::sync::{Arc, Mutex, OnceLock};

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::config::filesystems::Filesystems;
use laravel::container::{Container, Registrar};
use laravel::foundation::ServiceProvider;
use laravel::http::middleware::{LimitBody, LimitUploads};
use laravel::http::{
    IntoMiddleware, IntoResponse, Json, MiddlewareGroup, Redirect, Request, Response,
};
use laravel::inertia::{self, props};
#[cfg(feature = "database")]
use laravel::model::Model;
use laravel::routing::Router;
use laravel::validation::InvalidInput;
use percent_encoding::percent_decode_str;
use serde::Serialize;
use serde_json::{Map, Value};

use self::auth::{Accounts, PanelAccess};
use crate::actions::{Action, Actions, RegisteredAction};
use crate::navigation::NavigationGroup;
use crate::page::{Page, PageProps, filled};
#[cfg(feature = "database")]
use crate::resources::{RegisteredResource, Resource, open_api, valid_segment};
use crate::schemas::Node;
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

/// The longest `component` or `method`, in bytes, that a request that calls a component's
/// method may name.
pub(crate) const MAX_ADDRESS_BYTES: usize = 1024;

/// What a request over one of the limits of a method request gets, with a `413`, as Laravel's
/// own body limit answers.
const TOO_LARGE: &str = "The POST data is too large.";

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
pub struct Panel<User = Public> {
    pub(crate) settings: Settings,
    accounts: Option<Accounts<User>>,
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
                #[cfg(feature = "database")]
                resources: Vec::new(),
                navigation_groups: Vec::new(),
                actions: OnceLock::new(),
                shared_actions: Actions::default(),
            },
            accounts: None,
        }
    }

    /// Adds a login page and POST logout route using the application's session guard.
    /// Set `can_access_panel()` explicitly to choose which users may enter.
    #[must_use]
    pub fn login<User: Authenticatable>(self) -> Panel<User> {
        Panel {
            settings: self.settings,
            accounts: Some(Accounts::new(true)),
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
        }
        .can_access_panel(condition)
    }
}

impl<User> Panel<User> {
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
    /// [`Page::navigation_sort`], and the panel's own path redirects to the first navigation
    /// item.
    #[must_use]
    pub fn pages(mut self, pages: impl IntoIterator<Item = Page>) -> Self {
        self.settings.pages = pages.into_iter().map(Arc::new).collect();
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

    /// Adds resources and any API routes they enable without adding pages.
    ///
    /// # Panics
    ///
    /// Panics for duplicate slugs, invalid API route segments, unknown or duplicate API lists,
    /// or attribute schemas for columns from another model.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn resources(
        mut self,
        resources: impl IntoIterator<Item = impl Into<RegisteredResource>>,
    ) -> Self {
        self.settings
            .resources
            .extend(resources.into_iter().map(Into::into));
        let mut slugs = BTreeSet::new();
        for resource in &self.settings.resources {
            resource.definition.validate_api(&self.settings.id);
            assert!(
                slugs.insert(&resource.slug),
                "duplicate resource slug [{}] in panel [{}]",
                resource.slug,
                self.settings.id
            );
        }
        self
    }

    /// Looks up a resource by slug for the given model and access type.
    ///
    /// # Errors
    ///
    /// Returns an error if the slug isn't registered or either type differs.
    #[cfg(feature = "database")]
    pub fn resource<M: Model, A: 'static>(&self, slug: &str) -> laravel::Result<&Resource<M, A>> {
        self.settings.resource(slug)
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
}

#[derive(Clone, Debug)]
pub(crate) struct Settings {
    pub(crate) id: String,
    pub(crate) path: String,
    brand_name: Option<String>,
    vite_theme: Option<String>,
    middleware_group: Option<MiddlewareGroup>,
    middleware: MiddlewareGroup,
    #[cfg(feature = "database")]
    api_middleware: MiddlewareGroup,
    #[cfg(feature = "database")]
    open_api: bool,
    #[cfg(feature = "database")]
    modify_open_api: Option<ModifyOpenApi>,
    pages: Vec<Arc<Page>>,
    #[cfg(feature = "database")]
    resources: Vec<RegisteredResource>,
    navigation_groups: Vec<NavigationGroup>,
    actions: OnceLock<Schema>,
    pub(crate) shared_actions: Actions,
}

impl Settings {
    #[cfg(feature = "database")]
    pub(crate) fn resource<M: Model, A: 'static>(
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

    fn url(&self, page: &Page) -> String {
        self.route(page.slug())
    }

    fn url_with_query(&self, page: &Page, request: &Request) -> String {
        let mut url = self.url(page);
        if let Some(query) = request.uri().query() {
            url.push('?');
            url.push_str(query);
        }
        url
    }

    fn route(&self, slug: &str) -> String {
        format!("{}/{slug}", self.path.trim_end_matches('/'))
    }

    /// The pages in the panel's navigation, by group: ungrouped pages first, then the groups
    /// that [`Panel::navigation_groups`] registers, in its order, then the others in the order
    /// of their first page. Pages without a sort count as `-1`, and a stable sort keeps pages
    /// that sort the same in their registration order.
    fn navigation(&self) -> Vec<Navigation<'_>> {
        let mut pages: Vec<&Arc<Page>> = self
            .pages
            .iter()
            .filter(|page| page.registers_navigation())
            .collect();
        pages.sort_by_key(|page| page.navigation_sort_value());

        let mut groups: Vec<Navigation<'_>> = Vec::new();
        for page in pages {
            let label = page.navigation_group_label();
            if let Some(group) = groups.iter_mut().find(|group| group.label == label) {
                group.pages.push(page);
                continue;
            }

            // A group matches the first registered group with its label.
            let registered = label.and_then(|label| {
                self.navigation_groups
                    .iter()
                    .position(|group| group.label() == label)
            });
            groups.push(Navigation {
                label,
                icon: registered.and_then(|index| self.navigation_groups[index].icon_name()),
                position: match (label, registered) {
                    (None, _) => -1,
                    (Some(_), Some(index)) => index_position(index),
                    (Some(_), None) => index_position(self.navigation_groups.len()),
                },
                pages: vec![page],
            });
        }
        // Stable, so groups in the same position keep the order of their first page.
        groups.sort_by_key(|group| group.position);
        groups
    }

    fn navigation_props(&self, current: &Page) -> Vec<NavigationGroupProps> {
        self.navigation()
            .into_iter()
            .map(|group| NavigationGroupProps {
                label: group.label.map(str::to_owned),
                icon: group.icon.map(str::to_owned),
                items: group
                    .pages
                    .into_iter()
                    .map(|page| {
                        let active = page.slug() == current.slug();

                        NavigationItem {
                            label: page.navigation_label_text(),
                            url: self.url(page),
                            icon: page.navigation_icon_name(active).map(str::to_owned),
                            active,
                        }
                    })
                    .collect(),
            })
            .collect()
    }

    fn brand_name(&self) -> String {
        self.brand_name
            .clone()
            .unwrap_or_else(|| laravel::config().app.name.clone())
    }

    async fn render_page(
        &self,
        context: &Context,
        page: PageProps,
        current: Option<&Page>,
        protected: bool,
    ) -> laravel::Result<Response> {
        let actions = if protected && let Some(schema) = self.actions.get() {
            let tree = tree::root(schema, context).await?;
            Some(
                tree.render_all(&tree.roots, context, context.state())
                    .await?,
            )
        } else {
            None
        };
        let panel = PanelProps {
            id: self.id.clone(),
            path: self.path.clone(),
            brand_name: self.brand_name(),
            navigation: current.map_or_else(Vec::new, |page| self.navigation_props(page)),
            actions,
        };
        let mut response = inertia::render("filament/Page", props! { panel, page })
            .with_view_data("filament", self.view_data());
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
    async fn problems<User>(
        &self,
        filesystems: &Filesystems,
        accounts: Option<&Accounts<User>>,
    ) -> laravel::Result<Vec<String>> {
        let panel = format!("panel \"{}\"", self.id);
        let mut problems = Vec::new();
        let mut slugs = BTreeSet::new();
        if accounts.is_some_and(|accounts| accounts.login) {
            slugs.insert("logout");
        }
        if let Some(actions) = self.actions.get() {
            let tree = tree::resolve(actions, &[], &[], Mode::Static).await?;
            for problem in Page::tree_problems(&tree, None).await? {
                problems.push(format!("{panel}, logout_action(){problem}"));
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
        if accounts.is_some_and(|accounts| accounts.revealable_passwords.is_expression()) {
            problems.push(format!(
                "{panel}: revealable_passwords() takes a fixed value or a closure, not an expression"
            ));
        }

        let account_pages = accounts
            .into_iter()
            .flat_map(|accounts| accounts.pages(self));
        for page in account_pages.chain(&self.pages) {
            let location = format!("{panel}, page \"{}\"", page.slug());

            if !slugs.insert(page.slug()) {
                problems.push(format!(
                    "{location}: another page in the panel has the same slug"
                ));
            }

            for problem in page.problems(filesystems).await? {
                problems.push(format!("{location}{problem}"));
            }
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
fn register_api_routes<User>(
    app: &mut Registrar,
    panel: Arc<Settings>,
    accounts: Option<&Arc<Accounts<User>>>,
) {
    let mut middleware = MiddlewareGroup::new()
        .with(panel.api_middleware.clone())
        .with(auth::require_api_user)
        .with(panel.middleware.clone());
    if let Some(accounts) = accounts {
        (accounts.protect_api)(&mut middleware, Arc::clone(&panel), Arc::clone(accounts));
    }
    app.routing().api(move |route| {
        if panel.open_api {
            let path = format!("/{}/openapi.json", panel.id);
            let panel = Arc::clone(&panel);
            route
                .get(&path, move |request: Request| async move {
                    let mut document =
                        open_api::document(&request, &panel.id, &panel.resources).await?;
                    if let Some(modify) = &panel.modify_open_api {
                        document = (modify.0)(&request, document);
                    }
                    Ok::<_, laravel::Error>(Json(document))
                })
                .middleware(json_api::document)
                .middleware(middleware.clone());
        }
        route
            .middleware(json_api::negotiate)
            .middleware(middleware)
            .group(|route| {
                for resource in &panel.resources {
                    Arc::clone(&resource.definition).api_routes(route, &panel.id);
                }
            });
    });
}

impl<User: Clone + Send + Sync + 'static> ServiceProvider for Panel<User> {
    /// Registers the panel's routes.
    fn register(&self, app: &mut Registrar) {
        app.views().minijinja(|environment| {
            environment.add_function("filament_vite", crate::vite::render);
        });

        app.singleton(|_| async { Ok(PanelIds::default()) });

        let accounts = self.accounts.as_ref().map(|accounts| {
            // Build once so boot validates the same schemas the routes serve.
            accounts.pages(&self.settings);
            if accounts.login {
                self.settings
                    .actions
                    .get_or_init(|| accounts.actions(&self.settings));
            }
            Arc::new(accounts.clone())
        });
        let panel = Arc::new(self.settings.clone());
        if accounts
            .as_ref()
            .is_some_and(|accounts| accounts.verification.is_some())
        {
            app.singleton(|_| async { Ok(auth::VerificationPanels::<User>::default()) });
        }
        let inherits_web_middleware = panel.middleware_group.is_none();

        #[cfg(feature = "database")]
        if panel.open_api || !panel.resources.is_empty() {
            register_api_routes(app, Arc::clone(&panel), accounts.as_ref());
        }

        let register = move |route: &mut Router| {
            let mut middleware = panel
                .middleware_group
                .clone()
                .unwrap_or_default()
                .with(panel.middleware.clone());
            let protected = accounts.is_some();
            if let Some(accounts) = &accounts {
                route.middleware(middleware.clone()).group(|route| {
                    (accounts.routes)(route, &panel, accounts, &mut middleware);
                });
            }

            route.middleware(middleware).group(|route| {
                // The panel's path goes to the first navigation item, or the first page when
                // every page is left out of the navigation.
                let first = panel
                    .navigation()
                    .first()
                    .and_then(|group| group.pages.first().copied())
                    .or(panel.pages.first());
                if let Some(first) = first {
                    let url = panel.url(first);

                    route.get(&panel.path, move || {
                        let url = url.clone();

                        async move { Redirect::to(url) }
                    });
                }

                // Register only the first route for each slug. `problems()` reports collisions.
                let mut posts = BTreeSet::new();
                if let Some(accounts) = accounts.as_ref().filter(|accounts| accounts.login) {
                    posts.insert("logout");
                    posts.extend(accounts.pages(&panel).iter().map(|page| page.slug()));
                }
                for page in &panel.pages {
                    if !posts.insert(page.slug()) {
                        continue;
                    }
                    let url = panel.url(page);
                    let post_page = Arc::clone(page);
                    let post_panel = Arc::clone(&panel);
                    route
                        .post(&url, move |request: Request| async move {
                            let context = Context::new(request, post_panel);
                            let response = dispatch(&post_page, &context, None).await?;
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
                        let url = panel.url_with_query(&page, &request);
                        let context = Context::new(request, Arc::clone(&panel));
                        let props = page.props(url, &context).await?;
                        panel
                            .render_page(&context, props, Some(&page), protected)
                            .await
                    });
                }
            });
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
        let panel = self.settings.clone();
        let accounts = self.accounts.clone();

        async move {
            let ids = app.resolve::<PanelIds>().await?;
            if !ids
                .0
                .lock()
                .expect("panel IDs lock")
                .insert(panel.id.clone())
            {
                return Err(laravel::Error::msg(format!(
                    "panel \"{}\": another panel has the same ID",
                    panel.id
                )));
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

/// A group of pages in a panel's navigation, before it's rendered.
struct Navigation<'a> {
    label: Option<&'a str>,
    icon: Option<&'a str>,
    /// Where the group sorts: `-1` without a label, then its index among the registered
    /// groups, then after every registered group.
    position: i64,
    pages: Vec<&'a Arc<Page>>,
}

/// `index` as a group's position.
fn index_position(index: usize) -> i64 {
    i64::try_from(index).unwrap_or(i64::MAX)
}

/// The IDs of the app's panels that have booted.
#[derive(Default)]
struct PanelIds(Mutex<BTreeSet<String>>);

/// `path` with a leading `/` and without a trailing one, or `/` when it's empty.
fn normalize_path(path: &str) -> String {
    format!("/{}", path.trim_matches('/'))
}

/// Returns `None` for a successful direct submission so the route can choose its redirect.
async fn dispatch(
    page: &Page,
    context: &Context,
    default_form: Option<&str>,
) -> laravel::Result<Option<Response>> {
    let request = context.request();
    if let Some(upload) = request.extension::<Arc<PendingUpload>>() {
        return upload.handle().await.map(Some);
    }
    let mut headers = request.headers().get_all("x-filament-form").iter();
    let form = if let Some(header) = headers.next() {
        if headers.next().is_some() {
            return Err(laravel::abort(404));
        }
        let key = header.to_str().ok().or_abort(404)?;
        let key = percent_decode_str(key).decode_utf8().ok().or_abort(404)?;
        if key.is_empty() || key.len() > MAX_ADDRESS_BYTES {
            return Err(laravel::abort(404));
        }
        Some(key)
    } else {
        None
    };

    let input = request.parse()?;
    limit_body(&input)?;
    if request.content().is_none() {
        limit_multipart_text(&input)?;
    } else if let Some(content) = request
        .content()
        .filter(|body| body.len() > MAX_METHOD_BODY)
    {
        let mut size = content.len();
        if form.is_none() && default_form.is_none() && is_json(request) {
            let mut target = &input;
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
                    break;
                }
                let Some(nested) = target
                    .get("arguments")
                    .and_then(|arguments| arguments["request"].as_object())
                else {
                    break;
                };
                target = nested;
            }
        }
        if size > MAX_METHOD_BODY {
            return Err(laravel::abort_with(413, TOO_LARGE));
        }
    }
    let fallback = default_form.filter(|_| {
        !input.contains_key("component") || !input.contains_key("method") || !is_json(request)
    });
    if let Some(key) = form.as_deref().or(fallback) {
        return match page.submit_once(context, key, &input).await {
            Ok(()) => Ok(None),
            Err(error) => {
                validation_redirect(request, error).map(|redirect| Some(redirect.into_response()))
            }
        };
    }

    require_json(request)?;
    if request.header("x-inertia").is_some() {
        return Err(laravel::abort_with(
            400,
            "Component methods must be called with JSON, not an Inertia visit.",
        ));
    }

    let input: MethodRequest = request.parse()?;
    input.require()?;
    let response = page.call(context, input).await?.or_abort(404)?;
    Ok(Some(Json(response).into_response()))
}

/// Laravel's default validation redirect would flash sensitive fields as old input.
fn validation_redirect(request: &Request, error: laravel::Error) -> laravel::Result<Redirect> {
    if !request.expects_json()
        && error.status() == 422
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

fn is_json(request: &Request) -> bool {
    let media_type = request
        .header("content-type")
        .and_then(|value| value.split(';').next())
        .unwrap_or_default()
        .trim()
        .to_ascii_lowercase();

    media_type == "application/json" || media_type.ends_with("+json")
}

/// Fails with a `415` unless the request's body is JSON.
fn require_json(request: &Request) -> laravel::Result<()> {
    if is_json(request) {
        Ok(())
    } else {
        Err(laravel::abort_with(415, "The request body must be JSON."))
    }
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct PanelProps {
    id: String,
    path: String,
    brand_name: String,
    navigation: Vec<NavigationGroupProps>,
    #[serde(skip_serializing_if = "Option::is_none")]
    actions: Option<Vec<Node>>,
}

#[derive(Serialize)]
struct NavigationGroupProps {
    #[serde(skip_serializing_if = "Option::is_none")]
    label: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon: Option<String>,
    items: Vec<NavigationItem>,
}

#[derive(Serialize)]
struct NavigationItem {
    label: String,
    url: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    icon: Option<String>,
    active: bool,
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
            return Err(laravel::abort_with(413, TOO_LARGE));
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
                format!("The request body is nested more than {MAX_METHOD_DEPTH} levels deep."),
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
    pub(crate) method: String,
    pub(crate) arguments: Option<Map<String, Value>>,
    /// The values of the form around the component, as the browser has them.
    pub(crate) state: Option<Map<String, Value>>,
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
    /// Fails with a `422` when the component or the method is empty, or longer than
    /// [`MAX_ADDRESS_BYTES`].
    pub(crate) fn require(&self) -> laravel::Result<()> {
        let mut invalid = InvalidInput::new();

        for (name, value) in [("component", &self.component), ("method", &self.method)] {
            if value.is_empty() {
                invalid = invalid.with(name, format!("The {name} field is required."));
            } else if value.len() > MAX_ADDRESS_BYTES {
                invalid = invalid.with(
                    name,
                    format!("The {name} field must not be greater than {MAX_ADDRESS_BYTES} bytes."),
                );
            }
        }

        if invalid.is_empty() {
            Ok(())
        } else {
            Err(invalid.into())
        }
    }
}
