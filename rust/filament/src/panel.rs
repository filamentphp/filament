use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;
use laravel::inertia::{self, props};
use serde::Serialize;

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

    /// The panel's ID.
    #[must_use]
    pub fn id(&self) -> &str {
        &self.id
    }
}

impl ServiceProvider for Panel {
    fn register(&self, app: &mut Registrar) {
        let panel = self.clone();

        app.routing().web(move |route| {
            let path = panel.path.clone();

            route.get(&path, move || {
                let panel = panel.clone();

                // The root view loads Filament's pages from the app's entry, not a page file of the app.
                async move { inertia::render("filament/Dashboard", props! { panel }).with_view_data("filament", true) }
            });
        });
    }
}
