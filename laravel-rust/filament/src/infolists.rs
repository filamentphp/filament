//! Infolists: read-only entries in ordinary [schemas](crate::Schema).
//!
//! Use [`TextEntry`] for plain text, or build a custom entry with [`Entry::custom`]
//! and [`entry_builders!`](crate::entry_builders).

mod entry;
mod text_entry;

use std::sync::Arc;

pub use entry::Entry;
pub use text_entry::TextEntry;

#[derive(Clone, Debug, Default)]
pub(crate) struct EntryScope {
    pub(crate) from_state: bool,
    pub(crate) subject_path: Option<Arc<str>>,
    pub(crate) inline_label: bool,
}
