use serde::{Deserialize, Serialize};

use crate::forms::Prop;

/// A semantic color from the theme's palettes.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum Color {
    /// Neutral text, which is the default.
    #[default]
    Gray,
    /// The panel's primary color.
    Primary,
    /// A successful outcome.
    Success,
    /// Informational content.
    Info,
    /// A warning.
    Warning,
    /// An error or destructive outcome.
    Danger,
}

impl From<Color> for Prop<Color> {
    fn from(color: Color) -> Self {
        Self::fixed(color)
    }
}
