use super::trigger::{TriggerSettings, trigger_setters};

/// A trigger drawn as a button, the default for an action.
#[derive(Clone, Debug, Default)]
pub struct Button {
    pub(crate) settings: Box<TriggerSettings>,
}

impl Button {
    /// Creates the trigger without settings.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }
}

trigger_setters!(Button: tooltip, icon_size, size, outlined, hidden_label, icon_position, labeled_from, badge, badge_color);
