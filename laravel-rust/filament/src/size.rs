use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// The size of a control, such as an action button.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[non_exhaustive]
pub enum Size {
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
}

impl From<Size> for Prop<Size> {
    fn from(value: Size) -> Self {
        Self::fixed(value)
    }
}
