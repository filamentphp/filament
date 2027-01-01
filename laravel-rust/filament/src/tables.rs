//! Tables backed by resource lists, model queries or application-supplied records.

mod aggregate;
mod checkbox_column;
mod color_column;
mod column;
mod column_group;
mod controls;
mod editable_column;
mod filters;
mod group;
mod header;
mod icon_column;
mod image_column;
mod layout;
mod record_actions;
mod search;
mod select_column;
pub mod summarizers;
mod table;
mod text_column;

use serde::Serialize;

use crate::props::Prop;
pub use crate::schemas::EmptyStateContent;
pub use crate::schemas::flex::Toolbar;
pub use crate::support::text::FormattedState;
#[cfg(feature = "database")]
pub use aggregate::{IntoNumericColumn, IntoOrderedColumn};
pub use checkbox_column::CheckboxColumn;
pub use color_column::ColorColumn;
#[cfg(feature = "database")]
pub(crate) use column::Cell;
#[doc(hidden)]
pub use column::ColumnHeader;
pub use column::{Column, ColumnState, IntoColumns, IntoSortable};
pub use column_group::ColumnGroup;
pub use controls::{
    ColumnManager, FilterIndicators, Grouping, HeaderActions, Heading, Pagination,
    ReorderRecordsTrigger, ReorderingIndicator, Search, SelectionIndicator, Sorting,
    ToolbarActions,
};
pub(crate) use filters::FilterTrigger;
pub use filters::Filters;
pub use group::{Group, RecordGroup};
pub use header::HeaderActionsPosition;
pub use icon_column::IconColumn;
pub use image_column::ImageColumn;
#[cfg(feature = "database")]
pub use laravel::db::Direction;
pub(crate) use layout::LayoutRow;
#[doc(hidden)]
pub use layout::Placement;
pub use layout::{Grid, IntoLayoutSetting, Layout, Panel, RowLoop, Split, Stack, StackValue};
pub use record_actions::RecordActionsPosition;
pub(crate) use record_actions::{RecordActionRequest, RecordActionSchema};
pub use search::{IntoSearchable, IntoTableSearchable};
pub use select_column::SelectColumn;
#[cfg(feature = "database")]
pub(crate) use table::TablePivot;
pub(crate) use table::{ActionTable, TableRequest};
#[cfg(feature = "database")]
pub(crate) use table::{BulkSelection, InlineRun, RecordAuthorization};
#[cfg(feature = "database")]
pub(crate) use table::{Caller, Picker, PickerSource, Reordering, ResolveAccess};
pub use table::{CssClasses, ListOptions, Records, Table};
pub use text_column::TextColumn;

/// Where a table displays its filter controls.
#[derive(Clone, Copy, Debug, Default, Eq, PartialEq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum FiltersLayout {
    /// Open the controls in a dropdown.
    #[default]
    Dropdown,
    /// Open the controls in a modal.
    Modal,
    /// Above the records.
    AboveContent,
    /// In a collapsible panel above the records.
    AboveContentCollapsible,
    /// Below the pagination controls.
    BelowContent,
    /// Beside the records on the leading side.
    BeforeContent,
    /// Beside the records on the trailing side.
    AfterContent,
    /// In a collapsible panel on the leading side.
    BeforeContentCollapsible,
    /// In a collapsible panel on the trailing side.
    AfterContentCollapsible,
    /// Hide the controls without disabling applied filters.
    Hidden,
}

impl From<FiltersLayout> for Prop<Option<FiltersLayout>> {
    fn from(layout: FiltersLayout) -> Self {
        Self::fixed(Some(layout))
    }
}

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
