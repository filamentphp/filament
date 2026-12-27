//! An example Filament plugin that adds invoices to a panel. Its React components are in `ui/`,
//! the npm package `@acme/billing`.

mod amount_input;
mod invoice;
mod invoices;

use filament::{Context, Panel, Plugin};
use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::container::Registrar;
use laravel::foundation::ServiceProvider;

pub use amount_input::AmountInput;
pub use invoice::Invoice;

laravel::db::migrations!(fn migrations = "database/migrations");

/// Adds invoices to each panel that uses it, in that panel's currency.
#[derive(Debug)]
pub struct Billing {
    currency: String,
}

impl Billing {
    /// A plugin whose invoices are in US dollars.
    #[must_use]
    pub fn new() -> Self {
        Self {
            currency: "USD".to_owned(),
        }
    }

    /// Sets the currency of the panel's new invoices, such as `GBP`.
    #[must_use]
    pub fn currency(mut self, currency: impl Into<String>) -> Self {
        self.currency = currency.into();
        self
    }
}

impl Default for Billing {
    fn default() -> Self {
        Self::new()
    }
}

impl<User: Authenticatable> Plugin<User> for Billing {
    fn register(&self, panel: Panel<User>) -> Panel<User> {
        panel.resources([invoices::resource::<User>()])
    }
}

/// The currency of the plugin on the panel handling the request.
fn currency(context: &Context) -> laravel::Result<String> {
    Ok(context.plugin::<Billing>().or_abort(404)?.currency.clone())
}

/// Runs the invoices migration with the app's. It doesn't depend on which panels use the plugin.
#[derive(Debug)]
pub struct BillingServiceProvider;

impl ServiceProvider for BillingServiceProvider {
    fn register(&self, app: &mut Registrar) {
        app.migrations().add(migrations());
    }
}
