use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// The font weight of a [`Text`](crate::schemas::Text).
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum FontWeight {
    /// Thin weight.
    Thin,
    /// Extra light weight.
    ExtraLight,
    /// Light weight.
    Light,
    /// Normal weight, as by default.
    #[default]
    Normal,
    /// Medium weight.
    Medium,
    /// Semibold weight.
    SemiBold,
    /// Bold weight.
    Bold,
    /// Extra bold weight.
    ExtraBold,
    /// Black weight.
    Black,
}

impl From<FontWeight> for Prop<FontWeight> {
    fn from(weight: FontWeight) -> Self {
        Self::fixed(weight)
    }
}

impl From<FontWeight> for Prop<Option<FontWeight>> {
    fn from(weight: FontWeight) -> Self {
        Self::fixed(Some(weight))
    }
}

impl From<Option<FontWeight>> for Prop<Option<FontWeight>> {
    fn from(weight: Option<FontWeight>) -> Self {
        Self::fixed(weight)
    }
}
