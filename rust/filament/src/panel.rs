use std::collections::BTreeSet;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::container::{Container, Registrar};
use laravel::foundation::ServiceProvider;
use laravel::http::{IntoMiddleware, Json, MiddlewareGroup, Redirect, Request};
use laravel::inertia::{self, props};
use serde::Serialize;
use serde_json::{Map, Value};

use crate::Context;
use crate::forms::Form;
use crate::page::Page;

/// The theme of panels that don't set their own, which the Vite plugin adds to the app's build.
const DEFAULT_THEME: &str = "node_modules/@filament-hq/ui/core/theme.css";

/// The frontend component that renders every panel page.
const PAGE_COMPONENT: &str = "node_modules/@filament-hq/ui/react/pages/page.tsx";

/// A Filament panel: a set of pages under one path, such as `/admin`.
///
/// Register each panel as a service provider:
///
/// ```no_run
/// # use laravel::Application;
/// Application::configure().with_providers(|providers| {
///     providers.add(filament::Panel::make("admin").pages([filament::Page::make("settings")]));
/// });
/// ```
///
/// When the app boots, the panel checks its pages, forms, and fields, and stops the app with a
/// list of every mistake, such as two fields of a form with the same name.
#[derive(Clone, Debug)]
pub struct Panel {
    id: String,
    path: String,
    brand_name: String,
    vite_theme: Option<String>,
    middleware: MiddlewareGroup,
    pages: Vec<Arc<Page>>,
}

impl Panel {
    /// Creates a panel served at `/{id}`, with the ID as its brand name and one empty
    /// "Dashboard" page.
    #[must_use]
    pub fn make(id: impl Into<String>) -> Self {
        let id = id.into();

        Self {
            path: normalize_path(&id),
            brand_name: id.clone(),
            id,
            vite_theme: None,
            middleware: MiddlewareGroup::new(),
            pages: vec![Arc::new(Page::make("dashboard").title("Dashboard"))],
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

    /// Runs this middleware on every route of the panel, after the app's `web` middleware, such
    /// as `laravel::auth::Authenticate` to let only logged-in users in. Panels have no access
    /// control of their own.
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
                    is_active: page.slug() == current.slug(),
                })
                .collect(),
        }
    }

    fn view_data(&self) -> ViewData {
        ViewData {
            theme: self.vite_theme.clone().unwrap_or_else(|| DEFAULT_THEME.to_owned()),
            page: PAGE_COMPONENT,
        }
    }

    /// The pages that get routes: the first of each slug, since a later one could never be
    /// reached. [`Panel::problems`] reports the others.
    fn routed_pages(&self) -> Vec<&Arc<Page>> {
        let mut slugs = BTreeSet::new();

        self.pages.iter().filter(|page| slugs.insert(page.slug())).collect()
    }

    /// What's wrong with the setup of the panel's pages, forms, and fields, each with its
    /// location, such as `panel "admin", page "settings", form "settings", field "owner": ...`.
    /// Every page and form is checked, even a duplicate, and each line appears once, in
    /// definition order.
    fn problems(&self) -> Vec<String> {
        let panel = format!("panel \"{}\"", self.id);
        let mut problems = Vec::new();
        let mut slugs = BTreeSet::new();

        for page in &self.pages {
            let location = format!("{panel}, page \"{}\"", page.slug());

            if !slugs.insert(page.slug()) {
                problems.push(format!("{location}: another page in the panel has the same slug"));
            }

            let mut keys = BTreeSet::new();

            for form in page.forms() {
                let location = format!("{location}, form \"{}\"", form.key);

                if !keys.insert(form.key.as_str()) {
                    problems.push(format!("{location}: another form on the page has the same key"));
                }

                for problem in form.problems() {
                    problems.push(format!("{location}, {problem}"));
                }
            }

            for problem in page.method_problems() {
                problems.push(format!("{location}: {problem}"));
            }
        }

        let mut seen = BTreeSet::new();
        problems.retain(|problem| seen.insert(problem.clone()));
        problems
    }
}

/// `path` with a leading `/` and without a trailing one, or `/` when it's empty.
fn normalize_path(path: &str) -> String {
    format!("/{}", path.trim_matches('/'))
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct PanelProps {
    id: String,
    path: String,
    brand_name: String,
    navigation: Vec<NavigationItem>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct NavigationItem {
    label: String,
    url: String,
    is_active: bool,
}

/// What the root view loads on a panel page, in place of the app's CSS and page file.
#[derive(Serialize)]
struct ViewData {
    theme: String,
    page: &'static str,
}

/// The body of a request that calls a component's method, such as a select's search.
#[laravel::input]
pub(crate) struct MethodRequest {
    /// The component's address, such as `settings.city`.
    pub(crate) component: String,
    pub(crate) method: String,
    pub(crate) arguments: Option<Map<String, Value>>,
    /// The values of the form around the component, as the browser has them.
    pub(crate) state: Option<Map<String, Value>>,
    /// For `afterStateUpdated`, the fields the user changed since the browser's last request, in
    /// the order of their last change, whose hooks run. Other methods ignore it.
    pub(crate) updated: Option<Vec<String>>,
    /// For `afterStateUpdated`, the value each field in `updated` had when the server last saw it.
    pub(crate) old: Option<Map<String, Value>>,
}

impl ServiceProvider for Panel {
    /// Registers the panel's routes.
    fn register(&self, app: &mut Registrar) {
        let panel = self.clone();

        app.routing().web(move |route| {
            route.middleware(panel.middleware.clone()).group(|route| {
                if let Some(first) = panel.pages.first() {
                    let url = panel.url(first);

                    route.get(&panel.path, move || {
                        let url = url.clone();

                        async move { Redirect::to(url) }
                    });
                }

                for page in panel.routed_pages() {
                    let url = panel.url(page);
                    let mut keys = BTreeSet::new();

                    for form in page.forms() {
                        if keys.insert(form.key.as_str()) {
                            register_form(route, &format!("{url}/forms/{}", form.key), form);
                        }
                    }

                    register_methods(route, &format!("{url}/methods"), page);

                    let panel = panel.clone();
                    let page = Arc::clone(page);

                    route.get(&url.clone(), move |request: Request| {
                        let panel_props = panel.props(&page);
                        let view_data = panel.view_data();
                        let page = Arc::clone(&page);
                        let url = url.clone();

                        async move {
                            let page = page.props(&url, &Context::new(request)).await?;

                            Ok::<_, laravel::Error>(
                                inertia::render("filament/Page", props! { "panel" => panel_props, page })
                                    .with_view_data("filament", view_data),
                            )
                        }
                    });
                }
            });
        });
    }

    /// Stops the app from starting when a page, form, or field can't work as configured, such
    /// as a select that searches the server without `option_label_using()`, so the mistake shows
    /// at startup instead of on a request.
    fn boot(&self, _app: &Container) -> impl Future<Output = laravel::Result<()>> + Send {
        let problems = self.problems();

        std::future::ready(if problems.is_empty() {
            Ok(())
        } else {
            Err(laravel::Error::msg(problems.join("\n")))
        })
    }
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

/// Registers the route that submits `form`.
fn register_form(route: &mut laravel::routing::Router, action: &str, form: &Form) {
    let submitted = form.clone();

    // Like Laravel PHP, an empty body or a JSON body that isn't an object is read as no input.
    route.post(action, move |request: Request| {
        let form = submitted.clone();

        async move {
            require_json(&request)?;
            let input: Map<String, Value> = request.parse()?;
            form.handle_submit(Context::new(request), &input).await?;

            Ok::<_, laravel::Error>(Redirect::back())
        }
    });
}

/// Registers the route that runs the methods of `page`'s components, such as a select's search.
/// A `POST` keeps the form's values, which may be sensitive, out of URLs and logs. An unknown
/// component or method is a `404`.
fn register_methods(route: &mut laravel::routing::Router, url: &str, page: &Arc<Page>) {
    let page = Arc::clone(page);
    let page_url = url.trim_end_matches("/methods").to_owned();

    route.post(url, move |request: Request| {
        let page = Arc::clone(&page);
        let page_url = page_url.clone();

        async move {
            require_json(&request)?;
            let input: MethodRequest = request.parse()?;
            let response = page
                .call(Context::new(request), &page_url, input)
                .await?
                .or_abort(404)?;

            Ok::<_, laravel::Error>(Json(response))
        }
    });
}
