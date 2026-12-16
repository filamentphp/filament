use super::trigger::{TriggerSettings, trigger_setters};

/// A trigger drawn as an item in a dropdown menu. An action group draws each of its actions
/// with one.
#[derive(Clone, Debug, Default)]
pub struct DropdownItem {
    pub(crate) settings: Box<TriggerSettings>,
}

impl DropdownItem {
    /// Creates the trigger without settings.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }
}

trigger_setters!(DropdownItem: tooltip, icon_size, badge, badge_color);
