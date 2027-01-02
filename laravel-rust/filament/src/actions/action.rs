#[cfg(feature = "database")]
mod inspection;

use std::collections::BTreeMap;
use std::fmt;
use std::future::Future;
use std::marker::PhantomData;
use std::mem;
use std::sync::Arc;
#[cfg(feature = "database")]
use std::sync::Weak;

use laravel::OrAbort;
#[cfg(feature = "database")]
use laravel::auth::Authenticatable;
#[cfg(feature = "database")]
use laravel::db::{self, TransactionOutcome};
#[cfg(feature = "database")]
use laravel::model::Model;
use laravel::rate_limit::{self, Limit};
use serde::Serialize;
use serde_json::{Map, Value, json};

#[cfg(feature = "database")]
pub(crate) use self::inspection::ActionExposure;
#[cfg(feature = "database")]
use super::approval::{ApprovalBinding, ApprovalConfig};
#[cfg(feature = "database")]
use super::bulk::BulkOnly;
#[cfg(feature = "database")]
use super::delete_action;
#[cfg(feature = "database")]
use super::handle::RecordBinding;
use super::handle::Signature;
#[cfg(feature = "database")]
use super::parent_relationship::ParentRelationship;
#[cfg(feature = "database")]
use super::receipts::BoundReceipts;
#[cfg(feature = "database")]
use super::resource_action::{Inline, Prebuilt, Source, Standalone};
#[cfg(feature = "database")]
use super::save_record::ActionForm;
#[cfg(feature = "database")]
use super::view_action::ViewForm;
use super::{ActionHandle, Actions, Handler, RegisteredAction};
#[cfg(feature = "database")]
use crate::context::{ActionState, ActionStop, UNCOMMITTED};
use crate::expression::Operand;
use crate::forms::Form;
#[cfg(feature = "database")]
use crate::forms::{CallbackFuture, InputDescription, describe_input};
use crate::notifications::Notification;
use crate::props::{Prop, Props, attributes, default_label, non_empty};
#[cfg(feature = "database")]
use crate::resources::Resource;
#[cfg(feature = "database")]
use crate::resources::pages::{EditDestination, Kind};
#[cfg(feature = "database")]
use crate::resources::source::SourceResource;
#[cfg(feature = "database")]
use crate::schemas::Inner;
use crate::schemas::{
    Component, ComponentSchema, CustomComponent, Link, Method, MethodMode, Modal,
    ModalConfiguration, NodeProps, RefreshForm, ResultSerializationError, Schema, Triggers, Wizard,
    WizardSteps,
};
use crate::tree::lock;
use crate::{Color, Context, Size};

#[derive(Clone, Debug, Default)]
struct Lifecycle {
    before: Option<Method>,
    after: Option<Method>,
    limit: Option<(Prop<String>, Limit)>,
    validate_parent: bool,
    access_table_filters: Option<Prop<bool>>,
    #[cfg(feature = "database")]
    transaction: bool,
    #[cfg(feature = "database")]
    receipts: Option<BoundReceipts>,
    #[cfg(feature = "database")]
    approvals: Option<ApprovalBinding>,
}

impl Lifecycle {
    fn wrap(self, method: Method, validated: bool, call: Call, approvals: bool) -> Method {
        let lifecycle = Arc::new(self);
        Method {
            mode: match method.mode {
                MethodMode::Write => MethodMode::Action,
                mode => mode,
            },
            validate_parent: lifecycle.validate_parent,
            settle_pending: method.settle_pending,
            function: Arc::new(move |context, arguments| {
                let lifecycle = Arc::clone(&lifecycle);
                let method = method.clone();
                let call = call.clone();
                Box::pin(async move {
                    if let Call::Shared(is_registered) = &call
                        && !is_registered(&context.panel.shared_actions)
                    {
                        return Err(laravel::abort(404));
                    }
                    let mut context = if validated {
                        context
                    } else {
                        context.with_arguments(arguments.clone())
                    };
                    // Only an action that requires approval may be run with one.
                    if !approvals && context.arguments().contains_key("approvalId") {
                        return Err(laravel::abort(409));
                    }
                    // A shared handler only receives form data, never browser method arguments.
                    let arguments = if call.uses_form_data() && !validated {
                        Map::new()
                    } else {
                        arguments
                    };
                    if let Some(access) = &lifecycle.access_table_filters
                        && access.resolve(&context).await?
                    {
                        let request = context.table.as_ref().or_abort(404)?;
                        context.table_filters =
                            Some(Arc::new(request.table.filters(request).await?));
                    }
                    if let Some((key, limit)) = &lifecycle.limit {
                        rate_limit::attempt(&key.resolve(&context).await?, *limit).await??;
                    }
                    let action = Arc::default();
                    context.action = Some(Arc::clone(&action));
                    let execute = async {
                        if let Some(before) = &lifecycle.before {
                            before.call(context.clone(), Map::new()).await?;
                        }
                        let response = method.call(context.clone(), arguments).await?;
                        #[cfg(feature = "database")]
                        let response = if let Call::Bulk(deselect) = &call {
                            // Each outcome is already final. A UI callback must not hide committed writes.
                            let clear = deselect.resolve(&context).await.unwrap_or_else(|error| {
                                laravel::report(error);
                                true
                            });
                            let mut response = response;
                            response.result = json!({
                                "bulkResults": response.result,
                                "deselectRecordsAfterCompletion": clear,
                            });
                            if let Some(message) = lock(&action).bulk_message.take() {
                                response.result["message"] = message.into();
                            }
                            response
                        } else {
                            response
                        };
                        if let Some(after) = &lifecycle.after {
                            after.call(context.clone(), Map::new()).await?;
                        }

                        Ok::<_, laravel::Error>((response, mem::take(&mut *lock(&action))))
                    };
                    #[cfg(feature = "database")]
                    let execute = lifecycle.execute(execute);
                    let (mut response, state) = execute.await?;
                    #[cfg(feature = "database")]
                    if let Some(receipt) = &context.receipt
                        && let Some(pending) = &lock(receipt).pending
                        && pending.accepted()
                    {
                        return Err(ActionStop::Accepted(pending.request_id().to_owned()).into());
                    }
                    let Some(feedback) = state.feedback else {
                        // Only direct actions need this fallback; a submitted form tracks its own save.
                        if !validated && method.mode.writes() {
                            context.mark_terminal_action(None);
                        }
                        if let Some(error) = state.serialization_error {
                            return Err(ResultSerializationError(error).into());
                        }
                        response.replacement = state.replacement;
                        return Ok(response);
                    };
                    Err(feedback.into())
                })
            }),
        }
    }

    #[cfg(feature = "database")]
    fn settle(method: &mut Method) {
        // Check for an enclosing transaction only after both the action and freshness
        // transactions have finished. A pending outer commit still makes feedback uncertain.
        let execute = Arc::clone(&method.function);
        method.function = Arc::new(move |context, arguments| {
            let result = execute(context, arguments);
            Box::pin(async move {
                let result = result.await;
                if let Err(error) = &result
                    && error
                        .downcast_ref::<ActionStop>()
                        .is_some_and(ActionStop::is_terminal)
                    && let Some(transaction) = db::observe_transaction()
                {
                    match transaction.outcome() {
                        Some(TransactionOutcome::Committed) => {}
                        None => {
                            #[cfg(feature = "database")]
                            if let Some(ActionStop::Accepted(id)) = error.downcast_ref() {
                                return Err(ActionStop::Uncommitted(id.clone()).into());
                            }
                            return Err(
                                ActionStop::Unknown(crate::localization::get(UNCOMMITTED)).into()
                            );
                        }
                        Some(outcome) => {
                            return Err(laravel::Error::msg(format!(
                                "cannot report action feedback after transaction outcome {outcome:?}"
                            )));
                        }
                    }
                }
                result
            })
        });
    }

    #[cfg(feature = "database")]
    async fn execute<R: Send>(
        &self,
        execute: impl Future<Output = laravel::Result<(R, ActionState)>> + Send,
    ) -> laravel::Result<(R, ActionState)> {
        if self.transaction {
            let mut completed = false;
            let result = db::transaction(async |_| {
                let (response, state) = execute.await?;
                // Roll back only if the action needs the unencodable result.
                if state.feedback.is_none()
                    && let Some(error) = state.serialization_error
                {
                    return Err(error.into());
                }
                completed = true;
                Ok((response, state))
            })
            .await;
            // Report commit errors at the submitting surface, not its owner.
            if completed && let Err(error) = result {
                laravel::report(error);
                return Err(ActionStop::Unknown(crate::localization::get(
                    "filament-actions::action.errors.unknown",
                ))
                .into());
            }
            result
        } else {
            execute.await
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

#[derive(Clone)]
enum Call {
    Method,
    Shared(Arc<dyn Fn(&Actions) -> bool + Send + Sync>),
    #[cfg(feature = "database")]
    Bulk(Prop<bool>),
    Repeater(&'static str),
}

impl Call {
    fn uses_form_data(&self) -> bool {
        !matches!(self, Self::Method | Self::Repeater(_))
    }
}

impl fmt::Debug for Call {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Method => formatter.write_str("Method"),
            Self::Shared(_) => formatter.write_str("Shared"),
            #[cfg(feature = "database")]
            Self::Bulk(_) => formatter.write_str("Bulk"),
            Self::Repeater(operation) => {
                formatter.debug_tuple("Repeater").field(operation).finish()
            }
        }
    }
}

#[derive(Clone, Debug)]
enum Operation {
    Unbound,
    Call(Method, Call),
    Navigate(Prop<String>),
    /// Runs the action with this button's key on the page at the URL, from a notification.
    Page(Prop<String>),
    /// Dispatches a browser event, from a notification.
    Dispatch(String),
    Submit(Option<String>),
}

impl Operation {
    /// Whether `close()` can follow the operation in a notification.
    fn is_navigation(&self) -> bool {
        matches!(self, Self::Navigate(_) | Self::Page(_) | Self::Dispatch(..))
    }
}

/// Initial values passed to [`Action::fill_form`]: browser bindings by editable field path,
/// or a loader in the opening owner's context. `Kind` is inferred.
pub struct FormFill<Kind>(Fill, PhantomData<fn() -> Kind>);

impl<Kind> fmt::Debug for FormFill<Kind> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        self.0.fmt(formatter)
    }
}

impl<I, P, V> From<I> for FormFill<()>
where
    I: IntoIterator<Item = (P, V)>,
    P: Into<String>,
    V: Into<Operand>,
{
    fn from(values: I) -> Self {
        Self(
            Fill::Browser(
                values
                    .into_iter()
                    .map(|(path, value)| (path.into(), value.into()))
                    .collect(),
            ),
            PhantomData,
        )
    }
}

impl<F, Fut, T> From<F> for FormFill<(Fut, T)>
where
    T: Serialize,
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<T>> + Send + 'static,
{
    fn from(fill: F) -> Self {
        Self(
            Fill::Server(Box::new(Form::new("form").fill_using(move |context| {
                fill(if context.is_mounted() {
                    context.mount_owner()
                } else {
                    context
                })
            }))),
            PhantomData,
        )
    }
}

#[derive(Clone, Debug)]
pub(super) enum Fill {
    Browser(BTreeMap<String, Operand>),
    Argument(String),
    Server(Box<Form>),
}

/// The dialog decision for an action embedded in a field.
#[derive(Clone, Debug)]
pub enum ActionFormModal {
    /// The action is unauthorized, hidden or disabled in this context.
    Unavailable,
    /// The field can proceed without opening a dialog.
    Immediate,
    /// The field should open a form or ask for confirmation.
    Dialog {
        /// The key to register in the field's default actions.
        name: String,
        /// The isolated modal with its submit handler.
        modal: Box<Modal>,
    },
}

#[derive(Clone, Debug)]
pub(super) enum Feedback {
    Title(Prop<String>),
    Message(Prop<Notification>),
}

async fn render_feedback(
    mut props: Props,
    feedback: &BTreeMap<&'static str, Feedback>,
    context: &Context,
) -> laravel::Result<Props> {
    for (name, value) in feedback {
        props = match value {
            Feedback::Title(title) => props.prop(&format!("{name}Title"), title, context).await?,
            Feedback::Message(message) => props.insert(*name, message.popup(context).await?),
        };
    }
    Ok(props)
}

#[cfg(feature = "database")]
impl Fill {
    pub(super) async fn view_data(&self, context: &Context) -> laravel::Result<Map<String, Value>> {
        match self {
            Self::Argument(_) => Err(laravel::Error::msg(
                "a view action cannot fill from an argument",
            )),
            Self::Server(loader) => {
                let load = loader.fill_using.as_ref().expect("action form loader");
                let Value::Object(data) = load(context.clone()).await? else {
                    return Err(laravel::Error::msg(
                        "a view action fill callback must return an object",
                    ));
                };
                Ok(data)
            }
            Self::Browser(bindings) => {
                let owner = context.mount_owner();
                let mut values = Map::new();
                for (path, operand) in bindings {
                    crate::forms::set_path(&mut values, path, operand.0.evaluate(&owner));
                }
                Ok(values)
            }
        }
    }

    fn apply_to_form(fill: Option<Self>, form: &mut Form, modal: Option<&mut Modal>) {
        let persistence = form.persistence.as_mut().expect("action mapping");
        let fill = match fill {
            None => None,
            Some(Self::Argument(_)) => unreachable!("record forms reject argument fills"),
            Some(Self::Server(loader)) => Some(loader.fill_using.expect("action form loader")),
            Some(Self::Browser(mut bindings)) => {
                let creating = !form.protects_against_conflicts;
                if creating || modal.is_some() {
                    // Owner expressions read the live browser draft, even for eager dialogs.
                    // Fixed values remain server defaults, including for hidden fields and resets.
                    let expressions = bindings
                        .extract_if(.., |_, operand| {
                            !matches!(operand.0, crate::expression::Node::Value(_))
                        })
                        .collect::<BTreeMap<_, _>>();
                    if let Some(modal) = modal
                        && !expressions.is_empty()
                    {
                        modal.surface.fill.insert(form.key.clone(), expressions);
                    }
                }
                let fill = move |context: Context| -> CallbackFuture<Value> {
                    let mut values = Map::new();
                    for (path, operand) in &bindings {
                        let value = operand.0.evaluate(&context);
                        if creating {
                            // A dotted default targets a field, not a replacement collection.
                            values.insert(path.clone(), value);
                        } else {
                            crate::forms::set_path(&mut values, path, value);
                        }
                    }
                    Box::pin(async move { Ok(Value::Object(values)) })
                };
                Some(Arc::new(fill)
                    as Arc<
                        dyn Fn(Context) -> CallbackFuture<Value> + Send + Sync,
                    >)
            }
        };
        let mutate = form
            .action
            .as_ref()
            .and_then(|action| action.mutate_record.clone());
        if fill.is_none() && mutate.is_none() {
            return;
        }
        // An override replaces the draft, not the storage evidence for a protected edit.
        let load = form
            .protects_against_conflicts
            .then(|| Arc::clone(&persistence.load));
        persistence.load = Arc::new(move |context, schema| {
            let load = load.clone();
            let fill = fill.clone();
            let mutate = mutate.clone();
            Box::pin(async move {
                let data = match load {
                    Some(load) => load(context.clone(), schema).await?,
                    None => Value::Null,
                };
                if let Some(fill) = fill {
                    return fill(context).await;
                }
                let Value::Object(data) = data else {
                    unreachable!("edit loads mapped data")
                };
                mutate.expect("configured mutation")(context, data)
                    .await
                    .map(Value::Object)
            })
        });
    }
}

/// What inspection reports runs a registered action.
#[cfg(feature = "database")]
#[derive(Clone, Copy, Debug)]
pub(crate) enum HandlerKind {
    /// An application function or closure, by its type name.
    Function(&'static str),
    /// A built-in resource operation, by name, and the resource policy it checks.
    BuiltIn(&'static str, ResourceAbility),
    /// A built-in action whose `using()` callback replaces its operation.
    Using(ResourceAbility),
}

/// The resource policy a built-in action checks.
#[cfg(feature = "database")]
#[derive(Clone, Copy, Debug)]
pub(crate) enum ResourceAbility {
    Create,
    Edit,
    View,
    Delete,
    /// Whether `authorize_option_using()` restricts the records a relationship action links.
    Relationship {
        restricted: bool,
    },
    Replicate,
}

#[derive(Clone, Default)]
struct WizardSettings {
    enabled: bool,
    start: Option<Prop<usize>>,
    skippable: Option<Prop<bool>>,
    modify: Option<Arc<dyn Fn(Wizard) -> Wizard + Send + Sync>>,
}

impl fmt::Debug for WizardSettings {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("WizardSettings")
            .field("enabled", &self.enabled)
            .finish_non_exhaustive()
    }
}

/// A named schema button. Its trigger, operation and modal settings are independent.
#[derive(Clone, Debug)]
#[expect(
    clippy::struct_excessive_bools,
    reason = "record locks, read identifiers, retries, trigger visibility, closing and read states are independent settings"
)]
pub struct Action {
    #[cfg(feature = "database")]
    pub(super) source: Source,
    #[cfg(feature = "database")]
    pub(super) inline: Option<Inline>,
    #[cfg(feature = "database")]
    pub(super) destination: Option<Prop<String>>,
    #[cfg(feature = "database")]
    pub(crate) api: Option<crate::subject::Instance>,
    #[cfg(feature = "database")]
    pub(crate) parent_relationship: Option<crate::subject::Instance>,
    #[cfg(feature = "database")]
    pub(crate) approval: Option<Arc<ApprovalConfig>>,
    #[cfg(feature = "database")]
    pub(crate) result_guard: Option<crate::subject::Instance>,
    #[cfg(feature = "agents")]
    pub(super) task: Option<crate::subject::Instance>,
    #[cfg(feature = "database")]
    pub(super) result_projection: Option<crate::subject::Instance>,
    #[cfg(feature = "database")]
    pub(super) record: Option<RecordBinding>,
    #[cfg(feature = "database")]
    pub(crate) requires_read_identifier: bool,
    #[cfg(feature = "database")]
    pub(crate) requires_record_lock: bool,
    #[cfg(feature = "database")]
    pub(super) prebuilt: Option<Box<Prebuilt>>,
    /// The provider form and the identity of the resource supplying its defaults.
    #[cfg(feature = "database")]
    pub(super) source_form: Option<(Arc<()>, Arc<ActionForm>)>,
    /// The registered definition this is a placement of.
    #[cfg(feature = "database")]
    pub(crate) registration: Option<Weak<Action>>,
    #[cfg(feature = "database")]
    pub(crate) handler_kind: Option<HandlerKind>,
    #[cfg(feature = "database")]
    pub(super) bulk_handler: Option<crate::subject::Instance>,
    /// Whether a bulk placement without a registration runs the `DeleteAction` registered on
    /// its table's resource.
    #[cfg(feature = "database")]
    pub(crate) runs_registered_delete: bool,
    /// Why inspection can't tell what a bulk placement writes instead of the registered action.
    #[cfg(feature = "database")]
    pub(crate) placement_handler: Option<String>,
    pub(crate) tenant_menu_page: Option<&'static str>,
    pub(crate) user_menu_item: Option<&'static str>,
    component: CustomComponent,
    #[cfg(feature = "database")]
    pub(crate) retryable: bool,
    triggers: Box<Triggers>,
    settings: Box<ActionSettings>,
    feedback: BTreeMap<&'static str, Feedback>,
    lifecycle: Box<Lifecycle>,
    arguments: Option<Map<String, Value>>,
    reset_form_after_submit: Option<Vec<String>>,
    label: Prop<String>,
    pub(crate) sort: Prop<i32>,
    icon: Prop<String>,
    color: Option<Prop<Color>>,
    hidden_trigger: bool,
    operation: Option<Operation>,
    /// Whether it dismisses the surface, or the notification after its navigation.
    closes: bool,
    marks_as_read: bool,
    marks_as_unread: bool,
    /// The `detail` of the event a notification button dispatches.
    dispatch_data: Map<String, Value>,
    #[cfg(feature = "database")]
    submit_form: Option<Box<(Form, Option<Action>)>>,
    pub(crate) schema: Option<Prop<Schema>>,
    wizard: Option<Box<WizardSettings>>,
    #[cfg(feature = "database")]
    pub(crate) form_persistence: Option<Arc<crate::persistence::model::ActionForm>>,
    fill: Option<Fill>,
    requires_confirmation: Option<Prop<bool>>,
    modal_label: Option<&'static str>,
    cancel_parent_actions: ParentActions,
    cancel_parent_actions_on_close: ParentActions,
}

crate::schemas::optional_settings!(Action, ActionSettings,
    /// Replaces keyboard shortcuts.
    key_bindings: Vec<String> => "keyBindings",
    /// Opens navigation in a new tab.
    open_url_in_new_tab: bool => "openUrlInNewTab",
    /// Submits a POST instead of following the URL.
    post_to_url: bool => "postToUrl",
    /// Allows opening the dialog from the action query parameter.
    open_from_url: bool => "openFromUrl",
    /// Navigates after success.
    success_redirect_url: String => "successRedirectUrl",
    /// Navigates after a failure other than invalid input.
    failure_redirect_url: String => "failureRedirectUrl",
);

super::trigger_methods!(Action);
crate::component_builders!(@scope Action);

impl Action {
    #[cfg(feature = "database")]
    pub(crate) async fn trigger_modal(
        &self,
        context: &Context,
        dispatch: bool,
    ) -> laravel::Result<Option<&Modal>> {
        if self.hidden_trigger
            || !self.is_authorized(context).await?
            || self.component.hidden.resolve(context).await?
            || (dispatch && self.component.disabled.resolve(context).await?)
        {
            return Ok(None);
        }
        Ok(self.component.surfaces.configured_modal())
    }

    /// Resolves just the control's appearance, without registering a method or a modal.
    pub(crate) async fn trigger_props(&self, context: &Context) -> laravel::Result<Value> {
        let mut props = Props::new()
            .prop("label", &self.label, context)
            .await?
            .prop_map("icon", &self.icon, context, non_empty)
            .await?
            .prop("disabled", &self.component.disabled, context)
            .await?;
        if let Some(color) = &self.color {
            props = props.prop("color", color, context).await?;
        }
        // A control without a configured trigger can choose its default from local state.
        if self.triggers.is_configured() {
            let trigger;
            (props, trigger) = self.triggers.render(props, context, false).await?;
            if trigger == "iconButton" && props.values["icon"].is_null() {
                return Err(laravel::Error::msg("an icon button needs an icon"));
            }
        }
        Ok(Value::Object(
            self.settings.render(props, context).await?.values,
        ))
    }

    /// Shows a popup after success, replacing any title-only setting.
    #[must_use]
    pub fn success_notification(mut self, notification: impl Into<Prop<Notification>>) -> Self {
        self.feedback.insert(
            "successNotification",
            Feedback::Message(notification.into()),
        );
        self
    }

    /// Shows a popup after failure, replacing any title-only setting.
    #[must_use]
    pub fn failure_notification(mut self, notification: impl Into<Prop<Notification>>) -> Self {
        self.feedback.insert(
            "failureNotification",
            Feedback::Message(notification.into()),
        );
        self
    }

    /// Shows just this title after success.
    #[must_use]
    pub fn success_notification_title(mut self, title: impl Into<Prop<String>>) -> Self {
        self.feedback
            .insert("successNotification", Feedback::Title(title.into()));
        self
    }

    /// Shows just this title after failure.
    #[must_use]
    pub fn failure_notification_title(mut self, title: impl Into<Prop<String>>) -> Self {
        self.feedback
            .insert("failureNotification", Feedback::Title(title.into()));
        self
    }

    /// Creates a button with a label inferred from its local key.
    #[must_use]
    pub fn new(name: impl Into<String>) -> Self {
        let name = name.into();
        Self {
            #[cfg(feature = "database")]
            source: Source::Registered,
            #[cfg(feature = "database")]
            inline: None,
            #[cfg(feature = "database")]
            destination: None,
            #[cfg(feature = "database")]
            api: None,
            #[cfg(feature = "database")]
            parent_relationship: None,
            #[cfg(feature = "database")]
            approval: None,
            #[cfg(feature = "database")]
            result_guard: None,
            #[cfg(feature = "database")]
            result_projection: None,
            #[cfg(feature = "database")]
            record: None,
            #[cfg(feature = "database")]
            requires_read_identifier: false,
            #[cfg(feature = "database")]
            requires_record_lock: false,
            #[cfg(feature = "database")]
            prebuilt: None,
            #[cfg(feature = "database")]
            source_form: None,
            #[cfg(feature = "database")]
            registration: None,
            #[cfg(feature = "database")]
            handler_kind: None,
            #[cfg(feature = "database")]
            bulk_handler: None,
            #[cfg(feature = "database")]
            runs_registered_delete: false,
            #[cfg(feature = "database")]
            placement_handler: None,
            #[cfg(feature = "agents")]
            task: None,
            tenant_menu_page: None,
            user_menu_item: None,
            label: default_label(&name).into(),
            #[cfg(feature = "database")]
            retryable: false,
            sort: 0.into(),
            component: CustomComponent::new("button", ())
                .key(name)
                .with_action_behavior(),
            triggers: Box::default(),
            settings: Box::default(),
            feedback: BTreeMap::new(),
            lifecycle: Box::default(),
            arguments: None,
            reset_form_after_submit: None,
            icon: "".into(),
            color: None,
            hidden_trigger: false,
            operation: None,
            closes: false,
            marks_as_read: false,
            marks_as_unread: false,
            dispatch_data: Map::new(),
            #[cfg(feature = "database")]
            submit_form: None,
            schema: None,
            wizard: None,
            #[cfg(feature = "database")]
            form_persistence: None,
            fill: None,
            requires_confirmation: None,
            modal_label: None,
            cancel_parent_actions: ParentActions::All(false),
            cancel_parent_actions_on_close: ParentActions::All(false),
        }
        .parent_form(true)
    }

    /// Sets the position in a menu. Negative values precede the tenant switcher.
    #[must_use]
    pub fn sort(mut self, sort: impl Into<Prop<i32>>) -> Self {
        self.sort = sort.into();
        self
    }

    pub(crate) fn name(&self) -> &str {
        self.component.key.as_deref().unwrap_or_default()
    }

    pub(crate) async fn is_authorized(&self, context: &Context) -> laravel::Result<bool> {
        match &self.component.authorized {
            Some(check) => check.resolve(context).await,
            None => Ok(true),
        }
    }

    /// Runs a registered user handler with server-derived input, without its UI lifecycle.
    pub(crate) async fn run_shared(
        &self,
        context: &Context,
        data: Map<String, Value>,
    ) -> laravel::Result<()> {
        let Some(Operation::Call(method, Call::Shared(registered))) = &self.operation else {
            return Err(laravel::Error::msg(
                "expected a shared action bound with for_user()",
            ));
        };
        if !registered(&context.panel.shared_actions) {
            return Err(laravel::abort(404));
        }
        #[cfg(feature = "database")]
        if self.record.is_some() || self.retryable {
            return Err(laravel::Error::msg("expected a non-retryable user action"));
        }
        method.call(context.clone(), data).await?;
        Ok(())
    }

    /// Only the presentation is needed when the owner supplies the operation and modal body.
    pub(crate) async fn trigger_presentation(
        mut self,
        context: &Context,
    ) -> laravel::Result<Value> {
        let mut props = render_trigger(
            Props::new(),
            context,
            &self.label,
            &self.icon,
            self.color.as_ref(),
            &self.triggers,
        )
        .await?
        .prop("disabled", &self.component.disabled, context)
        .await?;
        let attributes = attributes(
            &self.component.extra_attributes,
            self.component.id.as_deref(),
            context,
            context.state(),
        )
        .await?;
        if !attributes.is_empty() {
            props = props.insert("extraAttributes", attributes);
        }

        let mut trigger = json!(props.into_prepared());
        if let Some(mut modal) = self.component.surfaces.take_modal() {
            modal.with_default_heading(&self.label);
            let props = modal.props(context).await?;
            trigger["modal"] = json!({"props":props.values, "expressions":props.expressions});
        }
        Ok(trigger)
    }

    #[cfg(feature = "database")]
    pub(super) async fn resolve_label(&self, context: &Context) -> laravel::Result<String> {
        self.label.resolve(context).await
    }

    /// The label for text the server renders, or `None` when only the browser can evaluate it.
    #[cfg(feature = "agents")]
    pub(crate) async fn server_label(&self, context: &Context) -> laravel::Result<Option<String>> {
        if self.label.is_expression() {
            return Ok(None);
        }
        self.label.resolve(context).await.map(Some)
    }

    #[cfg(feature = "database")]
    pub(super) async fn run_confirmation(
        &self,
        context: &Context,
        label: &str,
        model_label: &str,
    ) -> laravel::Result<Value> {
        let default;
        let modal = if let Some(modal) = self.component.surfaces.configured_modal() {
            modal
        } else {
            default = match self.handler_kind {
                Some(
                    HandlerKind::BuiltIn(_, ResourceAbility::Delete)
                    | HandlerKind::Using(ResourceAbility::Delete),
                ) => Modal::new().heading(delete_action::heading(model_label)),
                _ => Modal::new(),
            };
            &default
        };
        let mut presentation = modal.presentation(context, Some(label)).await?;
        if let Some(color) = &self.color {
            presentation = presentation.prop("color", color, context).await?;
        }
        Ok(Value::Object(presentation.values))
    }

    // The labels of the action form's fields at the top of its state, which name their inputs
    // elsewhere. Layout components such as sections and grids don't add to an input's path.
    #[cfg(feature = "database")]
    pub(super) async fn input_labels(
        &self,
        context: &Context,
    ) -> laravel::Result<BTreeMap<String, String>> {
        use crate::schemas::Inner;

        let mut labels = BTreeMap::new();
        let Some(schema) = &self.schema else {
            return Ok(labels);
        };
        let mut pending: Vec<_> = schema
            .resolve(context)
            .await?
            .components
            .iter()
            .rev()
            .cloned()
            .collect();
        while let Some(component) = pending.pop() {
            match &*component.0 {
                Inner::Field(field) => {
                    let label = field.base().label.resolve(context).await?;
                    labels.entry(field.name().to_owned()).or_insert(label);
                }
                Inner::Node(node) if node.nested_state_path().is_none_or(str::is_empty) => {
                    let children = node.schema.resolve(context).await?;
                    pending.extend(children.components.iter().rev().cloned());
                }
                Inner::Node(_) | Inner::Form(_) => {}
            }
        }
        Ok(labels)
    }

    // Send the action's success popup and return its redirect outside the modal.
    #[cfg(feature = "database")]
    pub(super) async fn approved_run_feedback(
        &self,
        context: &Context,
    ) -> laravel::Result<Option<String>> {
        if let Some(feedback) = self.feedback.get("successNotification") {
            let notification = match feedback {
                Feedback::Title(title) => Notification::new()
                    .title(title.resolve(context).await?)
                    .success(),
                Feedback::Message(message) => message.resolve(context).await?,
            };
            notification.send_in(context.request(), context).await?;
        }
        if let Some(url) = &self.settings.success_redirect_url {
            return url.resolve(context).await.map(Some);
        }
        match self
            .prebuilt
            .as_ref()
            .and_then(|defaults| defaults.redirect.as_ref())
        {
            Some(url) => url.resolve(context).await,
            None => Ok(None),
        }
    }

    #[cfg(feature = "database")]
    pub(crate) async fn can_run_directly<A: 'static, M: Model>(
        &self,
        user: &A,
        record: &M,
    ) -> laravel::Result<bool> {
        match self.approval::<A, M>()? {
            Some(required) => {
                required
                    .direct(
                        user,
                        Some(record),
                        Some(&M::META.key.get(record).to_string()),
                    )
                    .await
            }
            None => Ok(true),
        }
    }

    pub(super) fn placement(&self) -> Self {
        #[cfg(not(feature = "database"))]
        return self.clone();
        #[cfg(feature = "database")]
        Self {
            api: None,
            approval: None,
            bulk_handler: None,
            result_guard: None,
            result_projection: None,
            requires_read_identifier: false,
            ..self.clone()
        }
    }

    fn replace_operation(&mut self, operation: Option<Operation>) {
        #[cfg(feature = "database")]
        if self
            .prebuilt
            .as_ref()
            .is_none_or(|defaults| defaults.view.is_none())
        {
            self.api = None;
            self.parent_relationship = None;
            self.approval = None;
            self.result_guard = None;
            #[cfg(feature = "agents")]
            {
                self.task = None;
            }
            self.result_projection = None;
            self.record = None;
            self.requires_read_identifier = false;
            self.requires_record_lock = false;
            self.prebuilt = None;
            self.source_form = None;
            self.registration = None;
            self.handler_kind = None;
            self.bulk_handler = None;
        }
        self.component.action_node().form_component_to_save = None;
        if !operation.as_ref().is_some_and(Operation::is_navigation) {
            self.closes = false;
        }
        self.operation = operation;
    }

    /// Attaches a typed handler for application code. This doesn't expose a browser method.
    #[must_use]
    pub fn handler<S: Signature, F: Handler<S>>(mut self, handler: F) -> ActionHandle<F, S> {
        self.replace_operation(Some(Operation::Unbound));
        ActionHandle::new(self, handler)
    }

    /// Runs a typed handler once with all selected records in one transaction.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn bulk_handler<A: Authenticatable, M: Model + Serialize, Args: 'static, I: 'static>(
        mut self,
        handler: impl for<'a> super::UiHandler<'a, A, (Vec<M>,), Args, I, ()> + Send + Sync + 'static,
    ) -> ActionHandle<BulkOnly<I>, ((A, M), Args, ())> {
        self.replace_operation(Some(Operation::Unbound));
        ActionHandle::from_parts(Arc::new(self), Arc::new(BulkOnly::default()))
            .bulk_handler(handler)
    }

    #[cfg(feature = "database")]
    pub(super) async fn authorize_selected<M: Model>(
        &self,
        context: &Context,
        model: &M,
    ) -> laravel::Result<()> {
        if let Some(guard) = &self.component.authorized
            && !guard
                .resolve(&context.for_record(Some(model.clone())))
                .await?
        {
            return Err(laravel::abort(403));
        }
        Ok(())
    }

    /// Enables durable attempts for a registered handler with explicit result authorization.
    ///
    /// # Panics
    /// Panics when called on a bound placement instead of the original action.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn retryable(mut self, enabled: bool) -> Self {
        assert!(
            !matches!(self.operation, Some(Operation::Call(_, Call::Shared(_)))),
            "configure retries on the registered action, not a placement"
        );
        self.retryable = enabled;
        self
    }

    #[cfg(feature = "database")]
    pub(super) fn with_receipts(mut self, receipts: BoundReceipts) -> Self {
        self.lifecycle.receipts = Some(receipts);
        self
    }

    #[cfg(feature = "database")]
    pub(super) fn with_approvals(mut self, approvals: ApprovalBinding) -> Self {
        self.lifecycle.approvals = Some(approvals);
        self
    }

    #[cfg(feature = "database")]
    pub(super) fn default_submit_label(&self, label: &'static str) -> Prop<String> {
        self.lifecycle.approvals.as_ref().map_or_else(
            || Prop::translated(label),
            |approval| approval.submit_label(label),
        )
    }

    #[cfg(feature = "database")]
    pub(super) fn review_form(&mut self, form: Form, readable: Prop<bool>) {
        let authorized = self.component.authorized.take();
        self.component.authorized = Some(Arc::new(Prop::from(move |context: Context| {
            let authorized = authorized.clone();
            let readable = readable.clone();
            async move {
                if let Some(guard) = authorized
                    && !guard.resolve(&context).await?
                {
                    return Ok(false);
                }
                readable.resolve(&context).await
            }
        })));
        self.fill = Some(Fill::Server(Box::new(form)));
        self.component.surfaces.modal().surface.lazy = Some(true);
    }

    #[cfg(feature = "database")]
    pub(crate) async fn allows_review<M: Model>(
        &self,
        context: &Context,
        record: &M,
    ) -> laravel::Result<bool> {
        self.is_available(&context.clone().with_fresh_record(record.clone()))
            .await
    }

    async fn is_available(&self, context: &Context) -> laravel::Result<bool> {
        if let Some(guard) = &self.component.authorized
            && !guard.resolve(context).await?
        {
            return Ok(false);
        }
        Ok(!self.component.hidden.resolve(context).await?
            && !self.component.disabled.resolve(context).await?)
    }

    #[cfg(feature = "database")]
    pub(super) fn resource_action(mut self, requires_record_lock: bool) -> Self {
        self.replace_operation(Some(Operation::Unbound));
        self.requires_record_lock = requires_record_lock;
        self
    }

    /// The JSON Schema properties and required field names of the input inferred from the
    /// fixed settings of the action's fields, keyed by field name, or `None` unless they're a
    /// fixed, flat list. Every interface maps them to its own names and validates input
    /// separately.
    #[cfg(feature = "database")]
    pub(crate) fn input_json_schema(&self) -> Option<(Map<String, Value>, Vec<String>)> {
        let schema = match self.schema.as_ref().map(Prop::value) {
            Some(None) => return None,
            schema => schema.flatten(),
        };
        let mut properties = Map::new();
        let mut required = Vec::new();
        for component in schema.iter().flat_map(|schema| schema.components.iter()) {
            let Inner::Field(field) = &*component.0 else {
                return None;
            };
            let name = field.name();
            if field.base().kind == "hidden" || field.item_schema().is_some() || name.contains('.')
            {
                return None;
            }

            // The API accepts and ignores values that the field doesn't submit.
            let Some(InputDescription {
                mut schema,
                required: is_required,
                nullable,
            }) = describe_input(&**field)
            else {
                continue;
            };
            if is_required {
                required.push(name.to_owned());
            }
            if nullable && let Some(kind) = schema.get_mut("type") {
                let nullable = Value::from("null");
                match kind {
                    Value::Array(kinds) if !kinds.contains(&nullable) => kinds.push(nullable),
                    Value::Array(_) => {}
                    kind if *kind != nullable => *kind = Value::Array(vec![kind.take(), nullable]),
                    _ => {}
                }
                if let Some(Value::Array(values)) = schema.get_mut("enum") {
                    values.push(Value::Null);
                }
            }
            properties.insert(name.to_owned(), schema);
        }
        Some((properties, required))
    }

    /// Suppresses the success notification, including a prebuilt action's default.
    #[must_use]
    pub fn without_success_notification_title(mut self) -> Self {
        self.feedback.remove("successNotification");
        self
    }

    /// Attaches a handler whose second argument is a scoped record, not application input.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn record_handler<A, M: Model, R, F>(
        mut self,
        handler: F,
    ) -> ActionHandle<F, ((A, M), (), R)>
    where
        F: AsyncFn(&A, M) -> laravel::Result<R>,
    {
        self.replace_operation(Some(Operation::Unbound));
        ActionHandle::new(self, handler)
    }

    /// A placement of this registered definition, which inspection traces back to it.
    pub(super) fn registered_placement(self: &Arc<Self>) -> Self {
        #[cfg_attr(
            not(feature = "database"),
            expect(unused_mut, reason = "only inspection reads the registration")
        )]
        let mut action = self.placement();
        #[cfg(feature = "database")]
        {
            action.registration = Some(Arc::downgrade(self));
        }
        action
    }

    #[cfg(feature = "database")]
    pub(super) fn with_handler_kind(mut self, kind: HandlerKind) -> Self {
        self.handler_kind = Some(kind);
        self
    }

    #[cfg(feature = "database")]
    pub(super) fn record_subject(&self) -> Option<&crate::Subject> {
        self.component.subject_binding()
    }

    #[cfg(feature = "database")]
    pub(crate) fn is_edit(&self) -> bool {
        matches!(self.resource_ability(), Some(ResourceAbility::Edit))
    }

    #[cfg(feature = "database")]
    pub(super) fn resource_ability(&self) -> Option<ResourceAbility> {
        match self.handler_kind? {
            HandlerKind::BuiltIn(_, ability) | HandlerKind::Using(ability) => Some(ability),
            HandlerKind::Function(_) => None,
        }
    }

    pub(super) fn bind(
        self: &Arc<Self>,
        method: Method,
        is_registered: impl Fn(&Actions) -> bool + Send + Sync + 'static,
    ) -> Self {
        let mut action = self.registered_placement();
        #[cfg(feature = "database")]
        {
            action.requires_read_identifier = self.requires_read_identifier;
        }
        action.operation = Some(Operation::Call(
            method,
            Call::Shared(Arc::new(is_registered)),
        ));
        action
    }

    #[cfg(feature = "database")]
    pub(super) fn file_action(mut self, file: super::files::FileAction) -> Self {
        self.component.action_node().file = Some(file);
        self
    }

    #[cfg(feature = "database")]
    pub(super) fn with_upload(mut self, upload: crate::Upload) -> Self {
        self.component = self.component.upload(upload);
        self
    }

    #[cfg(feature = "database")]
    pub(super) fn bind_bulk(mut self, method: Method, deselect: Prop<bool>) -> Self {
        // The conversion to a component consumes the settings inspection reports.
        let placement = Arc::new(self.clone());
        self.component.action_node().bulk = Some(placement);
        self.operation = Some(Operation::Call(method, Call::Bulk(deselect)));
        self
    }

    #[cfg(feature = "database")]
    pub(super) fn inherit_save_settings(&mut self, action: &mut ActionForm) {
        // Start the placement with the definition's defaults so an explicit removal
        // is distinct from leaving the placement unchanged.
        match action.notification.take() {
            Some(notification) => self.feedback.insert("successNotification", notification),
            None => self.feedback.remove("successNotification"),
        };
        self.settings.success_redirect_url = action.redirect.take();
    }

    #[cfg(feature = "database")]
    pub(super) fn with_submit_form(mut self, mut form: Form, another: Option<Self>) -> Self {
        self.inherit_save_settings(Arc::make_mut(
            form.action.as_mut().expect("bound action form"),
        ));
        // The registered schema is already part of the form. Reject only placement overrides.
        self.schema = None;
        self.submit_form = Some(Box::new((form, another)));
        self
    }

    #[cfg(feature = "database")]
    fn page_destination(&self) -> Option<&'static str> {
        if self.component.surfaces.has_modal()
            || self.parent_relationship.is_some()
            || self.destination.is_some()
        {
            return None;
        }
        let name = match self.resource_ability()? {
            ResourceAbility::Create => "create",
            ResourceAbility::Edit => "edit",
            ResourceAbility::View => "view",
            _ => return None,
        };
        (!matches!(self.source, Source::Registered)
            || self
                .registration
                .as_ref()
                .and_then(Weak::upgrade)
                .is_some_and(|action| action.name() == name))
        .then_some(name)
    }

    #[cfg(feature = "database")]
    fn navigate(&mut self, url: Prop<String>) {
        // Retain the subject and policy but never mount or execute the form behind a link.
        self.operation = Some(Operation::Navigate(url));
        self.component.surfaces.take_modal();
        self.cancel_parent_actions = ParentActions::All(false);
        self.submit_form = None;
        self.schema = None;
        self.fill = None;
        self.feedback.remove("successNotification");
        self.settings.success_redirect_url = None;
        if let Some(defaults) = &mut self.prebuilt {
            defaults.view = None;
            defaults.heading = None;
        }
    }

    #[cfg(feature = "database")]
    fn place_host_action(mut self) -> Result<Self, Component> {
        if self.inline.is_some()
            || self.prebuilt.is_some()
            || (self.source_form.is_some() && matches!(self.source, Source::Registered))
        {
            let original = Arc::new(self.clone());
            if let Some(inline) = &self.inline {
                if let Some(binding) = inline.standalone {
                    self = (binding.place)(self, None).expect("invalid standalone action");
                } else {
                    self.component.props = NodeProps::Invalid(match self.resource_ability() {
                        Some(ResourceAbility::View) => {
                            "provide a record or a model-backed host for the view action"
                        }
                        _ => "place the source action on a source-backed resource page or table",
                    });
                    self.component.action_node().host_action = Some(original);
                    return Err(self.component.into());
                }
            }
            if let Some(url) = self.destination.take() {
                self.navigate(url);
            }
            self.component.action_node().host_action = Some(original);
        }
        Ok(self)
    }

    #[cfg(feature = "database")]
    pub(crate) fn into_create_page_form<M: Model + Serialize, A: Authenticatable>(
        mut self,
        identity: Arc<()>,
        index: Prop<String>,
        redirect: Prop<String>,
    ) -> Form {
        assert!(
            matches!(self.resource_ability(), Some(ResourceAbility::Create)),
            "register CreateAction::new() on the resource to use a create page"
        );
        let (mut form, another) = *self
            .submit_form
            .take()
            .expect("register CreateAction::new() on the resource to use a create page");
        self.fill_action_form(&mut form);
        self.settings.success_redirect_url.get_or_insert(redirect);
        self.apply_save_settings(&mut form);
        ActionForm::on_create_page::<M, A>(form.key(self.name()), another, identity, index)
    }

    #[cfg(feature = "database")]
    pub(crate) fn into_edit_page_form(
        mut self,
        index: Prop<String>,
        redirect: Prop<EditDestination>,
    ) -> Form {
        assert!(
            self.is_edit(),
            "register EditAction::new() on the resource to use an edit page"
        );
        let (mut form, _) = *self
            .submit_form
            .take()
            .expect("register EditAction::new() on the resource to use an edit page");
        self.fill_action_form(&mut form);
        self.apply_save_settings(&mut form);
        form.edit_page_redirect = Some(redirect);
        form.key(self.name())
            .submit_action_label(Prop::translated(
                "filament-panels::resources/pages/edit-record.form.actions.save.label",
            ))
            .submit_action(|action: Self| action.key_bindings(["mod+s"]))
            .footer(Schema::start([ActionForm::cancel(
                index,
                "filament-panels::resources/pages/edit-record.form.actions.cancel.label",
            )]))
    }

    #[cfg(feature = "database")]
    fn apply_save_settings(&mut self, form: &mut Form) {
        let action = Arc::make_mut(form.action.as_mut().expect("bound action form"));
        action.limit = self.lifecycle.limit.take();
        action.notification = self.feedback.remove("successNotification");
        action.redirect = self.settings.success_redirect_url.take();
    }

    #[cfg(feature = "database")]
    pub(super) fn fill_action_form(&self, form: &mut Form) {
        Fill::apply_to_form(self.fill.clone(), form, None);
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

    /// Resets the form to its opening state after success, retaining the listed field paths.
    #[must_use]
    pub fn reset_form_after_submit<'a>(
        mut self,
        retain: impl IntoIterator<Item = &'a str>,
    ) -> Self {
        self.reset_form_after_submit = Some(retain.into_iter().map(str::to_owned).collect());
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
        self.component.action_node().parent_form = Some(form.into());
        self
    }

    /// Blocks even read-only methods, such as opening a modal, while the owner is disabled.
    #[must_use]
    pub fn requires_enabled_owner(mut self, condition: bool) -> Self {
        self.component.action_node().requires_enabled_owner = condition;
        self
    }

    /// Validates the owner before opening a modal and before execution, without saving it.
    #[must_use]
    pub fn validate_parent_form(mut self, enabled: bool) -> Self {
        self.lifecycle.validate_parent = enabled;
        self
    }

    /// Makes the owning table's validated filters available through [`Context::table_filters`].
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn access_table_filters(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        assert!(
            !condition.is_expression(),
            "table filter access does not support form expressions"
        );
        self.lifecycle.access_table_filters = Some(condition);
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

    /// Runs before committing whenever the handler returns `Ok`, even if it reports a failure.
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

    pub(crate) fn modal_button(key: &'static str, label: &'static str) -> Self {
        let mut action = Self::new(key).label(Prop::translated(label));
        action.modal_label = Some(key);
        action
    }

    /// Addresses this placement by a different key without changing its label.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        self.component = self.component.key(key);
        self
    }

    crate::component_builders!(@placement);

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

    /// Hides only the button, so another action can still open the dialog, or a notification
    /// button can still run the action.
    #[must_use]
    pub fn hidden_trigger(mut self, hidden: bool) -> Self {
        self.hidden_trigger = hidden;
        self
    }

    /// Sets HTML attributes for the button, replacing those set before, as
    /// [`CustomComponent::extra_attributes`] takes them.
    #[must_use]
    pub fn extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.component = self.component.extra_attributes(attributes);
        self
    }

    /// Adds HTML attributes for the button to those set before, as
    /// [`CustomComponent::merge_extra_attributes`] does.
    #[must_use]
    pub fn merge_extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.component = self.component.merge_extra_attributes(attributes);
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

    /// Sets whether the action grows inside a flex layout. Actions keep their natural width by
    /// default.
    #[must_use]
    pub fn grow(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.component = self.component.grow(condition);
        self
    }

    /// Restores the default, so the action keeps its natural width inside a flex layout.
    #[must_use]
    pub fn without_grow(mut self) -> Self {
        self.component = self.component.without_grow();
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
        self.replace_operation(Some(Operation::Navigate(url.into())));
        self
    }

    /// Whether the operation navigates to a URL that isn't blank.
    fn navigates(&self) -> bool {
        matches!(
            &self.operation,
            Some(Operation::Navigate(url)) if url.value().is_none_or(|url| !url.trim().is_empty())
        )
    }

    /// Records whether the placement only navigates and whether its dialog opens from a URL,
    /// for tables and global search to read after it becomes a component.
    fn describe_url_behavior(&mut self) {
        let is_url_action = self.navigates()
            && self.component.methods.is_empty()
            && self.component.surfaces.is_empty();
        #[cfg(feature = "database")]
        let opens_from_url = self
            .settings
            .open_from_url
            .as_ref()
            .is_some_and(|condition| condition.value() != Some(&false));
        let node = self.component.action_node();
        node.is_url_action = is_url_action;
        #[cfg(feature = "database")]
        {
            node.opens_from_url = opens_from_url;
        }
    }

    /// Restricts a standalone trigger to navigation, without a component method endpoint.
    pub(crate) fn url_only(mut self) -> Self {
        let navigates = self.navigates();
        self.component = self.component.validate_using(move |component| {
            if navigates && component.methods.is_empty() && component.surfaces.is_empty() {
                Ok(())
            } else {
                Err(vec![
                    "use a URL action without methods or modals".to_owned(),
                ])
            }
        });
        self
    }

    /// Replaces the operation. With a form, the method receives validated data
    /// instead of untrusted method arguments and must be a [`Method::write`].
    #[must_use]
    pub fn action(mut self, method: Method) -> Self {
        self.replace_operation(Some(Operation::Call(method, Call::Method)));
        self
    }

    /// Validates and saves one component of the enclosing form, by its key relative
    /// to the form. Target the whole repeater rather than a component in an item.
    ///
    /// # Panics
    ///
    /// Panics if the key is empty.
    #[must_use]
    pub fn save_form_component_only(mut self, key: impl Into<String>) -> Self {
        let key = key.into();
        assert!(!key.trim().is_empty(), "a form component key is required");
        let target = key.clone();
        self = self.action(
            Method::write(move |context, arguments: Map<String, Value>| {
                let key = target.clone();
                async move {
                    let form = context.writing_form.as_ref().ok_or_else(|| {
                        laravel::Error::msg(
                            "saving a form component requires an action inside a form",
                        )
                    })?;
                    form.save(&key, arguments).await
                }
            })
            .settle_updates(true),
        );
        self.component.action_node().form_component_to_save = Some(key);
        self
    }

    /// Clears the operation and any form refresh configured on it.
    #[must_use]
    pub fn without_action(mut self) -> Self {
        self.replace_operation(None);
        self.component.action_node().refresh_form = None;
        self
    }

    pub(crate) fn repeater_action(mut self, method: Method, operation: &'static str) -> Self {
        self.replace_operation(Some(Operation::Call(method, Call::Repeater(operation))));
        self
    }

    /// Submits the enclosing form. In a modal footer, submits the primary form
    /// or confirms the opening operation.
    #[must_use]
    pub fn submit(mut self) -> Self {
        self.replace_operation(Some(Operation::Submit(None)));
        self
    }

    /// Submits the form with this exact local key.
    #[must_use]
    pub fn submit_form(mut self, key: impl Into<String>) -> Self {
        self.replace_operation(Some(Operation::Submit(Some(key.into()))));
        self
    }

    /// Refreshes the enclosing or primary modal form without submitting it. With an
    /// `action()` handler, refreshes only after it succeeds. Unsaved edits are kept.
    #[must_use]
    pub fn refresh(mut self) -> Self {
        self.component.action_node().refresh_form = Some(RefreshForm::default());
        self
    }

    /// Refreshes the protected edit form with this exact local key.
    #[must_use]
    pub fn refresh_form(mut self, key: impl Into<String>) -> Self {
        self.component.action_node().refresh_form = Some(RefreshForm {
            form: Some(key.into()),
            only: None,
        });
        self
    }

    /// Limits the refresh to these state paths and their children. Without an explicit
    /// target, uses the enclosing form or the modal's primary form.
    #[must_use]
    pub fn refresh_form_only(mut self, paths: impl IntoIterator<Item = impl Into<String>>) -> Self {
        self.component
            .action_node()
            .refresh_form
            .get_or_insert_default()
            .only = Some(paths.into_iter().map(Into::into).collect());
        self
    }

    /// Dismisses the current surface, or the notification after its button opens a URL,
    /// dispatches an event or runs a page action.
    #[must_use]
    pub fn close(mut self) -> Self {
        if !self
            .operation
            .as_ref()
            .is_some_and(Operation::is_navigation)
        {
            self.replace_operation(None);
        }
        self.closes = true;
        self
    }

    /// Runs the action with this button's key, or the full key, on the page at the URL. Only
    /// notification buttons can run page actions.
    #[must_use]
    pub fn page(mut self, url: impl Into<Prop<String>>) -> Self {
        self.replace_operation(Some(Operation::Page(url.into())));
        self
    }

    /// Dispatches a browser event on `window`. Only notification buttons can dispatch events.
    ///
    /// # Panics
    ///
    /// Panics if the event name is empty.
    #[must_use]
    pub fn dispatch(mut self, event: impl Into<String>) -> Self {
        let event = event.into();
        assert!(!event.is_empty(), "a dispatched event needs a name");
        self.replace_operation(Some(Operation::Dispatch(event)));
        self
    }

    /// Sets the `detail` of the event the button [dispatches](Self::dispatch).
    ///
    /// # Panics
    ///
    /// Panics if the data isn't a JSON object.
    #[must_use]
    pub fn dispatch_data(mut self, data: Value) -> Self {
        let Value::Object(data) = data else {
            panic!("dispatched event data must be a JSON object");
        };
        self.dispatch_data = data;
        self
    }

    /// Marks a stored notification as read after its button is used.
    #[must_use]
    pub fn mark_as_read(mut self, condition: bool) -> Self {
        self.marks_as_read = condition;
        self
    }

    /// Marks a stored notification as unread after its button is used.
    #[must_use]
    pub fn mark_as_unread(mut self, condition: bool) -> Self {
        self.marks_as_unread = condition;
        self
    }

    /// The button a notification shows below its content, which can't run code of its own.
    pub(crate) async fn notification_props(&self, context: &Context) -> laravel::Result<Value> {
        let name = self.name();
        if name.is_empty() {
            return Err(laravel::Error::msg("an action needs a key"));
        }
        if self.runs_code_or_opens_modal() {
            return Err(laravel::Error::msg(format!(
                "notification button \"{name}\" can open a URL, dispatch a browser event or run an action on a page, but can't run its own handler or open a modal"
            )));
        }
        if self.marks_as_read && self.marks_as_unread {
            return Err(laravel::Error::msg(format!(
                "notification button \"{name}\" can't mark the notification as both read and unread"
            )));
        }
        if !self.dispatch_data.is_empty() && !matches!(self.operation, Some(Operation::Dispatch(_)))
        {
            return Err(laravel::Error::msg(format!(
                "notification button \"{name}\" sets event data without dispatch()"
            )));
        }

        let mut triggers = self.triggers.clone();
        triggers.set_default(Link::new().size(Size::Small).into());
        let mut props = render_trigger(
            Props::new().insert("name", name),
            context,
            &self.label,
            &self.icon,
            self.color.as_ref(),
            &triggers,
        )
        .await?
        .prop("disabled", &self.component.disabled, context)
        .await?;
        let mut expressions = !props.expressions.is_empty();
        match &self.operation {
            Some(Operation::Navigate(url)) => {
                expressions |= url.is_expression();
                let url = url.resolve(context).await?;
                if !url.trim().is_empty() {
                    props = props.insert("url", url);
                }
            }
            Some(Operation::Page(url)) => {
                expressions |= url.is_expression();
                let url = url.resolve(context).await?;
                if !url.trim().is_empty() {
                    props = props.insert("page", json!({ "url": url, "action": name }));
                }
            }
            Some(Operation::Dispatch(event)) => {
                let mut dispatch = json!({ "event": event });
                if !self.dispatch_data.is_empty() {
                    dispatch["data"] = Value::Object(self.dispatch_data.clone());
                }
                props = props.insert("dispatch", dispatch);
            }
            _ => {}
        }
        for (flag, enabled) in [
            ("close", self.closes),
            ("markAsRead", self.marks_as_read),
            ("markAsUnread", self.marks_as_unread),
        ] {
            if enabled {
                props = props.insert(flag, true);
            }
        }
        for (flag, setting) in [
            ("openUrlInNewTab", &self.settings.open_url_in_new_tab),
            ("postToUrl", &self.settings.post_to_url),
        ] {
            if let Some(setting) = setting {
                expressions |= setting.is_expression();
                if setting.resolve(context).await? {
                    props = props.insert(flag, true);
                }
            }
        }
        if expressions {
            return Err(laravel::Error::msg(format!(
                "notification button \"{name}\" can't use expressions"
            )));
        }

        let mut values = props.values;
        values.retain(|_, value| !value.is_null());
        Ok(Value::Object(values))
    }

    /// Whether the action has a handler, a form refresh or a modal of its own, which a
    /// notification button can't carry.
    fn runs_code_or_opens_modal(&self) -> bool {
        #[cfg(feature = "database")]
        let prebuilt_form = self.submit_form.is_some()
            || self
                .prebuilt
                .as_ref()
                .is_some_and(|defaults| defaults.view.is_some());
        #[cfg(not(feature = "database"))]
        let prebuilt_form = false;
        matches!(
            self.operation,
            Some(Operation::Unbound | Operation::Call(..) | Operation::Submit(_))
        ) || prebuilt_form
            || self.lifecycle.before.is_some()
            || self.lifecycle.after.is_some()
            || self
                .component
                .action
                .as_ref()
                .is_some_and(|node| node.refresh_form.is_some())
            || self.schema.is_some()
            || !self.component.surfaces.is_empty()
            || !self.component.methods.is_empty()
            || self
                .requires_confirmation
                .as_ref()
                .is_some_and(|required| required.value() != Some(&false))
    }

    /// Whether a notification leaves the button out, for whoever sends it.
    pub(crate) async fn is_hidden_from_notification(
        &self,
        context: &Context,
    ) -> laravel::Result<bool> {
        Ok(!self.is_authorized(context).await? || self.component.hidden.resolve(context).await?)
    }

    /// Asks before running a simple operation. Content and form modals always open.
    #[must_use]
    pub fn requires_confirmation(mut self, required: impl Into<Prop<bool>>) -> Self {
        self.requires_confirmation = Some(required.into());
        self
    }

    /// Whether this action declares a schema, even an empty one. A confirmation alone doesn't.
    #[must_use]
    pub fn has_action_schema(&self) -> bool {
        self.schema.is_some()
    }

    /// Resolves an embedded writing action for a field's default actions. Call this with
    /// the current context on every request so an unavailable action can't be opened or applied.
    ///
    /// # Errors
    ///
    /// Returns an error when the action validates its parent form, doesn't write, has no modal
    /// or can't be configured, or when its availability or confirmation can't be resolved.
    pub async fn action_form_modal(&self, context: &Context) -> laravel::Result<ActionFormModal> {
        if self.lifecycle.validate_parent {
            return Err(laravel::Error::msg(
                "an embedded action cannot use validate_parent_form()",
            ));
        }
        if !self.is_available(context).await? {
            return Ok(ActionFormModal::Unavailable);
        }
        let mut action = if self.has_action_schema() {
            self.clone()
        } else {
            let Some(required) = &self.requires_confirmation else {
                return Ok(ActionFormModal::Immediate);
            };
            if !required.resolve(context).await? {
                return Ok(ActionFormModal::Immediate);
            }
            self.clone().schema(Schema::default())
        };
        if !matches!(&action.operation, Some(Operation::Call(method, _)) if method.mode.writes()) {
            return Err(laravel::Error::msg(
                "an embedded action form requires a writing action",
            ));
        }
        action.configure().map_err(laravel::Error::msg)?;
        let modal = action
            .component
            .surfaces
            .take_modal()
            .ok_or_else(|| laravel::Error::msg("an embedded action form requires a modal"))?;
        Ok(ActionFormModal::Dialog {
            name: action.name().to_owned(),
            modal: Box::new(modal),
        })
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

    /// Pass a [`Modal`](crate::schemas::Modal) to replace the dialog, or a closure such as
    /// `|modal: Modal| modal.heading("Leave?")` to customize the current or default dialog.
    /// Each closure runs once, immediately. The action's operation, confirmation condition,
    /// schema and fill are independent of these settings.
    #[must_use]
    pub fn modal(mut self, modal: impl ModalConfiguration) -> Self {
        let current = self.component.surfaces.take_modal();
        self.component
            .surfaces
            .set("modal".into(), Some(modal.configure(current)));
        self
    }

    /// Removes the dialog without changing the action's schema, fill, operation or
    /// confirmation condition.
    #[must_use]
    pub fn without_modal(mut self) -> Self {
        self.component.surfaces.set("modal".into(), None);
        self
    }

    /// Sets modal content, or an isolated input schema for a writing action. A closure
    /// receives the opening [`Context`] and returns the schema.
    #[must_use]
    pub fn schema<Kind>(self, schema: impl Into<ComponentSchema<Kind>>) -> Self {
        self.form_schema(schema.into().0)
    }

    /// Replaces the action schema with a wizard. A callback resolves the steps from the draft.
    #[must_use]
    pub fn steps<Kind>(mut self, steps: impl Into<WizardSteps<Kind>>) -> Self {
        self.schema = Some(steps.into().0);
        self.wizard.get_or_insert_default().enabled = true;
        self
    }

    /// Starts the action's wizard at this one-based position among visible steps.
    #[must_use]
    pub fn start_on_step(mut self, step: impl Into<Prop<usize>>) -> Self {
        self.wizard.get_or_insert_default().start = Some(step.into());
        self
    }

    /// Allows free navigation without skipping final validation.
    #[must_use]
    pub fn skippable_steps(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.wizard.get_or_insert_default().skippable = Some(condition.into());
        self
    }

    /// Customizes the wizard after applying the action's settings.
    #[must_use]
    pub fn modify_wizard_using(
        mut self,
        modify: impl Fn(Wizard) -> Wizard + Send + Sync + 'static,
    ) -> Self {
        self.wizard.get_or_insert_default().modify = Some(Arc::new(modify));
        self
    }

    /// Removes the wizard customization without changing its steps or other settings.
    #[must_use]
    pub fn without_modify_wizard_using(mut self) -> Self {
        if let Some(settings) = &mut self.wizard {
            settings.modify = None;
        }
        self
    }

    /// Removes the action schema without changing the form fill or modal settings.
    #[must_use]
    pub fn without_schema(mut self) -> Self {
        self.schema = None;
        self
    }

    pub(crate) fn form_schema(mut self, schema: Prop<Schema>) -> Self {
        if let Some(settings) = &mut self.wizard {
            settings.enabled = false;
        }
        self.schema = Some(schema);
        self
    }

    pub(super) fn action_schema(&self) -> Option<Prop<Schema>> {
        let schema = self.schema.clone()?;
        let Some(settings) = self.wizard.as_ref().filter(|settings| settings.enabled) else {
            return Some(schema);
        };
        let mut wizard = Wizard::from_schema(schema).contained(false);
        if let Some(start) = &settings.start {
            wizard = wizard.start_on_step(start.clone());
        }
        if let Some(skippable) = &settings.skippable {
            wizard = wizard.skippable(skippable.clone());
        }
        if let Some(modify) = &settings.modify {
            wizard = modify(wizard);
        }
        Some(Prop::fixed(Schema::new([wizard.uses_form_actions()])))
    }

    /// Replaces the initial fill with browser bindings applied on opening, or with a loader
    /// in the opening owner's context.
    #[must_use]
    pub fn fill_form<Kind>(mut self, fill: impl Into<FormFill<Kind>>) -> Self {
        self.fill = Some(fill.into().0);
        self
    }

    /// Opens the form with untrusted edits from a named argument, not a trusted server fill.
    #[must_use]
    pub fn fill_form_from_argument(mut self, name: impl Into<String>) -> Self {
        self.fill = Some(Fill::Argument(name.into()));
        self
    }

    /// Removes the initial form fill without changing the action schema.
    #[must_use]
    pub fn without_fill_form(mut self) -> Self {
        self.fill = None;
        self
    }

    fn validate(&self) -> Result<(), &'static str> {
        if self.component.key.as_deref().is_none_or(str::is_empty) {
            return Err("an action needs a key");
        }
        if matches!(
            self.operation,
            Some(Operation::Page(_) | Operation::Dispatch(..))
        ) || self.marks_as_read
            || self.marks_as_unread
            || !self.dispatch_data.is_empty()
        {
            return Err(
                "page(), dispatch(), dispatch_data(), mark_as_read() and mark_as_unread() only work on notification buttons",
            );
        }
        if self.closes && matches!(self.operation, Some(Operation::Navigate(_))) {
            return Err("close() cannot be combined with url() outside a notification");
        }
        if self.closes
            && self
                .component
                .action
                .as_ref()
                .is_some_and(|node| node.refresh_form.is_some())
        {
            return Err(
                "refresh() and refresh_form() cannot be combined with submit(), close() or url()",
            );
        }
        if matches!(self.operation, Some(Operation::Unbound)) {
            return Err(
                "bind a shared action with for_subject() or for_user() before placing it in a schema",
            );
        }
        if self.reset_form_after_submit.is_some()
            && !matches!(self.operation, Some(Operation::Submit(_)))
        {
            return Err("reset_form_after_submit() requires a submit action");
        }
        if (self.lifecycle.before.is_some() || self.lifecycle.after.is_some())
            && !matches!(self.operation, Some(Operation::Call(..)))
        {
            return Err("before() and after() require an action handler");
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
            && (self.closes
                || matches!(
                    self.operation,
                    Some(Operation::Submit(_) | Operation::Navigate(_))
                ))
        {
            return Err("only an independent action can cancel parent actions on success");
        }
        #[cfg(feature = "database")]
        if matches!(self.fill, Some(Fill::Argument(_)))
            && (self.submit_form.is_some()
                || self
                    .prebuilt
                    .as_ref()
                    .is_some_and(|defaults| defaults.view.is_some()))
        {
            return Err("fill_form_from_argument() cannot fill a create, edit or view record form");
        }
        if let Some(Fill::Argument(name)) = &self.fill
            && (name.trim().is_empty()
                || self.schema.is_none()
                || !matches!(&self.operation, Some(Operation::Call(method, _)) if method.mode.writes()))
        {
            return Err(
                "fill_form_from_argument() requires an argument name, a schema and a writing action",
            );
        }
        let has_form = self.schema.is_some();
        #[cfg(feature = "database")]
        let has_form = has_form || self.submit_form.is_some();
        #[cfg(feature = "database")]
        if self
            .prebuilt
            .as_ref()
            .is_some_and(|defaults| defaults.view.is_some())
        {
            return Ok(());
        }
        if self.fill.is_some() && (!has_form || (self.operation.is_none() && !self.closes)) {
            return Err("filling an action form requires a schema and a writing action");
        }
        Ok(())
    }

    fn configure(&mut self) -> Result<Props, &'static str> {
        self.validate()?;
        #[cfg(feature = "database")]
        if let Some(prebuilt) = &self.prebuilt {
            prebuilt.configure(&mut self.component, self.requires_confirmation.as_ref());
        }
        let validate_parent = self.lifecycle.validate_parent;
        let mut props = Props::new();
        if let Some(arguments) = self.arguments.take() {
            props = props.insert("arguments", arguments);
        }
        if let Some(paths) = self.reset_form_after_submit.take() {
            props = props.insert("resetFormAfterSubmit", paths);
        }
        #[cfg(feature = "database")]
        {
            if self.component.is_bulk_action() {
                props = props.insert("bulk", true);
            }
            if matches!(self.operation, Some(Operation::Call(_, Call::Shared(_))))
                && let Some(receipts) = &self.lifecycle.receipts
            {
                let node = self.component.action_node();
                node.result_resource.clone_from(&receipts.record_resource);
                self.component
                    .methods
                    .insert("actionResult".to_owned(), receipts.result.clone());
                if self.retryable {
                    props = props.insert("retryable", true);
                }
            } else if self.retryable {
                return Err(
                    "retryable actions require a registered resource handler with authorize_result_using()",
                );
            }
        }
        if let Some(refresh) = &self.component.action_node().refresh_form {
            if matches!(
                self.operation,
                Some(Operation::Submit(_) | Operation::Navigate(_))
            ) {
                return Err(
                    "refresh() and refresh_form() cannot be combined with submit(), close() or url()",
                );
            }
            if self.schema.is_some()
                && !matches!(&self.operation, Some(Operation::Call(method, _)) if method.mode.writes())
            {
                return Err("refresh_form() with an action schema requires a writing action");
            }
            let mut target =
                json!({"form": refresh.form.as_deref().map_or(Value::Bool(true), Value::from)});
            if let Some(paths) = &refresh.only {
                if paths.iter().any(|path| path.trim().is_empty()) {
                    return Err("refresh_form_only() requires non-empty state paths");
                }
                target["only"] = json!(paths);
            }
            props = props.insert("refreshForm", target);
        }
        #[cfg(feature = "database")]
        let approvals = self.lifecycle.approvals.clone();
        self.configure_operation()?;
        if self.closes || matches!(self.operation, Some(Operation::Submit(_))) {
            self.component.action_node().parent_form = None;
        }

        if validate_parent {
            props = props.insert("validateParentForm", true);
        }
        if self.component.surfaces.has_modal() {
            let modal = self.component.surfaces.modal();
            #[cfg(feature = "database")]
            if let Some(approval) = approvals {
                modal.with_submit_defaults(approval.submit_label(modal.submit_label()), None);
            }
            #[cfg(feature = "database")]
            if let Some(heading) = self
                .prebuilt
                .as_ref()
                .and_then(|defaults| defaults.heading.as_ref())
            {
                modal.with_default_heading(heading);
            }
            modal.with_default_heading(&self.label);
            props = props.insert("surface", "modal");
            if validate_parent {
                self.component.methods.insert(
                    "validateParentForm".to_owned(),
                    Method {
                        mode: MethodMode::Write,
                        validate_parent: true,
                        settle_pending: false,
                        function: Arc::new(|_, _| Box::pin(async { Ok(Value::Null.into()) })),
                    },
                );
            }
        }
        Ok(props)
    }

    fn modal_props(&self, mut props: Props) -> Props {
        let has_modal = self.component.surfaces.has_modal();
        if has_modal || self.name().contains('.') {
            props = props.insert("actionName", &self.component.key);
        }
        // A notification button can still run a server action without a modal.
        if self.hidden_trigger && (has_modal || matches!(self.operation, Some(Operation::Call(..))))
        {
            props = props.insert("hiddenTrigger", true);
        }
        if let Some(label) = self.modal_label {
            props = props.insert("modalLabel", label);
        }
        for (name, target) in [
            ("cancelParentActions", &self.cancel_parent_actions),
            (
                "cancelParentActionsOnClose",
                &self.cancel_parent_actions_on_close,
            ),
        ] {
            if !matches!(target, ParentActions::All(false)) {
                props = props.insert(name, target);
            }
        }
        props
    }

    /// A repeater collapses and expands its items, and a checkbox list checks and unchecks its
    /// options, in the browser, which never calls the handler, so those actions can't open a
    /// modal.
    fn reject_browser_modal(&self) -> Result<(), &'static str> {
        let Some(Operation::Call(_, Call::Repeater(operation))) = &self.operation else {
            return Ok(());
        };
        let opens_modal = self.schema.is_some()
            || self.component.surfaces.has_modal()
            || self
                .requires_confirmation
                .as_ref()
                .is_some_and(|required| required.value() != Some(&false));
        if !opens_modal {
            return Ok(());
        }
        match *operation {
            "collapse" => {
                Err("a repeater's collapse action runs in the browser, so it can't open a modal")
            }
            "expand" => {
                Err("a repeater's expand action runs in the browser, so it can't open a modal")
            }
            "collapseAll" => {
                Err("a repeater's collapseAll action runs in the browser, so it can't open a modal")
            }
            "expandAll" => {
                Err("a repeater's expandAll action runs in the browser, so it can't open a modal")
            }
            "selectAll" => Err(
                "a checkbox list's selectAll action runs in the browser, so it can't open a modal",
            ),
            "deselectAll" => Err(
                "a checkbox list's deselectAll action runs in the browser, so it can't open a modal",
            ),
            _ => Ok(()),
        }
    }

    fn configure_call(&mut self) {
        if let Some(Operation::Call(method, call)) = &mut self.operation {
            let validated = self.schema.is_some();
            #[cfg(feature = "database")]
            let receipts = self.lifecycle.receipts.take();
            #[cfg(feature = "database")]
            let approvals = self.lifecycle.approvals.take();
            #[cfg(feature = "database")]
            let requires_approval = approvals.is_some();
            #[cfg(not(feature = "database"))]
            let requires_approval = false;
            // Check the limit before a receipt is claimed or an approval is reserved.
            #[cfg(feature = "database")]
            let limit = (receipts.is_some() || requires_approval)
                .then(|| self.lifecycle.limit.take())
                .flatten();
            *method = mem::take(&mut self.lifecycle).wrap(
                method.clone(),
                validated,
                call.clone(),
                requires_approval,
            );
            #[cfg(feature = "database")]
            if let Some(prebuilt) = &self.prebuilt {
                prebuilt.guard(method);
            }
            #[cfg(feature = "database")]
            if let Some(record) = &self.record {
                *method = (record.wrap)(method.clone(), validated);
            }
            #[cfg(feature = "database")]
            if let Some(approvals) = &approvals {
                approvals.wrap_run(method, validated);
            }
            #[cfg(feature = "database")]
            if let Call::Shared(registered) = call {
                BoundReceipts::wrap(
                    method,
                    receipts,
                    self.retryable,
                    validated,
                    Arc::clone(registered),
                    limit,
                );
                ApprovalBinding::wrap(method, approvals, validated, Arc::clone(registered));
            }
            #[cfg(feature = "database")]
            if let Some(prebuilt) = &self.prebuilt {
                prebuilt.report_failure(method);
            }
            #[cfg(feature = "database")]
            Lifecycle::settle(method);
        }
    }

    #[cfg(feature = "database")]
    fn configure_save_form(
        &mut self,
        mut form: Form,
        another: Option<Self>,
    ) -> Result<(), &'static str> {
        let Some(Operation::Call(method, Call::Shared(_))) = self.operation.take() else {
            return Err("a bound form action requires its registered handler");
        };
        // Persistence writes before the modal handoff, so wrapping the handoff would
        // run a halting hook after commit. Hooks belong to the registered transaction.
        if self.lifecycle.before.is_some() || self.lifecycle.after.is_some() {
            return Err(if form.protects_against_conflicts {
                "configure before() and after() on EditAction before registration"
            } else {
                "configure before() and after() on CreateAction before registration"
            });
        }
        if self.lifecycle.validate_parent || self.lifecycle.transaction {
            return Err("a form action owns its validation and database transaction");
        }
        let replicate = matches!(self.resource_ability(), Some(ResourceAbility::Replicate));
        // A replicate dialog opens even without a form, so a confirmation only describes it.
        let confirmation = if replicate {
            self.requires_confirmation.take()
        } else if self.requires_confirmation.is_some() {
            return Err("a form action always opens its form, so it cannot require confirmation");
        } else {
            None
        };
        self.apply_save_settings(&mut form);
        let gray = self.color.as_ref().and_then(Prop::value) == Some(&Color::Gray);
        let modal = self.component.surfaces.modal();
        if replicate && gray {
            modal.default_submit_color = Some(Color::Primary);
        }
        if self.schema.is_some()
            || modal.surface.has_body()
            || modal.surface.apply.is_some()
            || !modal.surface.fill.is_empty()
        {
            return Err(if form.protects_against_conflicts {
                "configure the form, fill and handler on EditAction before registration"
            } else if replicate {
                "configure the form, fill and handler on ReplicateAction before registration"
            } else {
                "configure the form, fill and handler on CreateAction before registration"
            });
        }
        Fill::apply_to_form(self.fill.take(), &mut form, Some(modal));
        modal.surface.apply = Some(("form".to_owned(), method));
        if let Some(required) = confirmation {
            modal.with_default_description(Prop::from(move |context: Context| {
                let required = required.clone();
                async move {
                    Ok(if required.resolve(&context).await? {
                        crate::localization::get("filament-actions::modal.confirmation")
                    } else {
                        String::new()
                    })
                }
            }));
        }
        let label = if replicate {
            // The copy's draft comes from the source record at open, not page render.
            modal.surface.lazy = Some(true);
            "filament-actions::replicate.single.modal.actions.replicate.label"
        } else if form.protects_against_conflicts {
            // The draft and baseline must come from the record at open, not page render.
            modal.surface.lazy = Some(true);
            "filament-actions::edit.single.modal.actions.save.label"
        } else {
            "filament-actions::create.single.modal.actions.create.label"
        };
        modal.surface.schema = Prop::fixed(Schema::new([form.submit_action(false)]));
        modal.with_submit_defaults(Prop::translated(label), another);
        Ok(())
    }

    #[cfg(feature = "database")]
    fn configure_view(&mut self, mut view: ViewForm) -> Result<(), &'static str> {
        if self.operation.is_some()
            || self.closes
            || self
                .requires_confirmation
                .as_ref()
                .is_some_and(|required| required.value() != Some(&false))
            || self.component.action_node().refresh_form.is_some()
        {
            return Err("a view action only displays a record");
        }
        let edit = view.edit.take().map(|edit| {
            if matches!(edit.cancel_parent_actions, ParentActions::All(false)) {
                edit.cancel_parent_actions(self.name()).into()
            } else {
                (*edit).into()
            }
        });
        let modal = self.component.surfaces.modal();
        if modal.surface.has_body()
            || modal.surface.apply.is_some()
            || !modal.surface.fill.is_empty()
        {
            return Err("configure the read-only schema on the view action, not the modal");
        }
        modal.surface.lazy = Some(true);
        modal.surface.discard = None;
        modal.with_default_extra_footer_action(edit);
        modal.surface.schema = view.body(self.schema.take(), self.fill.take())?;
        Ok(())
    }

    fn configure_operation(&mut self) -> Result<(), &'static str> {
        self.reject_browser_modal()?;
        #[cfg(feature = "database")]
        if let Some(view) = self
            .prebuilt
            .as_mut()
            .and_then(|defaults| defaults.view.take())
        {
            return self.configure_view(view);
        }
        #[cfg(feature = "database")]
        if let Some(bound) = self.submit_form.take() {
            let (form, another) = *bound;
            return self.configure_save_form(form, another);
        }
        self.configure_call();
        if let Some(schema) = self.action_schema() {
            self.schema = None;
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
            let Some(operation) = self.operation.take() else {
                if self.closes {
                    return Err("an action form requires a writing action");
                }
                modal.surface.schema = schema;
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
                Some(Fill::Argument(name)) => {
                    modal.surface.lazy = Some(true);
                    let mut form = Form::new("form");
                    form.opening_argument = Some(name);
                    form
                }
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
            #[cfg(feature = "database")]
            let form = {
                let mut form = form;
                form.action_persistence = self.form_persistence.take();
                if let Some((_, mut action)) = self.source_form.take() {
                    let settings = Arc::make_mut(&mut action);
                    settings.notification = self.feedback.remove("successNotification");
                    settings.redirect = self.settings.success_redirect_url.take();
                    form.action = Some(action);
                }
                if let Some(defaults) = &self.prebuilt {
                    if let Some(subject) = &defaults.form_subject {
                        form = form.subject(subject.clone());
                    }
                    if defaults.primary_submit_for_gray_trigger
                        && self.color.as_ref().and_then(Prop::value) == Some(&Color::Gray)
                    {
                        modal.default_submit_color = Some(Color::Primary);
                    }
                }
                form
            };
            let form = form.submit_action(false);
            modal.surface.schema = match schema.value() {
                Some(fixed) => Prop::fixed(Schema::new([form.schema(fixed.clone())])),
                None => Prop::from(move |context: Context| {
                    let (form, schema) = (form.clone(), schema.clone());
                    async move { Ok(Schema::new([form.schema(schema.resolve(&context).await?)])) }
                }),
            };
            return Ok(());
        }
        self.configure_direct_operation()
    }

    fn configure_direct_operation(&mut self) -> Result<(), &'static str> {
        if self
            .requires_confirmation
            .as_ref()
            .is_some_and(|required| required.value() != Some(&false))
        {
            self.component.surfaces.modal();
        }
        if self.operation.is_some()
            || self.closes
            || self.component.action_node().refresh_form.is_some()
        {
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
            if let Some(Operation::Call(method, _)) = &self.operation {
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

impl<Owner> RegisteredAction<Owner> for Action {
    fn definition(&self) -> Arc<Action> {
        assert!(
            !matches!(
                self.operation,
                Some(Operation::Unbound | Operation::Call(_, Call::Shared(_)))
            ),
            "register the shared handler, not a bound placement"
        );
        Arc::new(self.clone())
    }
}

#[cfg(feature = "database")]
impl RecordBinding {
    async fn add_read_identifier(
        &self,
        props: &mut Props,
        context: &Context,
    ) -> laravel::Result<()> {
        if let Some(identifier) = (self.identifier)(context).await? {
            let arguments = props.values.entry("arguments").or_insert_with(|| json!({}));
            arguments["readIdentifier"] = Value::String(identifier);
        }
        Ok(())
    }
}

#[cfg(feature = "database")]
type BindAction = dyn Fn(&Action) -> laravel::Result<Option<Component>> + Send + Sync;

#[cfg(feature = "database")]
#[derive(Clone)]
pub(crate) struct ActionHost(Arc<BindAction>);

#[cfg(feature = "database")]
impl ActionHost {
    pub(crate) fn for_query<M: Model + Serialize>(
        query: Prop<db::Builder<M>>,
        owner: Option<&Context>,
    ) -> Self {
        // Keep the table's scope, not the selected row or the modal's form state. Resolve
        // the query afresh when checking the row and again when locking it for a write.
        let query = if let Some(owner) = owner
            && query.value().is_none()
        {
            let scope = owner.scope();
            let state = owner.state().snapshot();
            Prop::from(move |context: Context| {
                let query = query.clone();
                let owner = scope(&context).with_state(Arc::clone(&state));
                async move { query.resolve(&owner).await }
            })
        } else {
            query
        };
        let query = Arc::new(query);
        Self(Arc::new(move |action| {
            let Some(inline) = &action.inline else {
                return Ok(None);
            };
            let binding = inline.standalone.unwrap_or_else(Standalone::form::<M>);
            if !binding.matches::<M>() {
                return Ok(None);
            }
            let bound = (binding.place)(action.clone(), Some(query.clone()))?;
            Ok(Some(bound.into()))
        }))
    }

    pub(crate) fn with_parent<M: Model>(self, parent: Arc<ParentRelationship<M>>) -> Self {
        Self(Arc::new(move |definition| {
            // Install the default before placement builds the form and its persistence mapping.
            if definition.inline.is_some()
                && definition.parent_relationship.is_none()
                && matches!(
                    definition.resource_ability(),
                    Some(
                        ResourceAbility::Create
                            | ResourceAbility::Edit
                            | ResourceAbility::Delete
                            | ResourceAbility::Replicate
                    )
                )
            {
                let mut action = definition.clone();
                action.parent_relationship = Some(parent.clone());
                return (self.0)(&action);
            }
            (self.0)(definition)
        }))
    }

    pub(crate) fn from_extension<M: Model>() -> Self {
        Self(Arc::new(|action| {
            // Extension callers are borrowed and need not be authenticated user models.
            // The standalone placement would bypass the resource's query and policies.
            if let Some(inline) = &action.inline
                && inline.standalone.is_none_or(Standalone::matches::<M>)
            {
                return Err(laravel::Error::msg(format!(
                    "inline action [{}] requires an authenticated resource host, not a request extension",
                    action.name()
                )));
            }
            Ok(None)
        }))
    }

    pub(crate) fn resource<M: Model + Serialize, A: Authenticatable>(
        resource: &Resource<M, A>,
        page: Option<&str>,
        header: Option<&Kind>,
    ) -> Self {
        // A table may be embedded before its resource is registered with the panel.
        let registration = Arc::clone(&resource.registration);
        let page = page.map(str::to_owned);
        let list_header = matches!(header, Some(Kind::List(_)));
        let header = header.is_some();
        Self(Arc::new(move |definition| {
            let resource = registration
                .get()
                .and_then(|(owner, _)| owner.upgrade())
                .or_abort(404)?;
            Self::place(definition, &resource, page.as_deref(), header, list_header)
        }))
    }

    pub(crate) fn source(resource: &SourceResource, list_header: bool) -> Self {
        let registration = Arc::clone(&resource.registration);
        let identity = Arc::clone(&resource.identity);
        Self(Arc::new(move |definition| {
            let mut action = if let Some(inline) = &definition.inline {
                // Otherwise the copy would bind as a standalone action and stay hidden.
                if matches!(
                    definition.resource_ability(),
                    Some(ResourceAbility::Replicate)
                ) {
                    return Err(laravel::Error::msg(format!(
                        "action [{}] requires a model-backed resource",
                        definition.name()
                    )));
                }
                if inline.standalone.is_some() {
                    return Ok(None);
                }
                let resource = registration
                    .get()
                    .and_then(|(owner, _)| owner.upgrade())
                    .or_abort(404)?;
                definition.clone().on_source(&resource)?
            } else if list_header
                && definition
                    .source_form
                    .as_ref()
                    .is_some_and(|(owner, _)| Arc::ptr_eq(owner, &identity))
            {
                definition.clone()
            } else {
                return Ok(None);
            };
            if list_header && action.schema.is_some() {
                Self::refresh_list(&mut action);
            }
            Ok(Some(action.into()))
        }))
    }

    pub(crate) fn bind(&self, component: &Component) -> laravel::Result<Option<Component>> {
        if let Inner::Node(node) = &*component.0
            && let Some(action) = &node.action
            && let Some(definition) = &action.host_action
        {
            return (self.0)(definition);
        }
        Ok(None)
    }

    fn place<M: Model + Serialize, A: Authenticatable>(
        definition: &Action,
        resource: &Resource<M, A>,
        page: Option<&str>,
        header: bool,
        list_header: bool,
    ) -> laravel::Result<Option<Component>> {
        let mut action = if let Some(inline) = &definition.inline {
            if inline
                .standalone
                .is_some_and(|binding| !binding.matches::<M>())
            {
                return Ok(None);
            }
            definition.clone().on_resource(resource)?
        } else if definition
            .prebuilt
            .as_ref()
            .is_some_and(|bound| Arc::ptr_eq(&bound.resource, &resource.identity))
        {
            definition.clone()
        } else {
            return Ok(None);
        };
        let delete = matches!(action.resource_ability(), Some(ResourceAbility::Delete));
        if let Some(bound) = &mut action.prebuilt {
            // On a parent's page, the redirect finds no record of this resource and stays put.
            if delete && header && action.parent_relationship.is_none() {
                bound.redirect = Some(delete_action::header_redirect(resource));
            } else {
                if let Some(edit) = bound
                    .view
                    .as_mut()
                    .and_then(|view| view.edit.as_deref_mut())
                {
                    Self::configure_destination(edit, resource, page);
                }
                Self::configure_destination(&mut action, resource, page);
            }
        }
        if header && matches!(action.resource_ability(), Some(ResourceAbility::Replicate)) {
            action
                .settings
                .success_redirect_url
                .get_or_insert_with(|| super::replicate_action::header_redirect(resource));
        }
        if list_header && action.destination.is_none() && action.submit_form.is_some() {
            Self::refresh_list(&mut action);
        }
        Ok(Some(action.into()))
    }

    fn configure_destination<M: Model + Serialize, A: Authenticatable>(
        action: &mut Action,
        resource: &Resource<M, A>,
        page: Option<&str>,
    ) {
        if let Some(name) = action.page_destination()
            && page != Some(name)
            && action.registered_parent(resource).is_none()
            && let Some(url) = resource.action_url(name)
        {
            let identity = Arc::clone(&resource.identity);
            let authorize = action.component.authorized.take();
            action.component.authorized = Some(Arc::new(Prop::from(move |context: Context| {
                let resource = context.resource_by_identity::<M, A>(&identity);
                let authorize = authorize.clone();
                async move {
                    if let Some(check) = authorize
                        && !check.resolve(&context).await?
                    {
                        return Ok(false);
                    }
                    resource?.can_access_action_page(&context, name).await
                }
            })));
            action.destination = Some(url);
        }
    }

    // A page header modal has no table placement to refresh after a save.
    fn refresh_list(action: &mut Action) {
        action.settings.success_redirect_url.get_or_insert_with(|| {
            Prop::from(|context: Context| async move {
                Ok(context
                    .request()
                    .uri()
                    .path_and_query()
                    .or_abort(404)?
                    .to_string())
            })
        });
    }
}

#[cfg(feature = "database")]
impl fmt::Debug for ActionHost {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str("ActionHost(..)")
    }
}

impl From<Action> for Component {
    #[expect(
        clippy::too_many_lines,
        reason = "the conversion moves each of the action's settings onto its node"
    )]
    fn from(mut action: Action) -> Self {
        action.component.action_node().writes = matches!(&action.operation, Some(Operation::Call(method, _)) if method.mode.writes())
            || matches!(action.operation, Some(Operation::Submit(_)))
            || action.lifecycle.before.is_some()
            || action.lifecycle.after.is_some();
        #[cfg(feature = "database")]
        {
            action = match action.place_host_action() {
                Ok(action) => action,
                Err(component) => return component,
            };
        }
        let base = match action.configure() {
            Ok(props) => action.modal_props(props),
            Err(error) => {
                action.component.props = NodeProps::Invalid(error);
                return action.component.into();
            }
        };
        action.describe_url_behavior();
        #[cfg(feature = "database")]
        let record = action.record.filter(|_| action.requires_read_identifier);
        #[cfg(feature = "database")]
        let redirect = action.prebuilt.and_then(|defaults| defaults.redirect);
        #[cfg(feature = "database")]
        if let Some(registration) = action.registration {
            action.component.action_node().registration = Some(registration);
        }
        let saves_form_component = action
            .component
            .action_node()
            .form_component_to_save
            .is_some();
        let settings = Arc::new((
            action.label,
            action.icon,
            action.color,
            action.operation,
            action.requires_confirmation,
            base,
            action.triggers,
            (action.settings, action.feedback, action.closes),
        ));
        action
            .component
            .props(move |context: Context| {
                let settings = Arc::clone(&settings);
                #[cfg(feature = "database")]
                let record = record.clone();
                #[cfg(feature = "database")]
                let redirect = redirect.clone();
                async move {
                    let (label, icon, color, operation, confirmation, base, triggers, options) =
                        &*settings;
                    let (optional, feedback, closes) = options;
                    let mut props = render_trigger(
                        base.clone(),
                        &context,
                        label,
                        icon,
                        color.as_ref(),
                        triggers,
                    )
                    .await?
                    .insert("action", ())
                    .insert("url", ());
                    #[cfg(feature = "database")]
                    if let Some(record) = record {
                        record.add_read_identifier(&mut props, &context).await?;
                    }
                    if let Some(confirmation) = confirmation {
                        props = props
                            .prop("requiresConfirmation", confirmation, &context)
                            .await?;
                    }
                    props = optional.render(props, &context).await?;
                    #[cfg(feature = "database")]
                    if optional.success_redirect_url.is_none()
                        && let Some(redirect) = redirect
                        && let Some(url) = redirect.resolve(&context).await?
                    {
                        props = props.insert("successRedirectUrl", url);
                    }
                    props = render_feedback(props, feedback, &context).await?;
                    Ok(match operation {
                        Some(Operation::Unbound) => unreachable!("validated before rendering"),
                        Some(Operation::Call(method, call)) => {
                            let mut action =
                                json!({"method":"action", "writing":method.mode.writes()});
                            if let Call::Repeater(operation) = call {
                                action["repeaterOperation"] = json!(operation);
                            } else if saves_form_component {
                                action["savesFormComponent"] = json!(true);
                            }
                            props.insert("action", action)
                        }
                        Some(Operation::Navigate(url)) => props.prop("url", url, &context).await?,
                        Some(Operation::Submit(Some(key))) => props.insert("submit", key),
                        Some(Operation::Submit(None)) => props.insert("submit", true),
                        // Schemas only allow closing on its own.
                        None if *closes => props.insert("close", true),
                        Some(Operation::Page(_) | Operation::Dispatch(..)) | None => props,
                    })
                }
            })
            .into()
    }
}

async fn render_trigger(
    props: Props,
    context: &Context,
    label: &Prop<String>,
    icon: &Prop<String>,
    color: Option<&Prop<Color>>,
    triggers: &Triggers,
) -> laravel::Result<Props> {
    let props = props
        .prop("label", label, context)
        .await?
        .prop_map("icon", icon, context, non_empty)
        .await?;
    let (mut props, trigger) = triggers.render(props, context, false).await?;
    if trigger == "iconButton" && props.values["icon"].is_null() {
        return Err(laravel::Error::msg("an icon button needs an icon"));
    }
    if let Some(color) = color {
        props = props.prop("color", color, context).await?;
    }
    Ok(props)
}
