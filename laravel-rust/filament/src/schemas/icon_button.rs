use super::trigger::{TriggerSettings, trigger_setters};

/// A trigger that shows only its icon, with the label as its accessible name. The default for
/// an action group.
#[derive(Clone, Debug, Default)]
pub struct IconButton {
    pub(crate) settings: Box<TriggerSettings>,
}

impl IconButton {
    /// Creates the trigger without settings.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }
}

trigger_setters!(IconButton: tooltip, icon_size, size, badge, badge_color);
