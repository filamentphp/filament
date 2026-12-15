use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// Where a [`TableColumn`](crate::schemas::TableColumn)'s cells sit vertically.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum VerticalAlignment {
    /// At the top, as by default.
    #[default]
    Start,
    /// In the middle.
    Center,
    /// At the bottom.
    End,
}

impl From<VerticalAlignment> for Prop<VerticalAlignment> {
    fn from(alignment: VerticalAlignment) -> Self {
        Self::fixed(alignment)
    }
}
