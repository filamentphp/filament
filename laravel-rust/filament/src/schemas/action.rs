use std::collections::BTreeMap;
use std::future::Future;
use std::mem;
use std::sync::Arc;

use laravel::rate_limit::{self, Limit};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use super::{
    ActionGroupItem, Component, CustomComponent, Method, MethodMode, Modal, NodeProps, Responsive,
    Schema, Span,
};
use crate::expression::Operand;
use crate::forms::Form;
use crate::props::{Prop, Props, default_label, non_empty};
use crate::tree::lock;
use crate::{Color, Context};

/// Button size or breakpoint at which a label appears.
#[derive(Clone, Copy, Debug, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum ActionSize {
    /// Small.
    Sm,
    /// Medium.
    Md,
    /// Large.
    Lg,
}

impl From<ActionSize> for Prop<ActionSize> {
    fn from(size: ActionSize) -> Self {
        Self::fixed(size)
    }
}

/// Position relative to the action label.
#[derive(Clone, Copy, Debug, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum IconPosition {
    /// Before the label.
    Before,
    /// After the label.
    After,
}

impl From<IconPosition> for Prop<IconPosition> {
    fn from(position: IconPosition) -> Self {
        Self::fixed(position)
    }
}

#[derive(Clone, Debug, Default)]
struct Lifecycle {
    before: Option<Method>,
    after: Option<Method>,
    limit: Option<(Prop<String>, Limit)>,
    validate_parent: bool,
    #[cfg(feature = "database")]
    transaction: bool,
}

impl Lifecycle {
    fn wrap(self, method: Method, validated: bool) -> Method {
        let lifecycle = Arc::new(self);
        Method {
            mode: match method.mode {
                MethodMode::Write => MethodMode::Action,
                mode => mode,
            },
            validate_parent: lifecycle.validate_parent,
            function: Arc::new(move |context, arguments| {
                let lifecycle = Arc::clone(&lifecycle);
                let method = method.clone();
                Box::pin(async move {
                    let mut context = if validated {
                        context
                    } else {
                        context.with_arguments(arguments.clone())
                    };
                    if let Some((key, limit)) = &lifecycle.limit {
                        rate_limit::attempt(&key.resolve(&context).await?, *limit).await??;
                    }
                    let replacement = Arc::default();
                    context.action_replacement = Some(Arc::clone(&replacement));
                    let execute = async {
                        if let Some(before) = &lifecycle.before {
                            before.call(context.clone(), Map::new()).await?;
                        }
                        let mut response = method.call(context.clone(), arguments).await?;
                        if let Some(after) = &lifecycle.after {
                            after.call(context.clone(), Map::new()).await?;
                        }
                        response.replacement = lock(&replacement).take();
                        Ok(response)
                    };
                    #[cfg(feature = "database")]
                    if lifecycle.transaction {
                        return laravel::db::transaction(async move |_| execute.await).await;
                    }
                    execute.await
                })
            }),
        }
    }
}

/// Which ancestor action drafts to discard on success or dismissal.
#[derive(Clone, Debug, Serialize)]
#[serde(untagged)]
pub enum ParentActions {
    /// Cancel all ancestors when true, none when false.
    All(bool),
    /// Cancel through the nearest ancestor with this local action key.
    Through(String),
}

impl From<bool> for ParentActions {
    fn from(enabled: bool) -> Self {
        Self::All(enabled)
    }
}

impl From<String> for ParentActions {
    fn from(key: String) -> Self {
        Self::Through(key)
    }
}

impl From<&str> for ParentActions {
    fn from(key: &str) -> Self {
        Self::Through(key.to_owned())
    }
}

/// The local form that owns an action or group in a modal footer.
#[derive(Clone, Debug)]
pub enum ParentForm {
    /// Use the primary form when true, or stay independent when false.
    Inherit(bool),
    /// Use this exact local form key, including any layout prefix.
    Named(String),
}

impl From<bool> for ParentForm {
    fn from(inherit: bool) -> Self {
        Self::Inherit(inherit)
    }
}

impl From<String> for ParentForm {
    fn from(key: String) -> Self {
        Self::Named(key)
    }
}

impl From<&str> for ParentForm {
    fn from(key: &str) -> Self {
        Self::Named(key.to_owned())
    }
}

#[derive(Clone, Debug)]
enum Operation {
    Call(Method, Option<&'static str>),
    Navigate(Prop<String>),
    Submit(Option<String>),
    Close,
}

#[derive(Clone, Debug)]
enum Fill {
    Browser(BTreeMap<String, Operand>),
    Server(Box<Form>),
}

#[derive(Clone, Copy, Debug, Serialize, PartialEq, Eq)]
#[serde(rename_all = "lowercase")]
enum Presentation {
    Button,
    Link,
    Icon,
}

/// A named schema button. Presentation, operation and modal settings are independent.
#[derive(Clone, Debug)]
pub struct Action {
    component: CustomComponent,
    settings: Box<ActionSettings>,
    lifecycle: Box<Lifecycle>,
    arguments: Option<Map<String, Value>>,
    create_another: Option<Vec<String>>,
    label: Prop<String>,
    icon: Prop<String>,
    color: Option<Prop<Color>>,
    presentation: Presentation,
    trigger: bool,
    operation: Option<Operation>,
    schema: Option<Schema>,
    fill: Option<Fill>,
    requires_confirmation: Option<Prop<bool>>,
    modal_label: Option<&'static str>,
    cancel_parent_actions: ParentActions,
    cancel_parent_actions_on_close: ParentActions,
}

super::optional_settings!(Action, ActionSettings,
    /// Sets the button size.
    size: ActionSize => "size",
    /// Uses an outlined button.
    outlined: bool => "outlined",
    /// Positions the icon relative to the label.
    icon_position: IconPosition => "iconPosition",
    /// Shows the label from this breakpoint upwards.
    labeled_from: ActionSize => "labeledFrom",
    /// Sets the tooltip.
    tooltip: Option<String> => "tooltip",
    /// Sets the badge text.
    badge: Option<String> => "badge",
    /// Replaces keyboard shortcuts.
    key_bindings: Vec<String> => "keyBindings",
    /// Replaces additional HTML attributes.
    extra_attributes: BTreeMap<String, String> => "extraAttributes",
    /// Opens navigation in a new tab.
    open_url_in_new_tab: bool => "openUrlInNewTab",
    /// Submits a POST instead of following the URL.
    post_to_url: bool => "postToUrl",
    /// Allows opening the dialog from the action query parameter.
    open_from_url: bool => "openFromUrl",
    /// Sets the successful action notification title.
    success_notification_title: Option<String> => "successNotificationTitle",
    /// Sets the failed action notification title.
    failure_notification_title: Option<String> => "failureNotificationTitle",
    /// Navigates after success.
    success_redirect_url: Option<String> => "successRedirectUrl",
    /// Dispatches a browser event after success.
    dispatch: Option<String> => "dispatch",
);

impl Action {
    /// Creates a button with a label inferred from its local key.
    #[must_use]
    pub fn new(name: impl Into<String>) -> Self {
        let name = name.into();
        Self {
            label: default_label(&name).into(),
            component: CustomComponent::new("button", ())
                .key(name)
                .with_disabled_prop()
                .with_item_context(),
            settings: Box::default(),
            lifecycle: Box::default(),
            arguments: None,
            create_another: None,
            icon: "".into(),
            color: None,
            presentation: Presentation::Button,
            trigger: true,
            operation: None,
            schema: None,
            fill: None,
            requires_confirmation: None,
            modal_label: None,
            cancel_parent_actions: ParentActions::All(false),
            cancel_parent_actions_on_close: ParentActions::All(false),
        }
        .parent_form(true)
    }

    /// Sets public defaults sent back by the browser. Never trust their values.
    #[must_use]
    pub fn arguments(
        mut self,
        arguments: impl IntoIterator<Item = (impl Into<String>, impl Into<Value>)>,
    ) -> Self {
        self.arguments = Some(
            arguments
                .into_iter()
                .map(|(key, value)| (key.into(), value.into()))
                .collect(),
        );
        self
    }

    /// Resets the form after success except for the listed field paths.
    #[must_use]
    pub fn create_another<'a>(mut self, paths: impl IntoIterator<Item = &'a str>) -> Self {
        self.create_another = Some(paths.into_iter().map(str::to_owned).collect());
        self
    }

    /// Hides the action and prevents dispatch unless authorized on the server.
    #[must_use]
    pub fn authorize(mut self, authorized: impl Into<Prop<bool>>) -> Self {
        self.component.authorized = Some(Arc::new(authorized.into()));
        self
    }

    /// Limits executions using a trusted Laravel rate limiter key.
    #[must_use]
    pub fn rate_limit(mut self, key: impl Into<Prop<String>>, limit: Limit) -> Self {
        self.lifecycle.limit = Some((key.into(), limit));
        self
    }

    /// Selects the local form for this modal footer action, or `false` to stay independent.
    /// Submit and close actions never inherit a form.
    #[must_use]
    pub fn parent_form(mut self, form: impl Into<ParentForm>) -> Self {
        self.component.parent_form = Some(form.into());
        self
    }

    /// Validates the owner before opening a modal and before execution, without saving it.
    #[must_use]
    pub fn validate_parent_form(mut self, enabled: bool) -> Self {
        self.lifecycle.validate_parent = enabled;
        self
    }

    /// Runs both hooks and the action in a transaction on the default connection.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn database_transaction(mut self, enabled: bool) -> Self {
        self.lifecycle.transaction = enabled;
        self
    }

    /// Runs immediately before the handler, after validation.
    #[must_use]
    pub fn before<F, Fut>(mut self, hook: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.lifecycle.before = Some(Method::write(move |context, _: Map<String, Value>| {
            hook(context)
        }));
        self
    }

    /// Runs after the handler succeeds, before committing.
    #[must_use]
    pub fn after<F, Fut>(mut self, hook: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.lifecycle.after = Some(Method::write(move |context, _: Map<String, Value>| {
            hook(context)
        }));
        self
    }

    pub(super) fn modal_button(key: &'static str, fallback: &'static str) -> Self {
        let mut action = Self::new(key).label(fallback);
        action.modal_label = Some(key);
        action
    }

    pub(super) fn footer_key(mut self, key: &'static str) -> Self {
        self.component.key = Some(key.to_owned());
        self
    }

    /// Sets the button's span in its parent schema.
    #[must_use]
    pub fn column_span(mut self, span: impl Into<Responsive<Span>>) -> Self {
        self.component = self.component.column_span(span);
        self
    }

    /// Spans the whole row at every width.
    #[must_use]
    pub fn column_span_full(mut self) -> Self {
        self.component = self.component.column_span_full();
        self
    }

    /// Sets the visible label or icon button's accessible name.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.label = label.into();
        self.modal_label = None;
        self
    }

    /// Sets the icon name. An empty string clears it.
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.icon = icon.into();
        self
    }

    /// Sets the action color using a [`Color`], a closure or a browser expression.
    #[must_use]
    pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.color = Some(color.into());
        self
    }

    /// Restores the default color for this action's context.
    #[must_use]
    pub fn without_color(mut self) -> Self {
        self.color = None;
        self
    }

    /// Uses the regular button appearance.
    #[must_use]
    pub fn button(mut self) -> Self {
        self.presentation = Presentation::Button;
        self
    }

    /// Uses the link appearance.
    #[must_use]
    pub fn link(mut self) -> Self {
        self.presentation = Presentation::Link;
        self
    }

    /// Shows only the icon, keeping the label accessible.
    #[must_use]
    pub fn icon_button(mut self) -> Self {
        self.presentation = Presentation::Icon;
        self
    }

    /// Shows the dialog's trigger. Hiding it still allows another action to open the dialog.
    #[must_use]
    pub fn trigger(mut self, enabled: bool) -> Self {
        self.trigger = enabled;
        self
    }

    /// Hides the action and prevents dispatch when true.
    #[must_use]
    pub fn hidden(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.component = self.component.hidden(hidden);
        self
    }

    /// Shows the action when true.
    #[must_use]
    pub fn visible(mut self, visible: impl Into<Prop<bool>>) -> Self {
        self.component = self.component.visible(visible);
        self
    }

    /// Disables the action and prevents writes when true.
    #[must_use]
    pub fn disabled(mut self, disabled: impl Into<Prop<bool>>) -> Self {
        self.component = self.component.disabled(disabled);
        self
    }

    /// Replaces the operation with navigation.
    #[must_use]
    pub fn url(mut self, url: impl Into<Prop<String>>) -> Self {
        self.operation = Some(Operation::Navigate(url.into()));
        self
    }

    /// Replaces or clears the operation. With a form, the method receives validated data
    /// instead of untrusted method arguments and must be a [`Method::write`].
    #[must_use]
    pub fn action(mut self, method: impl Into<Option<Method>>) -> Self {
        self.operation = method.into().map(|method| Operation::Call(method, None));
        self
    }

    pub(crate) fn repeater_action(mut self, method: Method, operation: &'static str) -> Self {
        self.operation = Some(Operation::Call(method, Some(operation)));
        self
    }

    /// Submits the surface's primary form or confirms the opening operation.
    #[must_use]
    pub fn submit(mut self) -> Self {
        self.operation = Some(Operation::Submit(None));
        self
    }

    /// Submits the form with this exact local key.
    #[must_use]
    pub fn submit_form(mut self, key: impl Into<String>) -> Self {
        self.operation = Some(Operation::Submit(Some(key.into())));
        self
    }

    /// Dismisses the current surface.
    #[must_use]
    pub fn close(mut self) -> Self {
        self.operation = Some(Operation::Close);
        self
    }

    /// Replaces or removes a named modal.
    #[must_use]
    pub fn surface(mut self, name: impl Into<String>, modal: impl Into<Option<Modal>>) -> Self {
        self.component = self.component.surface(name, modal);
        self
    }

    /// Asks before running a simple operation. Content and form modals always open.
    #[must_use]
    pub fn requires_confirmation(mut self, required: impl Into<Prop<bool>>) -> Self {
        self.requires_confirmation = Some(required.into());
        self
    }

    /// Discards ancestor drafts without prompting after this action succeeds.
    #[must_use]
    pub fn cancel_parent_actions(mut self, target: impl Into<ParentActions>) -> Self {
        self.cancel_parent_actions = target.into();
        self
    }

    /// Discards ancestor drafts without prompting when this modal is explicitly dismissed.
    #[must_use]
    pub fn cancel_parent_actions_on_close(mut self, target: impl Into<ParentActions>) -> Self {
        self.cancel_parent_actions_on_close = target.into();
        self
    }

    /// Replaces or clears the modal settings without changing the operation or form.
    #[must_use]
    pub fn modal(self, modal: impl Into<Option<Modal>>) -> Self {
        self.surface("modal", modal)
    }

    fn configure_modal(mut self, configure: impl FnOnce(Modal) -> Modal) -> Self {
        let modal = self.component.surfaces.modal();
        *modal = configure(mem::take(modal));
        self
    }

    /// Sets the modal heading.
    #[must_use]
    pub fn modal_heading(self, heading: impl Into<Prop<String>>) -> Self {
        self.configure_modal(|modal| modal.heading(heading))
    }

    /// Sets the modal description.
    #[must_use]
    pub fn modal_description(self, description: impl Into<Prop<String>>) -> Self {
        self.configure_modal(|modal| modal.description(description))
    }

    /// Sets the default submit action's label in the opening action's scope.
    #[must_use]
    pub fn modal_submit_action_label(self, label: impl Into<Prop<String>>) -> Self {
        self.configure_modal(|modal| modal.submit_action_label(label))
    }

    /// Sets the default cancel action's label in the opening action's scope.
    #[must_use]
    pub fn modal_cancel_action_label(self, label: impl Into<Prop<String>>) -> Self {
        self.configure_modal(|modal| modal.cancel_action_label(label))
    }

    /// Replaces the extra actions in the default footer.
    #[must_use]
    pub fn extra_modal_footer_actions(
        self,
        actions: impl IntoIterator<Item = impl Into<ActionGroupItem>>,
    ) -> Self {
        self.configure_modal(|modal| modal.extra_footer_actions(actions))
    }

    /// Modifies or removes the default submit action.
    #[must_use]
    pub fn modal_submit_action_using(
        self,
        customize: impl Fn(Action) -> Option<Action> + Send + Sync + 'static,
    ) -> Self {
        self.configure_modal(|modal| modal.submit_action_using(customize))
    }

    /// Modifies or removes the default cancel action.
    #[must_use]
    pub fn modal_cancel_action_using(
        self,
        customize: impl Fn(Action) -> Option<Action> + Send + Sync + 'static,
    ) -> Self {
        self.configure_modal(|modal| modal.cancel_action_using(customize))
    }

    /// Presents the modal at the end edge of the screen.
    #[must_use]
    pub fn slide_over(self, enabled: impl Into<Prop<bool>>) -> Self {
        self.configure_modal(|modal| modal.slide_over(enabled))
    }

    /// Sets fixed modal content, or an isolated input schema for a writing action.
    #[must_use]
    pub fn schema(mut self, schema: impl Into<Schema>) -> Self {
        self.schema = Some(schema.into());
        self
    }

    /// Replaces the initial fill with browser bindings applied on opening.
    #[must_use]
    pub fn fill_form(
        mut self,
        values: impl IntoIterator<Item = (impl Into<String>, impl Into<Operand>)>,
    ) -> Self {
        self.fill = Some(Fill::Browser(
            values
                .into_iter()
                .map(|(path, value)| (path.into(), value.into()))
                .collect(),
        ));
        self
    }

    /// Replaces the initial fill with a loader in the opening owner's context.
    #[must_use]
    pub fn fill_form_using<T, F, Fut>(mut self, fill: F) -> Self
    where
        T: Serialize,
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    {
        self.fill = Some(Fill::Server(Box::new(
            Form::new("form").fill_using(move |context| fill(context.mount_owner())),
        )));
        self
    }

    fn validate(&self) -> Result<(), &'static str> {
        if self.component.key.as_deref().is_none_or(str::is_empty) {
            return Err("an action needs a key");
        }
        if self.create_another.is_some() && !matches!(self.operation, Some(Operation::Submit(_))) {
            return Err("create_another() requires a submit action");
        }
        if self.lifecycle.validate_parent
            && !matches!(&self.operation, Some(Operation::Call(method, _)) if method.mode.writes())
        {
            return Err("validate_parent_form() requires a writing action");
        }
        for target in [
            &self.cancel_parent_actions,
            &self.cancel_parent_actions_on_close,
        ] {
            if matches!(target, ParentActions::Through(key) if key.is_empty()) {
                return Err("a parent action key cannot be empty");
            }
        }
        if !matches!(self.cancel_parent_actions, ParentActions::All(false))
            && matches!(
                self.operation,
                Some(Operation::Submit(_) | Operation::Close | Operation::Navigate(_))
            )
        {
            return Err("only an independent action can cancel parent actions on success");
        }
        if self.fill.is_some() && (self.schema.is_none() || self.operation.is_none()) {
            return Err("filling an action form requires a schema and a writing action");
        }
        Ok(())
    }

    fn configure(&mut self) -> Result<Props, &'static str> {
        self.validate()?;
        let validate_parent = self.lifecycle.validate_parent;
        self.configure_operation()?;
        if matches!(
            self.operation,
            Some(Operation::Submit(_) | Operation::Close)
        ) {
            self.component.parent_form = None;
        }

        let mut props = Props::new();
        if self.component.surfaces.has_modal() {
            props = props.insert("surface", "modal");
            if !self.trigger {
                props = props.insert("trigger", false);
            }
            if validate_parent {
                props = props.insert("validateParentForm", true);
                self.component.methods.insert(
                    "validateParentForm".to_owned(),
                    Method {
                        mode: MethodMode::Write,
                        validate_parent: true,
                        function: Arc::new(|_, _| Box::pin(async { Ok(Value::Null.into()) })),
                    },
                );
            }
        }
        Ok(props)
    }

    fn configure_operation(&mut self) -> Result<(), &'static str> {
        if let Some(Operation::Call(method, _)) = &mut self.operation {
            *method = mem::take(&mut self.lifecycle).wrap(method.clone(), self.schema.is_some());
        }
        if let Some(schema) = self.schema.take() {
            self.requires_confirmation = None;
            let modal = self.component.surfaces.modal();
            if modal.surface.has_body()
                || modal.surface.apply.is_some()
                || !modal.surface.fill.is_empty()
            {
                return Err(
                    "configure the form, fill and handler on the action or the modal, not both",
                );
            }
            if modal.heading.is_none() {
                modal.heading = self.label.value().cloned().map(Prop::fixed);
            }
            let Some(operation) = self.operation.take() else {
                modal.surface.schema = Prop::fixed(schema);
                return Ok(());
            };
            let Operation::Call(method, _) = operation else {
                return Err("an action form requires a writing action");
            };
            if !method.mode.writes() {
                return Err("an action form requires a writing action");
            }
            let form = match self.fill.take() {
                Some(Fill::Server(form)) => *form,
                bindings => {
                    if let Some(Fill::Browser(values)) = bindings
                        && !values.is_empty()
                    {
                        modal.surface.fill.insert("form".to_owned(), values);
                    }
                    Form::new("form")
                }
            };
            modal.surface.apply = Some(("form".to_owned(), method));
            modal.surface.schema =
                Prop::fixed(Schema::new([form.schema(schema).submit_action_label("")]));
            return Ok(());
        }
        if self
            .requires_confirmation
            .as_ref()
            .is_some_and(|required| required.value() != Some(&false))
        {
            self.component.surfaces.modal();
        }
        if let Some(operation) = &self.operation {
            if self.component.surfaces.has_modal() {
                let modal = self.component.surfaces.modal();
                if modal.surface.has_body() {
                    self.requires_confirmation = None;
                }
                if modal.surface.apply.is_some() {
                    return Err(
                        "configure the operation on the action or the modal form, not both",
                    );
                }
                modal.operation = true;
            } else {
                self.requires_confirmation = None;
            }
            if let Operation::Call(method, _) = operation {
                self.component
                    .methods
                    .insert("action".to_owned(), method.clone());
            }
        } else {
            self.requires_confirmation = None;
        }
        Ok(())
    }
}

impl From<Action> for Component {
    fn from(mut action: Action) -> Self {
        let mut base = match action.configure() {
            Ok(props) => props,
            Err(error) => {
                action.component.props = NodeProps::Invalid(error);
                return action.component.into();
            }
        };
        if let Some(arguments) = action.arguments {
            base = base.insert("arguments", arguments);
        }
        if let Some(paths) = action.create_another {
            base = base.insert("createAnother", paths);
        }
        if action.component.surfaces.has_modal()
            || action
                .component
                .key
                .as_deref()
                .is_some_and(|key| key.contains('.'))
        {
            base = base.insert("actionName", &action.component.key);
        }
        if let Some(label) = action.modal_label {
            base = base.insert("modalLabel", label);
        }
        for (name, target) in [
            ("cancelParentActions", action.cancel_parent_actions),
            (
                "cancelParentActionsOnClose",
                action.cancel_parent_actions_on_close,
            ),
        ] {
            if !matches!(target, ParentActions::All(false)) {
                base = base.insert(name, target);
            }
        }
        let settings = Arc::new((
            action.label,
            action.icon,
            action.color,
            action.operation,
            action.requires_confirmation,
            base,
            action.settings,
        ));
        let presentation = action.presentation;
        action
            .component
            .props(move |context: Context| {
                let settings = Arc::clone(&settings);
                async move {
                    let (label, icon, color, operation, confirmation, base, optional) = &*settings;
                    let mut props = base
                        .clone()
                        .prop("label", label, &context)
                        .await?
                        .prop_map("icon", icon, &context, non_empty)
                        .await?
                        .insert("presentation", presentation)
                        .insert("action", ())
                        .insert("url", ());
                    if presentation == Presentation::Icon && props.values["icon"].is_null() {
                        return Err(laravel::Error::msg("an icon button needs an icon"));
                    }
                    if let Some(color) = color {
                        props = props.prop("color", color, &context).await?;
                    }
                    if let Some(confirmation) = confirmation {
                        props = props
                            .prop("requiresConfirmation", confirmation, &context)
                            .await?;
                    }
                    props = optional.render(props, &context).await?;
                    Ok(match operation {
                        Some(Operation::Call(method, repeater)) => {
                            let mut action =
                                json!({"method":"action", "writing":method.mode.writes()});
                            if let Some(operation) = repeater {
                                action["repeaterOperation"] = json!(operation);
                            }
                            props.insert("action", action)
                        }
                        Some(Operation::Navigate(url)) => props.prop("url", url, &context).await?,
                        Some(Operation::Submit(Some(key))) => props.insert("submit", key),
                        Some(Operation::Submit(None)) => props.insert("submit", true),
                        Some(Operation::Close) => props.insert("close", true),
                        None => props,
                    })
                }
            })
            .into()
    }
}
