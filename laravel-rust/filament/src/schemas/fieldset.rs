use serde_json::json;

use super::text::{Content, TextContent};
use super::{Component, CustomComponent};
use crate::Context;
use crate::props::{Prop, Props, non_empty};

/// Groups components under a label, with a border and two columns by default.
#[derive(Clone, Debug)]
pub struct Fieldset {
    component: CustomComponent,
    label: Content,
    contained: Prop<bool>,
    hidden_label: Prop<bool>,
    marked_as_required: Prop<bool>,
}

crate::component_builders!(Fieldset);

impl Fieldset {
    /// Creates a fieldset with plain text, HTML, a closure or a string expression for its label.
    /// An empty label clears the text.
    #[must_use]
    pub fn new<Kind>(label: impl Into<TextContent<Kind>>) -> Self {
        Self {
            component: CustomComponent::new("fieldset", ()).columns(2),
            label: label.into().0,
            contained: Prop::fixed(true),
            hidden_label: Prop::fixed(false),
            marked_as_required: Prop::fixed(false),
        }
    }

    /// Replaces the label with plain text, HTML, a closure or a string expression. Empty text clears it.
    #[must_use]
    pub fn label<Kind>(mut self, label: impl Into<TextContent<Kind>>) -> Self {
        self.label = label.into().0;
        self
    }

    /// Sets whether the fieldset has a border: a flag, a closure or an expression.
    #[must_use]
    pub fn contained(mut self, contained: impl Into<Prop<bool>>) -> Self {
        self.contained = contained.into();
        self
    }

    /// Visually hides the legend without removing its accessible name.
    #[must_use]
    pub fn hidden_label(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.hidden_label = hidden.into();
        self
    }

    /// Marks the legend as required without changing child validation.
    #[must_use]
    pub fn mark_as_required(mut self, marked: impl Into<Prop<bool>>) -> Self {
        self.marked_as_required = marked.into();
        self
    }
}

impl From<Fieldset> for Component {
    fn from(fieldset: Fieldset) -> Self {
        let Fieldset {
            mut component,
            label,
            contained,
            hidden_label,
            marked_as_required,
        } = fieldset;
        component.supports_local_items = match &label {
            Content::Plain(label) => label.is_local(),
            Content::Html(label) => label.is_local(),
        } && contained.is_local()
            && hidden_label.is_local()
            && marked_as_required.is_local();

        let fixed_label = match &label {
            Content::Plain(label) => label.value().map(|label| json!(non_empty(label.clone()))),
            Content::Html(label) => label.value().map(|label| json!(label)),
        };
        if let (Some(label), Some(contained), Some(hidden_label), Some(marked_as_required)) = (
            fixed_label,
            contained.value(),
            hidden_label.value(),
            marked_as_required.value(),
        ) {
            let mut props = json!({ "label": label });
            if !contained {
                props["contained"] = json!(false);
            }
            if *hidden_label {
                props["hiddenLabel"] = json!(true);
            }
            if *marked_as_required {
                props["markedAsRequired"] = json!(true);
            }
            return component.props(props).into();
        }

        component
            .props(move |context: Context| {
                let label = label.clone();
                let contained = contained.clone();
                let hidden_label = hidden_label.clone();
                let marked_as_required = marked_as_required.clone();
                async move {
                    let mut props = match &label {
                        Content::Plain(label) => {
                            Props::new()
                                .prop_map("label", label, &context, non_empty)
                                .await?
                        }
                        Content::Html(label) => Props::new().prop("label", label, &context).await?,
                    };
                    for (name, setting, default) in [
                        ("contained", &contained, true),
                        ("hiddenLabel", &hidden_label, false),
                        ("markedAsRequired", &marked_as_required, false),
                    ] {
                        if setting.value() != Some(&default) {
                            props = props.prop(name, setting, &context).await?;
                        }
                    }
                    Ok(props)
                }
            })
            .into()
    }
}
