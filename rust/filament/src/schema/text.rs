use std::future::Future;

use serde::Serialize;

use super::Component;
use crate::Context;
use crate::forms::Prop;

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

    /// Works out the content from the [`Context`] each time the text renders, such as a
    /// summary of the form's state.
    #[must_use]
    pub fn content_using<F, Fut>(mut self, content: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<String>> + Send + 'static,
    {
        self.content = Prop::using(content);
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

            async move {
                Ok(TextProps {
                    content: content.resolve(&context).await?,
                })
            }
        })
    }
}

#[derive(Serialize)]
struct TextProps {
    content: String,
}
