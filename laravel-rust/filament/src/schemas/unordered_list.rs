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
    /// Creates a list of these items: a tuple, an array or a vector of components, where text
    /// such as `"Tables"` becomes a [`Text`](super::Text), or a closure that works them out from
    /// the [`Context`], as [`Self::schema`] takes.
    #[must_use]
    pub fn new<Kind>(items: impl Into<super::ComponentSchema<Kind>>) -> Self {
        Self {
            component: CustomComponent::new("unordered-list", ()).schema(items),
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
