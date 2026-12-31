use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// Whether a panel appears light, dark or follows the operating system.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum ThemeMode {
    /// The operating system's appearance.
    #[default]
    System,
    /// The light appearance.
    Light,
    /// The dark appearance.
    Dark,
}

impl From<ThemeMode> for Prop<ThemeMode> {
    fn from(value: ThemeMode) -> Self {
        Self::fixed(value)
    }
}
