use std::collections::BTreeMap;
use std::sync::Arc;

use serde_json::Value;

use super::{Action, ParentForm};
use crate::props::{Prop, Props, default_label};
use crate::schemas::{
    Component, CustomComponent, Dropdown, DropdownConfiguration, NodeProps, Responsive, Span,
    Triggers,
};
use crate::{Color, Context};

/// An action or group in an action group, a table row or the default modal footer.
#[derive(Clone, Debug)]
pub struct ActionGroupItem(Item);

#[derive(Clone, Debug)]
enum Item {
    Action(Box<Action>),
    Group(Component),
}

impl ActionGroupItem {
    #[cfg(feature = "database")]
    pub(crate) fn link_to_create_page(&mut self, resource: &Arc<()>, url: &Prop<String>) {
        if let Item::Action(action) = &mut self.0 {
            action.link_to_create_page(resource, url);
        }
    }

    pub(crate) fn into_component(self) -> Component {
        self.into_component_with(std::convert::identity)
    }

    pub(crate) fn into_component_with(self, configure: impl FnOnce(Action) -> Action) -> Component {
        match self.0 {
            Item::Action(action) => configure(*action).into(),
            Item::Group(group) => group,
        }
    }
}

impl From<Action> for ActionGroupItem {
    fn from(action: Action) -> Self {
        Self(Item::Action(Box::new(action)))
    }
}

impl From<ActionGroup> for ActionGroupItem {
    fn from(group: ActionGroup) -> Self {
        Self(Item::Group(group.into()))
    }
}

/// A named dropdown or row of actions.
#[derive(Clone, Debug)]
pub struct ActionGroup {
    component: CustomComponent,
    triggers: Box<Triggers>,
    settings: Box<GroupSettings>,
    button_group: bool,
    has_dropdown: bool,
    dropdown: Box<Dropdown>,
}

crate::schemas::optional_settings!(ActionGroup, GroupSettings,
    /// Sets the group's accessible label.
    label: String => "label",
    /// Sets the trigger icon.
    icon: String => "icon",
    /// Sets the trigger color.
    color: Color => "color",
);

super::trigger_methods!(ActionGroup);
crate::component_builders!(@scope ActionGroup);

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
            triggers: Box::default(),
            settings: Box::default(),
            button_group: false,
            has_dropdown: true,
            dropdown: Box::default(),
        }
        .parent_form(true)
        .label(label)
    }

    /// Restores the trigger's default color.
    #[must_use]
    pub fn without_color(mut self) -> Self {
        self.settings.color = None;
        self
    }

    /// Selects one local form for the whole modal footer group, or `false` to stay independent.
    #[must_use]
    pub fn parent_form(mut self, form: impl Into<ParentForm>) -> Self {
        self.component.action_node().parent_form = Some(form.into());
        self
    }

    /// Lists the actions as adjacent buttons with their own triggers, instead of in a
    /// dropdown.
    #[must_use]
    pub fn button_group(mut self, enabled: bool) -> Self {
        self.button_group = enabled;
        self
    }

    /// Pass a [`Dropdown`] to replace the dropdown, or a closure such as
    /// `|dropdown: Dropdown| dropdown.width(Width::ExtraSmall)` to customize the current one.
    /// Each closure runs once, immediately. Either restores a dropdown that
    /// [`without_dropdown()`](Self::without_dropdown) removed.
    #[must_use]
    pub fn dropdown(mut self, dropdown: impl DropdownConfiguration) -> Self {
        *self.dropdown = dropdown.configure(std::mem::take(&mut *self.dropdown));
        self.has_dropdown = true;
        self
    }

    /// Shows the actions without a dropdown: inside another group's dropdown, as a section
    /// between dividers, or otherwise listed with their own triggers.
    #[must_use]
    pub fn without_dropdown(mut self) -> Self {
        self.has_dropdown = false;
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
                .map(|item| item.into().into_component())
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

    /// Sets whether the group grows inside a flex layout. Groups keep their natural width by
    /// default.
    #[must_use]
    pub fn grow(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.component = self.component.grow(condition);
        self
    }

    /// Restores the default, so the group keeps its natural width inside a flex layout.
    #[must_use]
    pub fn without_grow(mut self) -> Self {
        self.component = self.component.without_grow();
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
        // Actions in a dropdown, or listed in place of one, are always drawn as its items, as
        // in Classic.
        group.component.action_node().menu = Some(!group.button_group && group.has_dropdown);
        let (button_group, has_dropdown) = (group.button_group, group.has_dropdown);
        let settings = Arc::new((group.triggers, group.settings, group.dropdown));
        group
            .component
            .props(move |context: Context| {
                let settings = Arc::clone(&settings);
                async move {
                    let (triggers, group, dropdown) = &*settings;
                    let (mut props, _) = triggers.render(Props::new(), &context, true).await?;
                    props = group.render(props, &context).await?;
                    if button_group {
                        props = props.insert("buttonGroup", true);
                    }
                    if !has_dropdown {
                        props = props.insert("dropdown", false);
                    }
                    dropdown.render(props, &context).await
                }
            })
            .into()
    }
}
