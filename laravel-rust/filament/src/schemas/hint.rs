use std::future::Future;

use serde_json::json;

use super::{Component, ComponentSchema, CustomComponent};
use crate::actions::ActionGroupItem;
use crate::props::{Prop, Props, non_empty};
use crate::{Color, Context, Schema};

/// What a field's or an entry's `hint_action()` takes: an [`Action`](crate::actions::Action)
/// or an [`ActionGroup`](crate::actions::ActionGroup), or a closure that works one out from the
/// component's [`Context`] each time it renders. `Kind` is inferred.
pub trait IntoHintAction<Kind> {
    #[doc(hidden)]
    fn into_hint_action(self) -> Prop<Schema>;
}

impl<Item: Into<ActionGroupItem>> IntoHintAction<()> for Item {
    fn into_hint_action(self) -> Prop<Schema> {
        Prop::fixed(Schema::new([self.into().into_component()]))
    }
}

impl<Callback, CallbackFuture, Item> IntoHintAction<(CallbackFuture, Item)> for Callback
where
    Callback: Fn(Context) -> CallbackFuture + Send + Sync + 'static,
    CallbackFuture: Future<Output = laravel::Result<Item>> + Send + 'static,
    Item: Into<ActionGroupItem>,
{
    fn into_hint_action(self) -> Prop<Schema> {
        Prop::from(move |context| {
            let future = self(context);
            async move {
                future
                    .await
                    .map(|item| Schema::new([item.into().into_component()]))
            }
        })
    }
}

/// The hint beside a field's or an entry's label: its text, icon, tooltip, color and actions,
/// each sent only when it's set.
#[doc(hidden)]
#[derive(Clone, Debug, Default)]
#[non_exhaustive]
pub struct Hint {
    #[doc(hidden)]
    pub text: Option<Prop<String>>,
    #[doc(hidden)]
    pub icon: Option<Prop<Option<String>>>,
    #[doc(hidden)]
    pub icon_tooltip: Option<Prop<String>>,
    #[doc(hidden)]
    pub color: Option<Prop<Color>>,
    /// The actions given to `hint_action()` and `hint_actions()`, in order.
    pub(crate) actions: Vec<Prop<Schema>>,
}

impl Hint {
    /// Adds to the actions shown beside the hint.
    #[doc(hidden)]
    pub fn add_actions(&mut self, actions: Prop<Schema>) {
        self.actions.push(actions);
    }

    /// Sets the icon that `hint_icon()` takes.
    #[doc(hidden)]
    pub fn set_icon(&mut self, icon: Prop<String>) {
        self.icon = Some(icon.optional());
    }

    /// Adds the actions that `hint_actions()` takes.
    #[doc(hidden)]
    pub fn add_schema<Kind>(&mut self, actions: ComponentSchema<Kind>) {
        self.actions.push(actions.0);
    }

    /// Whether the browser can render the hint without application callbacks.
    pub(crate) fn is_local(&self) -> bool {
        self.actions.is_empty()
            && [&self.text, &self.icon_tooltip]
                .into_iter()
                .flatten()
                .all(Prop::is_local)
            && self.icon.as_ref().is_none_or(Prop::is_local)
            && self.color.as_ref().is_none_or(Prop::is_local)
    }

    /// `props` with the hint's settings for the state in `context`.
    pub(crate) async fn props(
        &self,
        mut props: Props,
        context: &Context,
    ) -> laravel::Result<Props> {
        if let Some(text) = &self.text {
            props = props.prop_map("hint", text, context, non_empty).await?;
        }
        if let Some(icon) = &self.icon {
            props = props.prop("hintIcon", icon, context).await?;
        }
        if let Some(tooltip) = &self.icon_tooltip {
            props = props
                .prop_map("hintIconTooltip", tooltip, context, non_empty)
                .await?;
        }
        if let Some(color) = &self.color {
            props = props.prop("hintColor", color, context).await?;
        }

        Ok(props)
    }

    /// The hint actions in registration order.
    pub(crate) fn actions_slot(&self, key: String) -> Option<Component> {
        actions_slot("hintActions", key, &self.actions, false)
    }
}

pub(crate) fn actions_slot(
    name: &str,
    key: String,
    registrations: &[Prop<Schema>],
    static_only: bool,
) -> Option<Component> {
    if registrations.is_empty() {
        return None;
    }

    let mut slot = CustomComponent::new("slot", json!({ "slot": name }))
        .key(key)
        .small_action_triggers(name);
    slot.schema = action_schema(registrations);
    if static_only && slot.schema.value().is_none() {
        // Startup walks fixed children alongside the dynamic schema: check their keys,
        // but defer partial render targets that a callback may supply.
        slot.slots = registrations
            .iter()
            .filter_map(Prop::value)
            .flat_map(|schema| schema.components.iter().cloned())
            .collect();
    }

    Some(slot.into())
}

pub(super) fn action_schema(registrations: &[Prop<Schema>]) -> Prop<Schema> {
    let fixed: Option<Vec<Component>> = registrations
        .iter()
        .map(|actions| actions.value().map(|schema| schema.components.to_vec()))
        .collect::<Option<Vec<_>>>()
        .map(|actions| actions.concat());
    if let Some(actions) = fixed {
        Prop::fixed(Schema::new(actions))
    } else {
        let registrations = registrations.to_vec();
        Prop::from(move |context: Context| {
            let registrations = registrations.clone();
            async move {
                let mut actions = Vec::new();
                for registration in &registrations {
                    actions.extend(
                        registration
                            .resolve(&context)
                            .await?
                            .components
                            .iter()
                            .cloned(),
                    );
                }
                Ok(Schema::new(actions))
            }
        })
    }
}
