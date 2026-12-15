use serde::Serialize;

use super::{Component, CustomComponent};
use crate::props::{Prop, Props};
use crate::{Context, TextSize};

/// Shows each visible component in its schema as a bulleted item.
#[derive(Clone, Debug)]
pub struct UnorderedList {
    component: CustomComponent,
    size: Option<Prop<TextSize>>,
}

crate::component_builders!(UnorderedList);

impl UnorderedList {
    /// Creates an empty list. Set its items with [`Self::schema`].
    #[must_use]
    pub fn new() -> Self {
        Self {
            component: CustomComponent::new("unordered-list", ()),
            size: None,
        }
    }

    /// Sets the bullet size independently of the item content: a size, a closure or an expression.
    #[must_use]
    pub fn size(mut self, size: impl Into<Prop<TextSize>>) -> Self {
        self.size = Some(size.into());
        self
    }
}

impl Default for UnorderedList {
    fn default() -> Self {
        Self::new()
    }
}

impl From<UnorderedList> for Component {
    fn from(list: UnorderedList) -> Self {
        let UnorderedList { component, size } = list;

        let component = match size {
            Some(size) if size.value().is_none() => component.props(move |context: Context| {
                let size = size.clone();
                async move { Props::new().prop("size", &size, &context).await }
            }),
            size => component.props(UnorderedListProps {
                size: size.as_ref().and_then(Prop::value).copied(),
            }),
        };

        component.into()
    }
}

#[derive(Serialize)]
struct UnorderedListProps {
    size: Option<TextSize>,
}
