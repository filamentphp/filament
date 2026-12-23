//! Tables backed by resource lists, model queries or application-supplied records.

mod aggregate;
mod column;
mod table;
mod text_column;

#[cfg(feature = "database")]
pub(crate) use column::Cell;
pub use column::{Column, ColumnState, IntoColumns};
#[cfg(feature = "database")]
pub use laravel::db::Direction;
#[cfg(feature = "database")]
pub(crate) use table::{Caller, ResolveAccess};
pub use table::{EmptyStateContent, ListOptions, Records, Table};
pub use text_column::TextColumn;

/// The order requested from a standalone table's record provider.
#[cfg(not(feature = "database"))]
#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub enum Direction {
    /// Smallest values first.
    Asc,
    /// Largest values first.
    Desc,
}
