use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// The edge of the screen a slide-over opens from, in the reading direction.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[non_exhaustive]
pub enum SlideOverPosition {
    /// The start edge.
    #[serde(rename = "start")]
    Start,
    /// The end edge.
    #[serde(rename = "end")]
    End,
}

impl From<SlideOverPosition> for Prop<SlideOverPosition> {
    fn from(value: SlideOverPosition) -> Self {
        Self::fixed(value)
    }
}
