use std::fmt;
use std::future::Future;
use std::marker::PhantomData;
use std::sync::Arc;

use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use super::{Action, ActionGroupItem};
use crate::expression::Operand;
use crate::props::{Prop, Props, non_empty};
use crate::schemas::Surface;
use crate::schemas::{Component, ComponentSchema, Inner, Method, Schema};
use crate::{Alignment, Context, SlideOverPosition};

/// The maximum width of a modal.
#[derive(Clone, Copy, Debug, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum ModalWidth {
    /// Small.
    Sm,
    /// Medium.
    Md,
    /// Large.
    Lg,
    /// Extra large.
    Xl,
    /// Double extra large.
    #[serde(rename = "2xl")]
    TwoXl,
    /// Quadruple extra large.
    #[serde(rename = "4xl")]
    FourXl,
    /// Full width.
    Full,
}

impl From<ModalWidth> for Prop<ModalWidth> {
    fn from(width: ModalWidth) -> Self {
        Self::fixed(width)
    }
}

/// A replacement, removal or one-time customization passed to [`Action::modal`].
pub trait ModalConfiguration {
    /// Returns the new modal, or `None` to clear the current one.
    fn configure(self, current: Option<Modal>) -> Option<Modal>;
}

impl ModalConfiguration for Modal {
    fn configure(self, _: Option<Modal>) -> Option<Modal> {
        Some(self)
    }
}

impl ModalConfiguration for Option<Modal> {
    fn configure(self, _: Option<Modal>) -> Option<Modal> {
        self
    }
}

impl<F: FnOnce(Modal) -> Modal> ModalConfiguration for F {
    fn configure(self, current: Option<Modal>) -> Option<Modal> {
        Some(self(current.unwrap_or_default()))
    }
}

/// A customization, removal or reset passed to [`Modal::submit_action`] and
/// [`Modal::cancel_action`].
///
/// Pass a closure that receives the fresh default action and returns it or a replacement,
/// `false` to remove the action, or `true` to restore the default. `Kind` is inferred.
pub struct FooterAction<Kind>(DefaultAction, PhantomData<fn() -> Kind>);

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
enum DefaultAction {
    Default,
    Removed,
    Customized(Arc<dyn Fn(Action) -> Action + Send + Sync>),
}

impl DefaultAction {
    fn resolve(&self, key: &'static str, action: Action) -> Option<Action> {
        match self {
            Self::Default => Some(action),
            Self::Removed => None,
            Self::Customized(customize) => Some(customize(action).footer_key(key)),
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
    description: Prop<String>,
    submit_action_label: Option<Prop<String>>,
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
    width: ModalWidth => "width",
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
        self.extra_footer_actions = actions.into_iter().map(|item| item.into().0).collect();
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

    /// Asks before discarding unsaved edits.
    #[must_use]
    pub fn unsaved_changes_alert(mut self, confirm: bool) -> Self {
        self.surface.discard = confirm;
        self
    }

    /// Replaces all opening bindings by local form key, then editable field path.
    #[must_use]
    pub fn fill(
        mut self,
        forms: impl IntoIterator<
            Item = (
                impl Into<String>,
                impl IntoIterator<Item = (impl Into<String>, impl Into<Operand>)>,
            ),
        >,
    ) -> Self {
        self.surface.fill = forms
            .into_iter()
            .map(|(key, fields)| {
                (
                    key.into(),
                    fields
                        .into_iter()
                        .map(|(path, value)| (path.into(), value.into()))
                        .collect(),
                )
            })
            .collect();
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

    fn submit_label(&self) -> &'static str {
        if self.surface.apply.is_some() {
            "Submit"
        } else {
            "Confirm"
        }
    }

    fn cancel_label(&self) -> &'static str {
        if self.has_submit() { "Cancel" } else { "Close" }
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

    pub(crate) fn with_default_heading(&mut self, heading: &Prop<String>) {
        if self.heading.is_none() {
            self.heading = Some(heading.clone());
        }
    }

    pub(crate) fn footer_schema(&self) -> Schema {
        if let Some(footer) = &self.surface.footer {
            return footer.clone();
        }
        let cancel = Action::modal_button("cancel", self.cancel_label()).close();
        let cancel = self.cancel_action.resolve("cancel", cancel);
        let submit = if self.has_submit() {
            let submit = Action::modal_button("submit", self.submit_label()).submit();
            self.submit_action.resolve("submit", submit)
        } else {
            None
        };
        Schema::new(
            cancel
                .into_iter()
                .map(Component::from)
                .chain(self.extra_footer_actions.iter().cloned())
                .chain(submit.map(Component::from)),
        )
    }

    pub(crate) async fn definition(&self, name: &str, context: &Context) -> laravel::Result<Value> {
        let surface = &self.surface;
        let confirmation = Prop::from("Are you sure you would like to do this?");
        let description =
            if self.operation && self.description.value().is_some_and(String::is_empty) {
                &confirmation
            } else {
                &self.description
            };
        let mut props = Props::new()
            .prop_map("description", description, context, non_empty)
            .await?;
        for (name, setting, default) in [
            ("heading", &self.heading, "Details"),
            (
                "submitActionLabel",
                &self.submit_action_label,
                self.submit_label(),
            ),
            (
                "cancelActionLabel",
                &self.cancel_action_label,
                self.cancel_label(),
            ),
        ] {
            props = match setting {
                Some(setting) => props.prop(name, setting, context).await?,
                None => props.insert(name, default),
            };
        }
        let props = self.settings.render(props, context).await?;
        let mut definition = json!({
            "props":props.values, "expressions":props.expressions,
            "key":surface.key.as_deref().unwrap_or(name), "applyForm":surface.apply.as_ref().map(|(key,_)| key),
            "unsavedChangesAlert":surface.discard, "action":self.operation, "defaultFooter":surface.footer.is_none(), "closeAfterSubmit":surface.close
        });
        if !surface.lazy.unwrap_or_else(|| surface.has_body()) {
            definition["content"] = surface
                .prepare(&context.with_arguments(Map::new()), self.footer_schema())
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
