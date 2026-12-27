use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// The order in which options fill a grid.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum GridDirection {
    /// Across each row, then down.
    Row,
    /// Down each column, then across.
    Column,
}

impl From<GridDirection> for Prop<GridDirection> {
    fn from(direction: GridDirection) -> Self {
        Self::fixed(direction)
    }
}
