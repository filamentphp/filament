use super::trigger::{TriggerSettings, trigger_setters};

/// A trigger drawn as a badge.
#[derive(Clone, Debug, Default)]
pub struct Badge {
    pub(crate) settings: Box<TriggerSettings>,
}

impl Badge {
    /// Creates the trigger without settings.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }
}

trigger_setters!(Badge: tooltip, icon_size, size, icon_position);
