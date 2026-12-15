use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// The font size of a [`Text`](crate::schemas::Text) or an
/// [`UnorderedList`](crate::schemas::UnorderedList).
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[non_exhaustive]
pub enum TextSize {
    /// Extra small text.
    #[serde(rename = "xs")]
    ExtraSmall,
    /// Small text, as by default.
    #[default]
    #[serde(rename = "sm")]
    Small,
    /// Medium text.
    #[serde(rename = "md")]
    Medium,
    /// Large text.
    #[serde(rename = "lg")]
    Large,
    /// Extra large text.
    #[serde(rename = "xl")]
    ExtraLarge,
}

impl From<TextSize> for Prop<TextSize> {
    fn from(size: TextSize) -> Self {
        Self::fixed(size)
    }
}

impl From<TextSize> for Prop<Option<TextSize>> {
    fn from(size: TextSize) -> Self {
        Self::fixed(Some(size))
    }
}

impl From<Option<TextSize>> for Prop<Option<TextSize>> {
    fn from(size: Option<TextSize>) -> Self {
        Self::fixed(size)
    }
}
