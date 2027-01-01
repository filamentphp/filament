//! The action tests.

#[cfg(feature = "agents")]
#[path = "common/agent_tools.rs"]
mod agent_tools;
mod common;

// Declared once, because `db::migrations!` includes each migration file as a module.
mod migrations {
    laravel::db::migrations!(pub(crate) fn persistence = "tests/fixtures/persistence");
    #[cfg(feature = "database")]
    laravel::db::migrations!(pub(crate) fn resources = "tests/fixtures/resources");
}

mod actions;
mod api_writes;
mod history;
mod manage_records;
mod manual_edit;
mod notification_actions;
mod replicate;
mod testing_actions;
