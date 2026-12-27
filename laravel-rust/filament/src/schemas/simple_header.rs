use super::{Component, CustomComponent};
use crate::Context;
use crate::props::{Prop, Props};

/// A centered heading with optional logo text and a child schema for its subheading.
#[derive(Clone, Debug)]
pub struct SimpleHeader {
    component: CustomComponent,
    heading: Prop<String>,
    logo: Option<Prop<String>>,
}

crate::component_builders!(SimpleHeader);

impl SimpleHeader {
    /// Creates a header with a heading and no logo or subheading.
    #[must_use]
    pub fn new(heading: impl Into<Prop<String>>) -> Self {
        Self {
            component: CustomComponent::new("simple-header", ()),
            heading: heading.into(),
            logo: None,
        }
    }

    /// Replaces the heading with text, a closure or an expression.
    #[must_use]
    pub fn heading(mut self, heading: impl Into<Prop<String>>) -> Self {
        self.heading = heading.into();
        self
    }

    /// Sets the logo text above the heading.
    #[must_use]
    pub fn logo(mut self, logo: impl Into<Prop<String>>) -> Self {
        self.logo = Some(logo.into());
        self
    }

    /// Removes the logo above the heading.
    #[must_use]
    pub fn without_logo(mut self) -> Self {
        self.logo = None;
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
                    let props = Props::new().prop("heading", &heading, &context).await?;
                    match logo {
                        Some(logo) => props.prop("logo", &logo, &context).await,
                        None => Ok(props),
                    }
                }
            })
            .into()
    }
}
