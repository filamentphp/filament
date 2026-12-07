use serde::Serialize;

use super::Component;
use crate::Context;
use crate::forms::{Prop, Props};

/// Shows a paragraph of text.
#[derive(Clone, Debug)]
pub struct Text {
    content: Prop<String>,
}

impl Text {
    /// Creates text with this content.
    #[must_use]
    pub fn new(content: impl Into<String>) -> Self {
        Self {
            content: Prop::fixed(content.into()),
        }
    }

    /// Sets the content: text, a closure that works it out from the [`Context`] each time the
    /// text renders, such as a summary of the form's state, or an [`Expr`](crate::expr::Expr)
    /// that the browser follows as the user changes the form.
    #[must_use]
    pub fn content(mut self, content: impl Into<Prop<String>>) -> Self {
        self.content = content.into();
        self
    }
}

impl From<Text> for Component {
    fn from(text: Text) -> Self {
        if let Some(content) = text.content.value() {
            return Component::new(
                "text",
                TextProps {
                    content: content.clone(),
                },
            );
        }

        Component::render_using("text", move |context: Context| {
            let content = text.content.clone();

            async move { Props::new().prop("content", &content, &context).await }
        })
    }
}

#[derive(Serialize)]
struct TextProps {
    content: String,
}
