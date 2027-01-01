//! The panel, page and widget tests.

mod common;

// Declared once, because `db::migrations!` includes each migration file as a module.
mod migrations {
    #[cfg(feature = "database")]
    laravel::db::migrations!(pub(crate) fn tenancy = "tests/fixtures/tenancy");
}

mod branding;
mod charts;
mod dark_mode;
mod database_notifications;
mod hooks;
mod inbox;
mod localization;
mod methods;
mod page_filters;
mod panels;
mod plugins;
mod polling;
mod realtime;
mod recovery;
mod startup;
mod stats;
mod testing;
mod user_menu;
mod vite;
