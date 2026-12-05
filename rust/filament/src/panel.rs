use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;
use laravel::http::Redirect;
use laravel::inertia::{self, props};
use serde::Serialize;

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
#[derive(Clone, Debug)]
pub struct Panel {
    id: String,
    path: String,
    brand_name: String,
    vite_theme: Option<String>,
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
    fn register(&self, app: &mut Registrar) {
        let panel = self.clone();

        app.routing().web(move |route| {
            if let Some(first) = panel.pages.first() {
                let url = panel.url(first);

                route.get(&panel.path, move || {
                    let url = url.clone();

                    async move { Redirect::to(url) }
                });
            }

            for page in &panel.pages {
                let panel = panel.clone();
                let page = page.clone();

                route.get(&panel.url(&page), move || {
                    let panel_props = panel.props(&page);
                    let view_data = panel.view_data();
                    let page = page.clone();

                    async move {
                        inertia::render("filament/Page", props! { "panel" => panel_props, page })
                            .with_view_data("filament", view_data)
                    }
                });
            }
        });
    }
}
