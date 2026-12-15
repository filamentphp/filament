use std::collections::{BTreeMap, BTreeSet};
use std::sync::Arc;

use laravel::OrAbort;
use laravel::config::filesystems::Filesystems;
use laravel::container::{Container, Registrar};
use laravel::foundation::ServiceProvider;
use laravel::http::middleware::{LimitBody, LimitUploads};
use laravel::http::{IntoMiddleware, IntoResponse, Json, MiddlewareGroup, Redirect, Request};
use laravel::inertia::{self, props};
use laravel::routing::Router;
use laravel::validation::InvalidInput;
use serde::Serialize;
use serde_json::{Map, Value};

use crate::page::Page;
use crate::upload::{FORM_OVERHEAD, PendingUpload, UploadThrottle};
use crate::{Context, FilamentIcon};

/// The theme of panels that don't set their own, which the Vite plugin adds to the app's build.
const DEFAULT_THEME: &str = "node_modules/@filament-hq/ui/core/theme.css";

/// The frontend component that renders every panel page.
const PAGE_COMPONENT: &str = "node_modules/@filament-hq/ui/react/pages/page.tsx";

/// The largest body, in bytes, of a request that calls a component's method.
const MAX_METHOD_BODY: usize = 512 * 1024;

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
pub struct Panel {
    pub(crate) id: String,
    pub(crate) path: String,
    brand_name: String,
    vite_theme: Option<String>,
    middleware_group: Option<MiddlewareGroup>,
    middleware: MiddlewareGroup,
    pages: Vec<Arc<Page>>,
}

impl Panel {
    /// Creates a panel served at `/{id}`, with the ID as its brand name and one empty
    /// "Dashboard" page.
    #[must_use]
    pub fn new(id: impl Into<String>) -> Self {
        let id = id.into();

        Self {
            path: normalize_path(&id),
            brand_name: id.clone(),
            id,
            vite_theme: None,
            middleware_group: None,
            middleware: MiddlewareGroup::new(),
            pages: vec![Arc::new(Page::new("dashboard").title("Dashboard"))],
        }
    }

    /// Serves the panel at another path, such as `/` or `/app`. It gets a leading `/` and loses
    /// any trailing one.
    #[must_use]
    pub fn path(mut self, path: impl AsRef<str>) -> Self {
        self.path = normalize_path(path.as_ref());
        self
    }

    /// Sets the name shown at the top of the panel.
    #[must_use]
    pub fn brand_name(mut self, brand_name: impl Into<String>) -> Self {
        self.brand_name = brand_name.into();
        self
    }

    /// Loads this CSS file, a Vite input of the app, on the panel's pages instead of Filament's
    /// default theme. It usually imports `@filament-hq/ui/theme.css` and overrides parts of it.
    #[must_use]
    pub fn vite_theme(mut self, path: impl Into<String>) -> Self {
        self.vite_theme = Some(path.into());
        self
    }

    /// Replaces the inherited `web` middleware on this panel's routes. The group must provide
    /// cookies, sessions, request-forgery protection and Inertia integration. Global middleware
    /// and additions from `middleware()` still run. Each call replaces the previous group.
    #[must_use]
    pub fn middleware_group(mut self, middleware: MiddlewareGroup) -> Self {
        self.middleware_group = Some(middleware);
        self
    }

    /// Appends middleware to every route of the panel, after its base middleware group, such as
    /// `laravel::auth::Authenticate` to let only logged-in users in. Panels have no access control
    /// of their own.
    #[must_use]
    pub fn middleware(mut self, middleware: impl IntoMiddleware) -> Self {
        self.middleware.append(middleware);
        self
    }

    /// Replaces the panel's pages. They appear in the navigation in this order, and the panel's
    /// own path redirects to the first.
    #[must_use]
    pub fn pages(mut self, pages: impl IntoIterator<Item = Page>) -> Self {
        self.pages = pages.into_iter().map(Arc::new).collect();
        self
    }

    fn url(&self, page: &Page) -> String {
        format!("{}/{}", self.path.trim_end_matches('/'), page.slug())
    }

    /// The `panel` prop of one of the panel's pages.
    fn props(&self, current: &Page) -> PanelProps {
        PanelProps {
            id: self.id.clone(),
            path: self.path.clone(),
            brand_name: self.brand_name.clone(),
            navigation: self
                .pages
                .iter()
                .map(|page| NavigationItem {
                    label: page.title_text().to_owned(),
                    url: self.url(page),
                    active: page.slug() == current.slug(),
                })
                .collect(),
            icons: FilamentIcon::icons(),
        }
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
    async fn problems(&self, filesystems: &Filesystems) -> laravel::Result<Vec<String>> {
        let panel = format!("panel \"{}\"", self.id);
        let mut problems = Vec::new();
        let mut slugs = BTreeSet::new();

        for page in &self.pages {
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

impl ServiceProvider for Panel {
    /// Registers the panel's routes.
    fn register(&self, app: &mut Registrar) {
        app.views().minijinja(|environment| {
            environment.add_function("filament_vite", crate::vite::render);
        });

        let panel = Arc::new(self.clone());
        let inherits_web_middleware = panel.middleware_group.is_none();

        let register = move |route: &mut Router| {
            let middleware = panel
                .middleware_group
                .clone()
                .unwrap_or_default()
                .with(panel.middleware.clone());

            route.middleware(middleware).group(|route| {
                if let Some(first) = panel.pages.first() {
                    let url = panel.url(first);

                    route.get(&panel.path, move || {
                        let url = url.clone();

                        async move { Redirect::to(url) }
                    });
                }

                // Register only the first route for each slug. `problems()` reports collisions.
                let mut posts = BTreeSet::new();
                for page in &panel.pages {
                    if !posts.insert(page.slug().to_owned()) {
                        continue;
                    }
                    let url = panel.url(page);
                    register_methods(route, &url, page, &panel);

                    let panel = Arc::clone(&panel);
                    let page = Arc::clone(page);

                    route.get(&url.clone(), move |request: Request| {
                        let panel = Arc::clone(&panel);
                        let panel_props = panel.props(&page);
                        let view_data = panel.view_data();
                        let page = Arc::clone(&page);
                        let url = url.clone();

                        async move {
                            let mut methods_url = url;
                            if let Some(query) = request.uri().query() {
                                methods_url.push('?');
                                methods_url.push_str(query);
                            }
                            let page = page
                                .props(&methods_url, &Context::new(request, panel))
                                .await?;

                            Ok::<_, laravel::Error>(
                                inertia::render(
                                    "filament/Page",
                                    props! { "panel" => panel_props, page },
                                )
                                .with_view_data("filament", view_data),
                            )
                        }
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

    /// Stops the app from starting when a page, form, or field can't work as configured, such
    /// as a select that searches the server without `resolve_options_using()`, so the mistake shows
    /// at startup instead of on a request.
    fn boot(&self, app: &Container) -> impl Future<Output = laravel::Result<()>> + Send {
        let panel = self.clone();

        async move {
            let problems = panel.problems(&app.config().filesystems).await?;

            if problems.is_empty() {
                Ok(())
            } else {
                Err(laravel::Error::msg(problems.join("\n")))
            }
        }
    }
}

/// `path` with a leading `/` and without a trailing one, or `/` when it's empty.
fn normalize_path(path: &str) -> String {
    format!("/{}", path.trim_matches('/'))
}

/// Registers the route that runs the methods of `page`'s components, such as a select's search.
/// A `POST` keeps the form's state, which may be sensitive, out of URLs and logs. An unknown
/// component or method is a `404`. Each request resolves the form's components for the state
/// it sends, so its body holds at most [`MAX_METHOD_BODY`] bytes, and its `state`, `old`,
/// `arguments` and `updated` at most as many values as the app's `server.max_input_vars`
/// allows a form (`SERVER_MAX_INPUT_VARS`, 1,000 by default), as [`limit_body`] counts them,
/// which fails with a `413`, nested at most [`MAX_METHOD_DEPTH`] levels deep, which fails with
/// a `400`.
fn register_methods(route: &mut Router, url: &str, page: &Arc<Page>, panel: &Arc<Panel>) {
    let throttle = UploadThrottle {
        page: Arc::clone(page),
        panel: Arc::clone(panel),
    };
    let upload_limit = page
        .upload_limit()
        .saturating_add(FORM_OVERHEAD)
        .saturating_add(MAX_METHOD_BODY);
    let page = Arc::clone(page);
    let panel = Arc::clone(panel);

    route
        .post(url, move |request: Request| {
            let page = Arc::clone(&page);
            let panel = Arc::clone(&panel);

            async move {
                if let Some(upload) = request.extension::<Arc<PendingUpload>>() {
                    return upload.handle().await;
                }
                require_json(&request)?;

                if request.header("x-inertia").is_some() {
                    return Err(laravel::abort_with(
                        400,
                        "Component methods must be called with JSON, not an Inertia visit.",
                    ));
                }

                limit_body(&request.parse()?)?;
                let input: MethodRequest = request.parse()?;
                input.require()?;

                let response = page
                    .call(Context::new(request, panel), input)
                    .await?
                    .or_abort(404)?;

                Ok(Json(response).into_response())
            }
        })
        .middleware(LimitBody::bytes(MAX_METHOD_BODY))
        .middleware(LimitUploads::bytes(upload_limit))
        .middleware(throttle);
}

/// Fails with a `415` unless the request's body is JSON.
fn require_json(request: &Request) -> laravel::Result<()> {
    let media_type = request
        .header("content-type")
        .and_then(|value| value.split(';').next())
        .unwrap_or_default()
        .trim()
        .to_ascii_lowercase();

    if media_type == "application/json" || media_type.ends_with("+json") {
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
    navigation: Vec<NavigationItem>,
    #[serde(skip_serializing_if = "BTreeMap::is_empty")]
    icons: BTreeMap<String, String>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct NavigationItem {
    label: String,
    url: String,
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
