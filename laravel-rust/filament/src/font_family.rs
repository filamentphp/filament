use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// The font family of a [`TextEntry`](crate::infolists::TextEntry).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum FontFamily {
    /// The panel's sans-serif font.
    Sans,
    /// The panel's serif font.
    Serif,
    /// The panel's monospace font.
    Mono,
}

impl From<FontFamily> for Prop<Option<FontFamily>> {
    fn from(family: FontFamily) -> Self {
        Self::fixed(Some(family))
    }
}

impl From<Option<FontFamily>> for Prop<Option<FontFamily>> {
    fn from(family: Option<FontFamily>) -> Self {
        Self::fixed(family)
    }
}
