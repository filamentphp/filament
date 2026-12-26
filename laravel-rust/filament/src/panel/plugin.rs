use std::any::{Any, type_name};
use std::mem;
use std::sync::Arc;

use super::{Panel, Public, Settings};
use crate::Context;
use crate::page::Page;

/// A bundle of resources, pages and components that a panel adds with [`Panel::plugin`]. Its type
/// identifies it, and each panel gets its own instance:
///
/// ```no_run
/// use filament::{Page, Panel, Plugin};
///
/// pub struct Billing;
///
/// impl<User> Plugin<User> for Billing {
///     fn register(&self, panel: Panel<User>) -> Panel<User> {
///         panel.pages([Page::new("revenue")])
///     }
/// }
/// ```
pub trait Plugin<User = Public, Tenant = Public>: Send + Sync + 'static {
    /// Configures the panel when it adds the plugin. Here, [`Panel::pages`] sets the plugin's
    /// pages, and the panel's own pages stay.
    fn register(&self, panel: Panel<User, Tenant>) -> Panel<User, Tenant>;
}

impl<User, Tenant> Panel<User, Tenant> {
    /// Adds a plugin and runs its [`Plugin::register`]. Its pages come after the panel's own and
    /// before resource pages in the navigation, in the order the plugins were added, and the
    /// panel's own `pages()` keeps them, whether it's called before or after.
    ///
    /// # Panics
    /// Panics if the panel already has a plugin of the same type.
    #[must_use]
    pub fn plugin<P: Plugin<User, Tenant>>(mut self, plugin: P) -> Self {
        assert!(
            !self
                .settings
                .plugins
                .iter()
                .any(|registered| registered.instance.is::<P>()),
            "duplicate plugin [{}] in panel [{}]",
            type_name::<P>(),
            self.settings.id
        );

        let plugin = Arc::new(plugin);
        self.settings.plugins.push(RegisteredPlugin {
            instance: Arc::clone(&plugin) as Arc<dyn Any + Send + Sync>,
            pages: Vec::new(),
        });
        let previous = self
            .settings
            .registering_plugin
            .replace(self.settings.plugins.len() - 1);
        let mut panel = plugin.register(self);
        panel.settings.registering_plugin = previous;
        panel
    }
}

impl Settings {
    /// The settings the panel serves, with each plugin's pages after its own and before resource
    /// pages, which `pages()` and `resources()` keep after the panel's own.
    pub(super) fn with_plugin_pages(&self) -> Self {
        let mut settings = self.clone();
        let resources = settings
            .pages
            .iter()
            .position(|page| page.resource.is_some())
            .unwrap_or(settings.pages.len());
        let plugin_pages: Vec<_> = settings
            .plugins
            .iter_mut()
            .flat_map(|plugin| mem::take(&mut plugin.pages))
            .collect();
        settings.pages.splice(resources..resources, plugin_pages);
        settings
    }
}

impl Context {
    /// The plugin of type `P` on the panel handling the request, or `None` if that panel
    /// doesn't use it.
    #[must_use]
    pub fn plugin<P: 'static>(&self) -> Option<&P> {
        self.panel
            .plugins
            .iter()
            .find_map(|plugin| plugin.instance.downcast_ref())
    }
}

#[derive(Clone, Debug)]
pub(super) struct RegisteredPlugin {
    instance: Arc<dyn Any + Send + Sync>,
    /// The pages the plugin's registration set, which the panel's own `pages()` doesn't replace.
    pub(super) pages: Vec<Arc<Page>>,
}
