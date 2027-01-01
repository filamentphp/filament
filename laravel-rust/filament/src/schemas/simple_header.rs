use super::{Component, CustomComponent};
use crate::Context;
use crate::props::{Prop, Props};

/// A centered heading with the panel's logo above it and a child schema for its subheading.
#[derive(Clone, Debug)]
pub struct SimpleHeader {
    component: CustomComponent,
    heading: Prop<String>,
    logo: Prop<bool>,
}

crate::component_builders!(SimpleHeader);

impl SimpleHeader {
    /// Creates a header with a heading below the panel's logo, and no subheading.
    #[must_use]
    pub fn new(heading: impl Into<Prop<String>>) -> Self {
        Self {
            component: CustomComponent::new("simple-header", ()),
            heading: heading.into(),
            logo: true.into(),
        }
    }

    /// Replaces the heading with text, a closure or an expression.
    #[must_use]
    pub fn heading(mut self, heading: impl Into<Prop<String>>) -> Self {
        self.heading = heading.into();
        self
    }

    /// Shows or hides the panel's logo above the heading, with a flag, a closure or an
    /// expression.
    #[must_use]
    pub fn logo(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.logo = condition.into();
        self
    }
}

impl From<SimpleHeader> for Component {
    fn from(header: SimpleHeader) -> Self {
        let SimpleHeader {
            component,
            heading,
            logo,
        } = header;
        component
            .props(move |context: Context| {
                let heading = heading.clone();
                let logo = logo.clone();
                async move {
                    Props::new()
                        .prop("heading", &heading, &context)
                        .await?
                        .prop("logo", &logo, &context)
                        .await
                }
            })
            .into()
    }
}
