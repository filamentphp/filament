use std::fmt;
use std::future::Future;
use std::marker::PhantomData;
use std::sync::Arc;

use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

use super::{Component, ComponentSchema, Inner, Method, Schema, Surface};
use crate::actions::{Action, ActionGroupItem};
use crate::expression::Operand;
use crate::props::{Prop, Props, non_empty};
use crate::{Alignment, Color, Context, SlideOverPosition, Width};

/// A replacement or one-time customization passed to [`Action::modal`].
pub trait ModalConfiguration {
    /// Returns the new modal.
    fn configure(self, current: Option<Modal>) -> Modal;
}

impl ModalConfiguration for Modal {
    fn configure(self, _: Option<Modal>) -> Modal {
        self
    }
}

impl<F: FnOnce(Modal) -> Modal> ModalConfiguration for F {
    fn configure(self, current: Option<Modal>) -> Modal {
        self(current.unwrap_or_default())
    }
}

/// A customization, removal or reset passed to [`Form::submit_action`](crate::forms::Form::submit_action),
/// [`Modal::submit_action`] or [`Modal::cancel_action`].
///
/// Pass a closure that receives the fresh default action and returns it or a replacement,
/// `false` to remove the action, or `true` to restore the default. `Kind` is inferred.
pub struct FooterAction<Kind>(pub(crate) DefaultAction, PhantomData<fn() -> Kind>);

impl<Kind> fmt::Debug for FooterAction<Kind> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        self.0.fmt(formatter)
    }
}

impl From<bool> for FooterAction<bool> {
    fn from(enabled: bool) -> Self {
        Self(
            if enabled {
                DefaultAction::Default
            } else {
                DefaultAction::Removed
            },
            PhantomData,
        )
    }
}

impl<F: Fn(Action) -> Action + Send + Sync + 'static> From<F> for FooterAction<Action> {
    fn from(customize: F) -> Self {
        Self(DefaultAction::Customized(Arc::new(customize)), PhantomData)
    }
}

#[derive(Clone)]
pub(crate) enum DefaultAction {
    Default,
    Removed,
    Customized(Arc<dyn Fn(Action) -> Action + Send + Sync>),
}

impl DefaultAction {
    pub(crate) fn resolve(&self, key: &'static str, action: Action) -> Option<Action> {
        match self {
            Self::Default => Some(action),
            Self::Removed => None,
            Self::Customized(customize) => Some(customize(action).key(key)),
        }
    }
}

impl fmt::Debug for DefaultAction {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Default => formatter.write_str("Default"),
            Self::Removed => formatter.write_str("Removed"),
            Self::Customized(_) => formatter.debug_struct("Customized").finish_non_exhaustive(),
        }
    }
}

/// A separately mounted modal or slideover. Explicit forms each own an isolated draft.
#[derive(Clone, Debug)]
pub struct Modal {
    pub(crate) surface: Surface,
    pub(crate) operation: bool,
    pub(crate) heading: Option<Prop<String>>,
    pub(crate) default_submit_color: Option<Color>,
    description: Prop<String>,
    pub(super) submit_action_label: Option<Prop<String>>,
    cancel_action_label: Option<Prop<String>>,
    submit_action: DefaultAction,
    cancel_action: DefaultAction,
    extra_footer_actions: Vec<Component>,
    settings: Box<ModalSettings>,
}

crate::schemas::optional_settings!(Modal, ModalSettings,
    /// Opens a slide-over instead of a centered dialog.
    slide_over: bool => "slideOver",
    /// Sets the dialog width.
    width: Width => "width",
    /// Aligns the dialog content.
    alignment: Alignment => "alignment",
    /// Chooses the slide-over edge.
    slide_over_position: SlideOverPosition => "slideOverPosition",
    /// Keeps the header visible while scrolling.
    sticky_header: bool => "stickyHeader",
    /// Keeps the footer visible while scrolling.
    sticky_footer: bool => "stickyFooter",
    /// Shows the close button.
    close_button: bool => "closeButton",
    /// Allows dismissal by clicking outside the dialog.
    close_by_clicking_away: bool => "closeByClickingAway",
    /// Allows dismissal with Escape.
    close_by_escaping: bool => "closeByEscaping",
    /// Automatically focuses the first input.
    autofocus: bool => "autofocus",
    /// Sets the dialog icon.
    icon: Option<String> => "icon",
    /// Sets the text above the heading.
    eyebrow: Option<String> => "eyebrow",
);

impl Modal {
    /// Creates a centered modal with a default footer.
    #[must_use]
    pub fn new() -> Self {
        Self {
            surface: Surface::default(),
            operation: false,
            heading: None,
            default_submit_color: None,
            description: "".into(),
            submit_action_label: None,
            cancel_action_label: None,
            submit_action: DefaultAction::Default,
            cancel_action: DefaultAction::Default,
            extra_footer_actions: Vec::new(),
            settings: Box::default(),
        }
    }

    /// Changes the instance key, invalidating earlier mounts.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        self.surface.key = Some(key.into());
        self
    }

    /// Sets the dialog heading. Defaults to the opening action's label.
    #[must_use]
    pub fn heading(mut self, heading: impl Into<Prop<String>>) -> Self {
        self.heading = Some(heading.into());
        self
    }

    /// Sets supporting text. An empty string clears it.
    #[must_use]
    pub fn description(mut self, description: impl Into<Prop<String>>) -> Self {
        self.description = description.into();
        self
    }

    /// Sets the default footer's submit action label.
    #[must_use]
    pub fn submit_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.submit_action_label = Some(label.into());
        self
    }

    /// Sets the default footer's dismissal label.
    #[must_use]
    pub fn cancel_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.cancel_action_label = Some(label.into());
        self
    }

    /// Replaces the body. A callback runs in the owner's read-only context.
    #[must_use]
    pub fn schema<Kind>(mut self, schema: impl Into<ComponentSchema<Kind>>) -> Self {
        self.surface.schema = schema.into().0;
        self
    }

    /// Customizes the default submit action with a closure, removes it with `false`, or
    /// restores the default with `true`.
    #[must_use]
    pub fn submit_action<Kind>(mut self, action: impl Into<FooterAction<Kind>>) -> Self {
        self.submit_action = action.into().0;
        self
    }

    /// Customizes the default cancel action with a closure, removes it with `false`, or
    /// restores the default with `true`.
    #[must_use]
    pub fn cancel_action<Kind>(mut self, action: impl Into<FooterAction<Kind>>) -> Self {
        self.cancel_action = action.into().0;
        self
    }

    /// Replaces the actions and groups between cancel and submit in the default footer.
    #[must_use]
    pub fn extra_footer_actions(
        mut self,
        actions: impl IntoIterator<Item = impl Into<ActionGroupItem>>,
    ) -> Self {
        self.extra_footer_actions = actions
            .into_iter()
            .map(|item| item.into().into_component())
            .collect();
        self
    }

    /// Replaces the default footer with a fixed schema.
    #[must_use]
    pub fn footer_actions(mut self, schema: impl Into<Schema>) -> Self {
        self.surface.footer = Some(schema.into());
        self
    }

    /// Prepares the content on opening instead of serializing it with its owner.
    #[must_use]
    pub fn lazy(mut self, lazy: bool) -> Self {
        self.surface.lazy = Some(lazy);
        self
    }

    /// Closes on successful submission by default. With [`Modal::apply_using`],
    /// only the named form can close the modal on submission.
    #[must_use]
    pub fn close_after_submit(mut self, close: bool) -> Self {
        self.surface.close = close;
        self
    }

    /// Whether to ask before closing or navigation discards unsaved edits. Until set, the modal
    /// follows [`Panel::unsaved_changes_alerts`](crate::Panel::unsaved_changes_alerts) for
    /// navigation only.
    #[must_use]
    pub fn unsaved_changes_alert(mut self, confirm: bool) -> Self {
        self.surface.discard = Some(confirm);
        self
    }

    /// Replaces the opening bindings of one local form, by editable field path. Other forms
    /// keep theirs.
    #[must_use]
    pub fn fill(
        mut self,
        form: impl Into<String>,
        fields: impl IntoIterator<Item = (impl Into<String>, impl Into<Operand>)>,
    ) -> Self {
        let fields = fields
            .into_iter()
            .map(|(path, value)| (path.into(), value.into()))
            .collect();
        self.surface.fill.insert(form.into(), fields);
        self
    }

    /// Hands validated input to the immediate owner after the named form succeeds.
    /// Read its handler's result with [`Context::submit_result`].
    #[must_use]
    pub fn apply_using<T, R, F, Fut>(mut self, form: impl Into<String>, apply: F) -> Self
    where
        T: DeserializeOwned,
        R: Serialize,
        F: Fn(Context, T) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        self.surface.apply = Some((form.into(), Method::write(apply)));
        self
    }

    fn has_submit(&self) -> bool {
        self.operation || self.surface.apply.is_some()
    }

    pub(crate) fn submit_label(&self) -> &'static str {
        if self.surface.apply.is_some() {
            "filament-actions::modal.actions.submit.label"
        } else {
            "filament-actions::modal.actions.confirm.label"
        }
    }

    fn cancel_label(&self) -> &'static str {
        if self.has_submit() {
            "filament-actions::modal.actions.cancel.label"
        } else {
            "filament-actions::view.single.modal.actions.close.label"
        }
    }

    pub(crate) fn validate_footer(&self) -> laravel::Result<()> {
        if self.surface.footer.is_none()
            && self
                .extra_footer_actions
                .iter()
                .any(|action| matches!(&*action.0, Inner::Node(node) if node.key.as_deref() == Some("submit")))
        {
            return Err(laravel::Error::msg(
                "the default footer reserves the submit key for its primary action",
            ));
        }
        Ok(())
    }

    #[cfg(feature = "database")]
    pub(crate) fn with_submit_defaults(
        &mut self,
        label: impl Into<Prop<String>>,
        another: Option<Action>,
    ) {
        self.submit_action_label.get_or_insert_with(|| label.into());
        if let Some(another) = another {
            self.extra_footer_actions.push(another.into());
        }
    }

    #[cfg(feature = "database")]
    pub(crate) fn with_default_width(&mut self, width: impl Into<Prop<Width>>) {
        self.settings.width.get_or_insert_with(|| width.into());
    }

    #[cfg(feature = "database")]
    pub(crate) fn with_default_description(&mut self, description: Prop<String>) {
        if self.description.value().is_some_and(String::is_empty) {
            self.description = description;
        }
    }

    pub(crate) fn with_default_heading(&mut self, heading: &Prop<String>) {
        if self.heading.is_none() {
            self.heading = Some(heading.clone());
        }
    }

    #[cfg(feature = "database")]
    pub(crate) fn with_default_extra_footer_action(&mut self, action: Option<Component>) {
        if self.surface.footer.is_none() && self.extra_footer_actions.is_empty() {
            self.extra_footer_actions.extend(action);
        }
    }

    pub(crate) fn footer_schema(&self) -> Schema {
        if let Some(footer) = &self.surface.footer {
            return footer.clone();
        }
        let cancel = Action::modal_button("cancel", self.cancel_label()).close();
        let cancel = self.cancel_action.resolve("cancel", cancel);
        let submit = if self.has_submit() {
            let mut submit = Action::modal_button("submit", self.submit_label()).submit();
            if let Some(color) = &self.default_submit_color {
                submit = submit.color(color.clone());
            }
            self.submit_action.resolve("submit", submit)
        } else {
            None
        };
        Schema::new(
            submit
                .into_iter()
                .map(Component::from)
                .chain(self.extra_footer_actions.iter().cloned())
                .chain(cancel.map(Component::from))
                .collect::<Vec<_>>(),
        )
    }

    // A timeline confirmation uses only the dialog text, never the original form or footer.
    pub(crate) async fn presentation(
        &self,
        context: &Context,
        run_label: Option<&str>,
    ) -> laravel::Result<Props> {
        let confirmation = Prop::translated("filament-actions::modal.confirmation");
        let description = if (self.operation || run_label.is_some())
            && self.description.value().is_some_and(String::is_empty)
        {
            &confirmation
        } else {
            &self.description
        };
        let mut props = Props::new()
            .prop_map("description", description, context, non_empty)
            .await?;
        for (name, setting, default) in [
            (
                "heading",
                &self.heading,
                run_label.map_or_else(
                    || crate::localization::get("filament::components/modal.details"),
                    str::to_owned,
                ),
            ),
            (
                "submitActionLabel",
                &self.submit_action_label,
                run_label.map_or_else(
                    || crate::localization::get(self.submit_label()),
                    str::to_owned,
                ),
            ),
            (
                "cancelActionLabel",
                &self.cancel_action_label,
                if run_label.is_some() {
                    crate::localization::get("filament-actions::modal.actions.cancel.label")
                } else {
                    crate::localization::get(self.cancel_label())
                },
            ),
        ] {
            props = match setting {
                Some(setting) => props.prop(name, setting, context).await?,
                None => props.insert(name, default),
            };
        }
        Ok(props)
    }

    pub(crate) async fn props(&self, context: &Context) -> laravel::Result<Props> {
        let props = self.presentation(context, None).await?;
        self.settings.render(props, context).await
    }

    pub(crate) async fn definition(&self, name: &str, context: &Context) -> laravel::Result<Value> {
        let surface = &self.surface;
        let props = self.props(context).await?;
        let mut definition = json!({
            "props":props.values, "expressions":props.expressions,
            "key":surface.key.as_deref().unwrap_or(name), "applyForm":surface.apply.as_ref().map(|(key,_)| key),
            "action":self.operation, "defaultFooter":surface.footer.is_none(), "closeAfterSubmit":surface.close
        });
        if let Some(discard) = surface.discard {
            definition["unsavedChangesAlert"] = discard.into();
        }
        if !surface.lazy.unwrap_or_else(|| surface.has_body()) {
            definition["content"] = surface
                .prepare(
                    &context.with_arguments(Map::new()),
                    name,
                    self.footer_schema(),
                )
                .await?;
        }
        Ok(definition)
    }
}

impl Default for Modal {
    fn default() -> Self {
        Self::new()
    }
}
