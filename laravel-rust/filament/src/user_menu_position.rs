use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// Where a panel shows its user menu.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum UserMenuPosition {
    /// The topbar.
    #[default]
    Topbar,
    /// The foot of the sidebar, when the page shows one.
    Sidebar,
}

impl From<UserMenuPosition> for Prop<UserMenuPosition> {
    fn from(value: UserMenuPosition) -> Self {
        Self::fixed(value)
    }
}
