use serde::Serialize;

use super::Panel;
use crate::Context;
use crate::navigation::setting;
use crate::props::Prop;

impl<User, Tenant> Panel<User, Tenant> {
    /// Sets the name shown at the top of the panel and in the browser tab, instead of the app's
    /// name, `APP_NAME`. A blank name uses the app's name.
    ///
    /// # Panics
    /// Panics for a form expression. Use fixed text or a context callback.
    #[must_use]
    pub fn brand_name(mut self, name: impl Into<Prop<String>>) -> Self {
        self.settings.branding.name = setting(name);
        self
    }

    /// Shows the image at this URL instead of the brand name. A blank URL removes it.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed URL or a context callback.
    #[must_use]
    pub fn brand_logo(mut self, url: impl Into<Prop<String>>) -> Self {
        self.settings.branding.logo = setting(url);
        self
    }

    /// Shows the image at this URL instead of the logo in dark mode. A blank URL removes it.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed URL or a context callback.
    #[must_use]
    pub fn dark_mode_brand_logo(mut self, url: impl Into<Prop<String>>) -> Self {
        self.settings.branding.dark_mode_logo = setting(url);
        self
    }

    /// Uses the image at this URL as the favicon of the panel's pages, instead of the app's. A
    /// blank URL removes it.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed URL or a context callback.
    #[must_use]
    pub fn favicon(mut self, url: impl Into<Prop<String>>) -> Self {
        self.settings.branding.favicon = setting(url);
        self
    }
}

#[derive(Clone, Debug)]
pub(super) struct Branding {
    name: Prop<String>,
    logo: Prop<String>,
    dark_mode_logo: Prop<String>,
    favicon: Prop<String>,
}

impl Default for Branding {
    fn default() -> Self {
        Self {
            name: String::new().into(),
            logo: String::new().into(),
            dark_mode_logo: String::new().into(),
            favicon: String::new().into(),
        }
    }
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub(super) struct BrandingProps {
    brand_name: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    brand_logo: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    dark_mode_brand_logo: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    favicon: Option<String>,
}

impl Branding {
    pub(super) async fn resolve(&self, context: &Context) -> laravel::Result<BrandingProps> {
        Ok(BrandingProps {
            brand_name: filled(&self.name, context)
                .await?
                .unwrap_or_else(|| laravel::config().app.name.clone()),
            brand_logo: filled(&self.logo, context).await?,
            dark_mode_brand_logo: filled(&self.dark_mode_logo, context).await?,
            favicon: filled(&self.favicon, context).await?,
        })
    }
}

async fn filled(value: &Prop<String>, context: &Context) -> laravel::Result<Option<String>> {
    let value = value.resolve(context).await?;
    Ok((!value.trim().is_empty()).then_some(value))
}
