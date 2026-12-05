use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;
use laravel::http::{IntoMiddleware, Json, MiddlewareGroup, Redirect, Request};
use laravel::inertia::{self, props};
use serde::Serialize;
use serde_json::{Map, Value, json};

use crate::Context;
use crate::forms::{Field, Form};
use crate::page::Page;

/// The theme of panels that don't set their own, which the Vite plugin adds to the app's build.
const DEFAULT_THEME: &str = "node_modules/@filament-hq/ui/core/theme.css";

/// The frontend component that renders every panel page.
const PAGE_COMPONENT: &str = "node_modules/@filament-hq/ui/react/pages/page.tsx";

/// A Filament panel: a set of pages under one path, such as `/admin`.
///
/// Register each panel as a service provider:
///
/// ```ignore
/// providers.add(filament::Panel::make("admin").pages([filament::Page::make("settings")]));
/// ```
#[derive(Clone)]
pub struct Panel {
    id: String,
    path: String,
    brand_name: String,
    vite_theme: Option<String>,
    middleware: MiddlewareGroup,
    pages: Vec<Page>,
}

impl Panel {
    /// Creates a panel served at `/{id}`, with the ID as its brand name and one empty
    /// "Dashboard" page.
    #[must_use]
    pub fn make(id: impl Into<String>) -> Self {
        let id = id.into();

        Self {
            path: format!("/{id}"),
            brand_name: id.clone(),
            id,
            vite_theme: None,
            middleware: MiddlewareGroup::new(),
            pages: vec![Page::make("dashboard").title("Dashboard")],
        }
    }

    /// Serves the panel at another path, such as `/` or `/app`.
    #[must_use]
    pub fn path(mut self, path: impl Into<String>) -> Self {
        self.path = path.into();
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
        self.pages = pages.into_iter().collect();
        self
    }

    /// The panel's ID.
    #[must_use]
    pub fn id(&self) -> &str {
        &self.id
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

impl ServiceProvider for Panel {
    /// Registers the panel's routes.
    ///
    /// # Panics
    ///
    /// Panics when a field can't work as configured, such as a select that searches the server
    /// without `option_label_using()`, so the app fails when it starts instead of on a request.
    fn register(&self, app: &mut Registrar) {
        let panel = self.clone();

        for page in &panel.pages {
            for form in page.forms() {
                for field in form.fields() {
                    if let Field::Select(select) = field
                        && let Some(problem) = select.misconfiguration()
                    {
                        panic!("{problem}");
                    }
                }
            }
        }

        app.routing().web(move |route| {
            route.middleware(panel.middleware.clone()).group(|route| {
                if let Some(first) = panel.pages.first() {
                    let url = panel.url(first);

                    route.get(&panel.path, move || {
                        let url = url.clone();

                        async move { Redirect::to(url) }
                    });
                }

                for page in &panel.pages {
                    let url = panel.url(page);

                    for form in page.forms() {
                        register_form(route, &format!("{url}/forms/{}", form.key), form);
                    }

                    let panel = panel.clone();
                    let page = page.clone();

                    route.get(&url.clone(), move |request: Request| {
                        let panel_props = panel.props(&page);
                        let view_data = panel.view_data();
                        let page = page.clone();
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
}

/// Reads a request's JSON body as an object, after the app's input middleware has run.
async fn json_object(request: &mut Request) -> laravel::Result<Map<String, Value>> {
    request.load_input().await?;
    request.json()
}

/// Registers the routes that submit `form` and load its selects' options.
fn register_form(route: &mut laravel::routing::Router, action: &str, form: &Form) {
    let submitted = form.clone();

    route.post(action, move |mut request: Request| {
        let form = submitted.clone();

        async move {
            let input = json_object(&mut request).await?;
            form.handle_submit(Context::new(request), &input).await?;

            Ok::<_, laravel::Error>(Redirect::back())
        }
    });

    let form = form.clone();

    // A `POST` keeps the form's values, which may be sensitive, out of URLs and logs. The body
    // is `{ "field": ..., "search": ..., "state": { ... } }`.
    route.post(&format!("{action}/options"), move |mut request: Request| {
        let form = form.clone();

        async move {
            let mut input = json_object(&mut request).await?;
            let Some(Value::String(field)) = input.remove("field") else {
                return Err(laravel::abort(404));
            };
            let search = match input.remove("search") {
                Some(Value::String(search)) => Some(search),
                None | Some(Value::Null) => None,
                Some(_) => return Err(laravel::abort(400)),
            };
            let state = match input.remove("state") {
                Some(Value::Object(state)) => state,
                None | Some(Value::Null) => Map::new(),
                Some(_) => return Err(laravel::abort(400)),
            };
            let options = form
                .options(&Context::new(request), &field, search, &state)
                .await?
                .ok_or_else(|| laravel::abort(404))?;

            Ok(Json(json!({ "options": options })))
        }
    });
}
