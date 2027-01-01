//! The HTTP tests that sign in with the shared user model. Its auth pages are registered
//! for the whole binary, so only these tests share it.

#[cfg(feature = "agents")]
#[path = "common/agent_tools.rs"]
mod agent_tools;
mod common;
#[cfg(feature = "database")]
#[path = "common/user.rs"]
mod user;

// Declared once, because `db::migrations!` includes each migration file as a module.
mod migrations {
    #[cfg(feature = "database")]
    laravel::db::migrations!(pub(crate) fn action_receipts = "tests/fixtures/action_receipts");
    #[cfg(feature = "database")]
    laravel::db::migrations!(pub(crate) fn agents = "tests/fixtures/agents");
    #[cfg(feature = "database")]
    laravel::db::migrations!(pub(crate) fn authentication = "tests/fixtures/authentication");
    #[cfg(feature = "database")]
    laravel::db::migrations!(pub(crate) fn discussions = "tests/fixtures/discussions");
    #[cfg(feature = "database")]
    laravel::db::migrations!(pub(crate) fn tenancy = "tests/fixtures/tenancy");
}

#[cfg(feature = "agents")]
mod agents;
mod authentication;
mod discussions;
mod multi_factor_authentication;
mod nested_resources;
mod presence;
mod profile;
mod reviewer_applied;
