//! The table, export, import and data source tests.

#[cfg(feature = "agents")]
#[path = "common/agent_tools.rs"]
mod agent_tools;
mod common;

// Declared once, because `db::migrations!` includes each migration file as a module.
mod migrations {
    #[cfg(feature = "database")]
    laravel::db::migrations!(pub(crate) fn resources = "tests/fixtures/resources");
}

#[cfg(feature = "database")]
mod boolean_constraints;
#[cfg(feature = "database")]
mod date_constraints;
mod exports;
mod image_columns;
mod imports;
#[cfg(feature = "database")]
mod number_constraints;
mod page_tables;
mod polling_batches;
#[cfg(feature = "database")]
mod source;
mod table_reordering;
mod table_summaries;
mod tables;
#[cfg(feature = "database")]
mod ternary_filters;
mod testing_tables;
