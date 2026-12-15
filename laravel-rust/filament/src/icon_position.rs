use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// Where an icon sits relative to its label.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[non_exhaustive]
pub enum IconPosition {
    /// Before the label.
    #[serde(rename = "before")]
    Before,
    /// After the label.
    #[serde(rename = "after")]
    After,
}

impl From<IconPosition> for Prop<IconPosition> {
    fn from(value: IconPosition) -> Self {
        Self::fixed(value)
    }
}
