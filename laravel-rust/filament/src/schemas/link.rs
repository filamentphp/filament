use super::trigger::{TriggerSettings, trigger_setters};

/// A trigger drawn as a text link, even when it runs a server action.
#[derive(Clone, Debug, Default)]
pub struct Link {
    pub(crate) settings: Box<TriggerSettings>,
}

impl Link {
    /// Creates the trigger without settings.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }
}

trigger_setters!(Link: tooltip, icon_size, size, hidden_label, icon_position, badge, badge_color);
