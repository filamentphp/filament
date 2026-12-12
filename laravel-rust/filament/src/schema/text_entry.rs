use super::{Component, CustomComponent, Entry};

/// Displays a labelled value as plain text without registering a form field.
#[derive(Clone, Debug)]
pub struct TextEntry {
    component: Entry,
}

crate::entry_builders!(TextEntry);

impl TextEntry {
    /// The path supplies the default label and selects a value from the schema's data or
    /// form state. It doesn't register a key or read a subject attribute.
    ///
    /// # Panics
    ///
    /// Panics if any path segment or the generated label is blank.
    #[must_use]
    pub fn new(path: impl Into<String>) -> Self {
        Self {
            component: Entry::custom(path, CustomComponent::new("text-entry", ())),
        }
    }
}

impl From<TextEntry> for Component {
    fn from(entry: TextEntry) -> Self {
        entry.component.into()
    }
}
