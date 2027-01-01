use serde::Serialize;

use crate::props::Prop;

/// Where wide screens show a page's sub-navigation. Small screens always show a menu.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[non_exhaustive]
pub enum SubNavigationPosition {
    /// Beside the content, at the start edge.
    #[serde(rename = "start")]
    Start,
    /// Beside the content, at the end edge.
    #[serde(rename = "end")]
    End,
    /// As tabs above the content.
    #[serde(rename = "top")]
    Top,
}

impl From<SubNavigationPosition> for Prop<SubNavigationPosition> {
    fn from(value: SubNavigationPosition) -> Self {
        Self::fixed(value)
    }
}
