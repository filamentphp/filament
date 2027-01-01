use super::Panel;
use crate::navigation::setting;
use crate::props::Prop;
use crate::{Context, ThemeMode};

impl<User, Tenant> Panel<User, Tenant> {
    /// Lets the panel appear dark. Without it, the panel is always light.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn dark_mode(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.settings.dark_mode.enabled = setting(condition);
        self
    }

    /// Always shows the panel in dark mode, hiding the theme switcher.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn dark_mode_forced(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.settings.dark_mode.forced = setting(condition);
        self
    }

    /// Lets people choose the panel's appearance from the user menu. Without it, the panel
    /// uses the default theme mode.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn theme_switcher(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.settings.dark_mode.switcher = setting(condition);
        self
    }

    /// The appearance for people who haven't chosen one, following the operating system by
    /// default.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed mode or a context callback.
    #[must_use]
    pub fn default_theme_mode(mut self, mode: impl Into<Prop<ThemeMode>>) -> Self {
        self.settings.dark_mode.default = setting(mode);
        self
    }
}

#[derive(Clone, Debug)]
pub(super) struct DarkMode {
    enabled: Prop<bool>,
    forced: Prop<bool>,
    switcher: Prop<bool>,
    default: Prop<ThemeMode>,
}

impl Default for DarkMode {
    fn default() -> Self {
        Self {
            enabled: true.into(),
            forced: false.into(),
            switcher: true.into(),
            default: ThemeMode::System.into(),
        }
    }
}

/// The appearance the browser applies before the first paint, and whether people may change it.
#[derive(Clone, Copy)]
pub(super) struct ResolvedThemeMode {
    pub(super) mode: ThemeMode,
    pub(super) switcher: bool,
}

impl DarkMode {
    /// The switcher lives in the user menu, so a panel without one leaves only the default.
    pub(super) async fn resolve(
        &self,
        context: &Context,
        user_menu: &Prop<bool>,
    ) -> laravel::Result<ResolvedThemeMode> {
        if !self.enabled.resolve(context).await? {
            return Ok(ResolvedThemeMode {
                mode: ThemeMode::Light,
                switcher: false,
            });
        }
        if self.forced.resolve(context).await? {
            return Ok(ResolvedThemeMode {
                mode: ThemeMode::Dark,
                switcher: false,
            });
        }
        Ok(ResolvedThemeMode {
            mode: self.default.resolve(context).await?,
            switcher: self.switcher.resolve(context).await? && user_menu.resolve(context).await?,
        })
    }
}
