//! Tables backed by resource lists, model queries or application-supplied records.

mod aggregate;
mod checkbox_column;
mod column;
mod controls;
mod editable_column;
mod group;
mod header;
mod layout;
mod record_actions;
mod search;
mod table;
mod text_column;

pub use crate::schemas::EmptyStateContent;
pub use crate::schemas::flex::Toolbar;
#[cfg(feature = "database")]
pub use aggregate::{IntoNumericColumn, IntoOrderedColumn};
pub use checkbox_column::CheckboxColumn;
#[cfg(feature = "database")]
pub(crate) use column::Cell;
pub use column::{Column, ColumnState, IntoColumns, IntoSortable};
pub use controls::{
    ColumnManager, FilterIndicators, Grouping, HeaderActions, Heading, Pagination,
    ReorderRecordsTrigger, ReorderingIndicator, Search, SelectionIndicator, Sorting, ToolbarActions,
};
pub use group::{Group, RecordGroup};
pub use header::HeaderActionsPosition;
#[cfg(feature = "database")]
pub use laravel::db::Direction;
pub(crate) use layout::LayoutRow;
#[doc(hidden)]
pub use layout::Placement;
pub use layout::{Grid, IntoLayoutSetting, Layout, Panel, RowLoop, Split, Stack, StackValue};
pub use record_actions::RecordActionsPosition;
pub(crate) use record_actions::{RecordActionRequest, RecordActionSchema};
pub use search::{IntoSearchable, IntoTableSearchable};
pub(crate) use table::{ActionTable, TableRequest};
#[cfg(feature = "database")]
pub(crate) use table::{Caller, Reordering, ResolveAccess};
pub use table::{ListOptions, Records, Table};
pub use text_column::TextColumn;

/// How a table or record list moves between pages.
#[derive(Clone, Copy, Debug, Default, Eq, PartialEq)]
pub enum PaginationMode {
    /// Numbered pages with the total number of matches.
    #[default]
    Default,
    /// Numbered pages with a lookahead instead of a count.
    Simple,
    /// Seek before or after a record without counting or skipping rows.
    Cursor,
}

/// The order requested from a standalone table's record provider.
#[cfg(not(feature = "database"))]
#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub enum Direction {
    /// Smallest values first.
    Asc,
    /// Largest values first.
    Desc,
}
