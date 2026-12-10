use serde::Serialize;

use super::{Component, CustomComponent};
use crate::Context;
use crate::props::{Prop, Props};

/// Shows a paragraph of text.
#[derive(Clone, Debug)]
pub struct Text {
    component: CustomComponent,
    content: Prop<String>,
}

crate::component_builders!(Text);

impl Text {
    /// Creates text with this content.
    #[must_use]
    pub fn new(content: impl Into<String>) -> Self {
        Self {
            component: CustomComponent::new("text", ()),
            content: Prop::fixed(content.into()),
        }
    }

    /// Sets the content: text, a closure that works it out from the [`Context`] each time the
    /// text renders, such as a summary of the form's state, or an [`Expression`](crate::expression::Expression)
    /// that the browser follows as the user changes the form.
    #[must_use]
    pub fn content(mut self, content: impl Into<Prop<String>>) -> Self {
        self.content = content.into();
        self
    }
}

impl From<Text> for Component {
    fn from(text: Text) -> Self {
        let Text { component, content } = text;

        assert!(
            component
                .schema
                .value()
                .is_some_and(|schema| schema.components.is_empty()),
            "text does not support child schemas"
        );

        let component = if let Some(content) = content.value() {
            component.props(TextProps {
                content: content.clone(),
            })
        } else {
            component.props(move |context: Context| {
                let content = content.clone();

                async move { Props::new().prop("content", &content, &context).await }
            })
        };

        component.into()
    }
}

#[derive(Serialize)]
struct TextProps {
    content: String,
}
