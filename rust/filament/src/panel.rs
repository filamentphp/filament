use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;
use laravel::inertia::{self, props};
use serde::Serialize;

/// The theme of panels that don't set their own, which the Vite plugin adds to the app's build.
const DEFAULT_THEME: &str = "node_modules/@filament-hq/ui/core/theme.css";

/// A Filament panel: a set of pages under one path, such as `/admin`.
///
/// Register each panel as a service provider:
///
/// ```ignore
/// providers.add(filament::Panel::make("admin"));
/// ```
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Panel {
    id: String,
    path: String,
    brand_name: String,
    #[serde(skip)]
    vite_theme: Option<String>,
}

impl Panel {
    /// Creates a panel served at `/{id}`, with the ID as its brand name.
    #[must_use]
    pub fn make(id: impl Into<String>) -> Self {
        let id = id.into();

        Self {
            path: format!("/{id}"),
            brand_name: id.clone(),
            id,
            vite_theme: None,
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

    /// The panel's ID.
    #[must_use]
    pub fn id(&self) -> &str {
        &self.id
    }
}

/// What the root view loads on a panel page, in place of the app's CSS and page file.
#[derive(Serialize)]
struct ViewData {
    theme: String,
    page: &'static str,
}

impl Panel {
    fn view_data(&self, page: &'static str) -> ViewData {
        ViewData {
            theme: self.vite_theme.clone().unwrap_or_else(|| DEFAULT_THEME.to_owned()),
            page,
        }
    }
}

impl ServiceProvider for Panel {
    fn register(&self, app: &mut Registrar) {
        let panel = self.clone();

        app.routing().web(move |route| {
            let path = panel.path.clone();

            route.get(&path, move || {
                let panel = panel.clone();

                async move {
                    let view_data = panel.view_data("node_modules/@filament-hq/ui/react/pages/dashboard.tsx");

                    inertia::render("filament/Dashboard", props! { panel }).with_view_data("filament", view_data)
                }
            });
        });
    }
}
