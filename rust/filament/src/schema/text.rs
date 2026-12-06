use serde::Serialize;

use super::Component;

/// Shows a paragraph of text.
#[derive(Clone, Debug)]
pub struct Text {
    content: String,
}

impl Text {
    /// Creates text with this content.
    #[must_use]
    pub fn make(content: impl Into<String>) -> Self {
        Self {
            content: content.into(),
        }
    }
}

#[derive(Serialize)]
struct TextProps {
    content: String,
}

impl From<Text> for Component {
    fn from(text: Text) -> Self {
        Component::new("text", TextProps { content: text.content })
    }
}
