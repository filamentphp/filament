use serde_json::json;

use super::{Component, CustomComponent};
use crate::props::{Prop, Props};
use crate::{Context, Width};

/// Centers a schema horizontally and vertically in the available space.
#[derive(Clone, Debug)]
pub struct Center {
    component: CustomComponent,
    max_width: Option<Prop<Width>>,
}

crate::component_builders!(Center);

impl Center {
    /// Creates a centered schema with no width limit.
    #[must_use]
    pub fn new() -> Self {
        Self {
            component: CustomComponent::new("center", ()),
            max_width: None,
        }
    }

    /// Limits the schema's width to a fixed width, a closure's result or an expression.
    #[must_use]
    pub fn max_width(mut self, width: impl Into<Prop<Width>>) -> Self {
        self.max_width = Some(width.into());
        self
    }

    /// Removes the width limit.
    #[must_use]
    pub fn without_max_width(mut self) -> Self {
        self.max_width = None;
        self
    }
}

impl Default for Center {
    fn default() -> Self {
        Self::new()
    }
}

impl From<Center> for Component {
    fn from(center: Center) -> Self {
        let Center {
            mut component,
            max_width,
        } = center;
        component.supports_local_items = max_width.as_ref().is_none_or(Prop::is_local);

        let Some(width) = max_width else {
            return component.into();
        };
        if let Some(value) = width.value() {
            return component.props(json!({ "maxWidth": value })).into();
        }

        component
            .props(move |context: Context| {
                let width = width.clone();
                async move { Props::new().prop("maxWidth", &width, &context).await }
            })
            .into()
    }
}
