use serde_json::json;

use super::{Component, CustomComponent};
use crate::Context;
use crate::props::{Prop, Props, non_empty};

/// Groups components under a label, with a border and two columns by default.
#[derive(Clone, Debug)]
pub struct Fieldset {
    component: CustomComponent,
    label: Prop<String>,
    contained: Prop<bool>,
}

crate::component_builders!(Fieldset);

impl Fieldset {
    /// Creates a fieldset with text, a closure or an expression for its label.
    /// An empty label clears the text.
    #[must_use]
    pub fn new(label: impl Into<Prop<String>>) -> Self {
        Self {
            component: CustomComponent::new("fieldset", ()).columns(2),
            label: label.into(),
            contained: Prop::fixed(true),
        }
    }

    /// Replaces the label with text, a closure or an expression. Empty text clears it.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.label = label.into();
        self
    }

    /// Sets whether the fieldset has a border: a flag, a closure or an expression.
    #[must_use]
    pub fn contained(mut self, contained: impl Into<Prop<bool>>) -> Self {
        self.contained = contained.into();
        self
    }
}

impl From<Fieldset> for Component {
    fn from(fieldset: Fieldset) -> Self {
        let Fieldset {
            mut component,
            label,
            contained,
        } = fieldset;
        component.supports_local_items = label.is_local() && contained.is_local();

        if let (Some(label), Some(contained)) = (label.value(), contained.value()) {
            let mut props = json!({ "label": non_empty(label.clone()) });
            if !contained {
                props["contained"] = json!(false);
            }
            return component.props(props).into();
        }

        component
            .props(move |context: Context| {
                let label = label.clone();
                let contained = contained.clone();
                async move {
                    let props = Props::new()
                        .prop_map("label", &label, &context, non_empty)
                        .await?;
                    if contained.value() == Some(&true) {
                        return Ok(props);
                    }
                    props.prop("contained", &contained, &context).await
                }
            })
            .into()
    }
}
