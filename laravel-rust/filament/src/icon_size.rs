use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// The size of an icon.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[non_exhaustive]
pub enum IconSize {
    /// Extra small.
    #[serde(rename = "xs")]
    ExtraSmall,
    /// Small.
    #[serde(rename = "sm")]
    Small,
    /// Medium.
    #[serde(rename = "md")]
    Medium,
    /// Large.
    #[serde(rename = "lg")]
    Large,
    /// Extra large.
    #[serde(rename = "xl")]
    ExtraLarge,
    /// Double extra large.
    #[serde(rename = "2xl")]
    TwoExtraLarge,
}

impl From<IconSize> for Prop<IconSize> {
    fn from(value: IconSize) -> Self {
        Self::fixed(value)
    }
}

impl From<IconSize> for Prop<Option<IconSize>> {
    fn from(value: IconSize) -> Self {
        Self::fixed(Some(value))
    }
}

impl From<Option<IconSize>> for Prop<Option<IconSize>> {
    fn from(value: Option<IconSize>) -> Self {
        Self::fixed(value)
    }
}
