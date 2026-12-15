use std::collections::BTreeMap;
use std::sync::Arc;

use serde_json::Value;

use super::{Action, ParentForm};
use crate::props::{Prop, Props, default_label};
use crate::schemas::{Component, CustomComponent, NodeProps, Responsive, Span};
use crate::{Color, Context};

/// An action or group in an action group or the default modal footer.
#[derive(Clone, Debug)]
pub struct ActionGroupItem(pub(crate) Component);

impl From<Action> for ActionGroupItem {
    fn from(action: Action) -> Self {
        Self(action.into())
    }
}

impl From<ActionGroup> for ActionGroupItem {
    fn from(group: ActionGroup) -> Self {
        Self(group.into())
    }
}

/// A named dropdown or row of actions.
#[derive(Clone, Debug)]
pub struct ActionGroup {
    component: CustomComponent,
    settings: GroupSettings,
}

crate::schemas::optional_settings!(ActionGroup, GroupSettings,
    /// Sets the group's accessible label.
    label: String => "label",
    /// Displays adjacent buttons instead of a dropdown.
    button_group: bool => "buttonGroup",
    /// Sets the trigger icon.
    icon: String => "icon",
    /// Sets the trigger color.
    color: Color => "color",
);

impl ActionGroup {
    /// Creates a dropdown with a label inferred from its key.
    #[must_use]
    pub fn new(name: impl Into<String>) -> Self {
        let name = name.into();
        let label = default_label(&name);
        Self {
            component: CustomComponent::new("action-group", ())
                .key(name)
                .with_action_behavior(),
            settings: GroupSettings::default(),
        }
        .parent_form(true)
        .label(label)
    }

    /// Selects one local form for the whole modal footer group, or `false` to stay independent.
    #[must_use]
    pub fn parent_form(mut self, form: impl Into<ParentForm>) -> Self {
        self.component.parent_form = Some(form.into());
        self
    }

    /// Replaces the group's actions and nested groups.
    #[must_use]
    pub fn actions(
        mut self,
        actions: impl IntoIterator<Item = impl Into<ActionGroupItem>>,
    ) -> Self {
        self.component = self.component.schema(
            actions
                .into_iter()
                .map(|item| item.into().0)
                .collect::<Vec<_>>(),
        );
        self
    }

    /// Sets the span in the surrounding schema.
    #[must_use]
    pub fn column_span(mut self, span: impl Into<Responsive<Span>>) -> Self {
        self.component = self.component.column_span(span);
        self
    }

    /// Spans the whole row.
    #[must_use]
    pub fn column_span_full(mut self) -> Self {
        self.component = self.component.column_span_full();
        self
    }

    /// Sets HTML attributes for the group's trigger, replacing those set before, as
    /// [`CustomComponent::extra_attributes`] takes them.
    #[must_use]
    pub fn extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.component = self.component.extra_attributes(attributes);
        self
    }

    /// Adds HTML attributes for the group's trigger to those set before, as
    /// [`CustomComponent::merge_extra_attributes`] does.
    #[must_use]
    pub fn merge_extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.component = self.component.merge_extra_attributes(attributes);
        self
    }

    /// Hides the group and prevents dispatch of its children.
    #[must_use]
    pub fn hidden(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.component = self.component.hidden(hidden);
        self
    }

    /// Shows the group when true.
    #[must_use]
    pub fn visible(mut self, visible: impl Into<Prop<bool>>) -> Self {
        self.component = self.component.visible(visible);
        self
    }

    /// Disables the group and its children.
    #[must_use]
    pub fn disabled(mut self, disabled: impl Into<Prop<bool>>) -> Self {
        self.component = self.component.disabled(disabled);
        self
    }
}

impl From<ActionGroup> for Component {
    fn from(mut group: ActionGroup) -> Self {
        if group.component.key.as_deref().is_none_or(str::is_empty) {
            group.component.props = NodeProps::Invalid("an action group needs a key");
            return group.component.into();
        }
        let settings = Arc::new(group.settings);
        group
            .component
            .props(move |context: Context| {
                let settings = Arc::clone(&settings);
                async move { settings.render(Props::new(), &context).await }
            })
            .into()
    }
}
