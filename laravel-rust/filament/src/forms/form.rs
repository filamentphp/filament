mod hooks;
mod local_items;
mod values;

use std::collections::{BTreeMap, HashMap, HashSet};
use std::fmt;
use std::future::Future;
use std::iter;
use std::mem;
use std::ptr;
use std::sync::{Arc, Mutex, OnceLock};

#[cfg(feature = "database")]
use laravel::db::{self, TransactionObserver, TransactionOutcome};
use laravel::str::Str;
use laravel::validation::{InvalidInput, Rule, Rules, ValidationError};
use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json, map};

use super::file_upload::RULES_CONTAINER_KEY;
use super::rule_shortcut::SiblingValues;
use super::{
    AfterStateUpdated, CallbackFuture, ContentSlot, Field, FormState, Limit, ResolvedField,
    get_path, item_keys, join, relative, set_path,
};
use crate::actions::Action;
#[cfg(feature = "database")]
use crate::actions::{ActionFailed, ActionForm};
#[cfg(feature = "database")]
use crate::context::UNCOMMITTED;
use crate::context::{ActionStop, FilledState, PersistenceMode};
use crate::infolists::EntryScope;
use crate::notifications::Notification;
use crate::panel::MethodRequest;
#[cfg(feature = "database")]
use crate::persistence::ModelPersistence;
use crate::persistence::edit::{EditSnapshot, StructureConflict, conflict};
use crate::persistence::{EditConflict, PersistentForm};
use crate::props::{Prop, attributes, non_empty};
use crate::realtime::{Realtime, Subscription};
#[cfg(feature = "database")]
use crate::resources::pages::{EditDestination, ViewFill};
use crate::schemas::{
    Component, CustomComponent, DefaultAction, Dispatch, FooterAction, GridPlacement, GridSetting,
    Inner, Layout, Method, MethodMode, MethodResponse, Modal, Node, ResultSerializationError,
    Surfaces,
};
use crate::support::boxed;
use crate::tree::{self, CachedFill, Mode, Tree};
use crate::upload::UploadMove;
use crate::{Context, Schema, Subject};
use hooks::{Changed, last_changes};
use values::{Input, inside};

pub(crate) use values::{RESOLVE_LIMIT, within, written_items};

type FillUsingFn = Arc<dyn Fn(Context) -> CallbackFuture<Value> + Send + Sync>;
type SubmitUsingFn =
    Arc<dyn Fn(Context, Map<String, Value>, bool) -> CallbackFuture<Value> + Send + Sync>;

/// The most items a form's fields with items hold together from a request, unless
/// [`Form::max_items_for_processing`] sets another.
pub const DEFAULT_FORM_MAX_ITEMS_FOR_PROCESSING: usize = 500;

/// The most fields with hooks, their own or those of the components around them, that one
/// request may say the user changed. A request with more fails with a `422` before any hook runs.
pub const MAX_HOOKED_CHANGES: usize = 100;

/// The name of a form's method that sends the server the user's changes: it runs the hooks of
/// the fields changed since the last request, and renders the form again.
const AFTER_STATE_UPDATED: &str = "afterStateUpdated";

/// The name of a form's method that sends the user's changes and submits it.
const SUBMIT: &str = "submit";

/// The popup a form shows for one submission outcome.
#[derive(Clone, Debug)]
enum Feedback {
    /// "Saved" after a successful submission of an ordinary form, otherwise none.
    Default,
    Without,
    Title(Prop<String>),
    Message(Box<Prop<Notification>>),
}

/// The original values a protected edit compares with, then the draft it opens with.
type Opening = (Map<String, Value>, Map<String, Value>);

/// A form in a page's schema. Its `submit` method, which the browser calls when the user saves,
/// runs the hooks of the changes not yet sent, validates the fields' values and passes them to
/// [`Form::submit_using`].
#[derive(Clone)]
#[expect(
    clippy::struct_excessive_bools,
    reason = "direct submission, handler throttling, action ownership and conflict protection are independent"
)]
pub struct Form {
    pub(crate) key: String,
    pub(crate) schema: Schema,
    pub(crate) header: Option<Component>,
    pub(crate) footer: Option<Component>,
    pub(crate) surfaces: Surfaces,
    layout: Layout,
    placement: GridPlacement,
    submit_action_label: Prop<String>,
    submit_action: DefaultAction,
    success_notification: Feedback,
    failure_notification: Feedback,
    #[cfg(feature = "database")]
    pub(crate) edit_page_redirect: Option<Prop<EditDestination>>,
    pub(crate) submits_directly: bool,
    pub(crate) throttles_submission: bool,
    pub(crate) max_items_for_processing: Limit,
    pub(crate) fill_using: Option<FillUsingFn>,
    submit_using: Option<SubmitUsingFn>,
    // An action can own the write after its modal form resolves edit conflicts.
    pub(crate) submits_to_action: bool,
    subject: Option<Subject>,
    pub(crate) subject_key: Option<Arc<Prop<String>>>,
    realtime: Option<Arc<Prop<bool>>>,
    pub(crate) persistence: Option<Box<PersistentForm>>,
    #[cfg(feature = "database")]
    pub(crate) action_persistence: Option<Arc<crate::persistence::model::ActionForm>>,
    #[cfg(feature = "database")]
    pub(crate) action: Option<Arc<ActionForm>>,
    #[cfg(feature = "database")]
    pub(crate) view: Option<Arc<ViewFill>>,
    pub(crate) protects_against_conflicts: bool,
    conflict_protection_set: bool,
    opened_from: Option<Arc<Opening>>,
    pub(crate) opening_argument: Option<String>,
    pub(crate) hidden: Prop<bool>,
    pub(crate) grow: Option<Prop<bool>>,
    pub(crate) disabled: Prop<bool>,
    pub(crate) id: Option<Box<Prop<String>>>,
    extra_attributes: Vec<Prop<BTreeMap<String, Value>>>,
    pub(crate) after_state_updated: Option<AfterStateUpdated>,
}

impl Form {
    /// Creates a form. `key` addresses it and, after it, the components inside it, such as
    /// `settings.city`. Its fields' state starts again from the form, which holds it.
    #[must_use]
    pub fn new(key: impl Into<String>) -> Self {
        Self {
            key: key.into(),
            schema: Schema::default(),
            header: None,
            footer: None,
            surfaces: Surfaces::default(),
            layout: Layout::default(),
            placement: GridPlacement::default(),
            submit_action_label: Prop::translated(
                "filament-forms::components.form.actions.save.label",
            ),
            submit_action: DefaultAction::Default,
            success_notification: Feedback::Default,
            failure_notification: Feedback::Default,
            #[cfg(feature = "database")]
            edit_page_redirect: None,
            submits_directly: false,
            throttles_submission: false,
            max_items_for_processing: Limit::from(DEFAULT_FORM_MAX_ITEMS_FOR_PROCESSING),
            fill_using: None,
            submit_using: None,
            submits_to_action: false,
            subject: None,
            subject_key: None,
            realtime: None,
            persistence: None,
            #[cfg(feature = "database")]
            action_persistence: None,
            #[cfg(feature = "database")]
            action: None,
            #[cfg(feature = "database")]
            view: None,
            protects_against_conflicts: false,
            conflict_protection_set: false,
            opened_from: None,
            opening_argument: None,
            hidden: Prop::fixed(false),
            grow: None,
            disabled: Prop::fixed(false),
            id: None,
            extra_attributes: Vec::new(),
            after_state_updated: None,
        }
    }

    /// Replaces the key that addresses the form and, after it, the components inside it.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        self.key = key.into();
        self
    }

    /// Sets the form element's HTML ID to text or a closure's result, without changing the key.
    #[must_use]
    pub fn id(mut self, id: impl Into<Prop<String>>) -> Self {
        self.id = Some(Box::new(id.into()));
        self
    }

    /// Clears the HTML ID set by `id()`.
    #[must_use]
    pub fn without_id(mut self) -> Self {
        self.id = None;
        self
    }

    /// Sets whether the form and everything inside it are hidden: a `bool`, a closure that works
    /// it out from the [`Context`] each time the page renders or the form runs a method, or an
    /// [`Expression`](crate::expression::Expression). A hidden form keeps its place, and its
    /// methods return a `404`.
    #[must_use]
    pub fn hidden(mut self, hidden: impl Into<Prop<bool>>) -> Self {
        self.hidden = hidden.into();
        self
    }

    /// Sets whether this child grows inside a flex layout.
    #[must_use]
    pub fn grow(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.grow = Some(condition.into());
        self
    }

    /// Restores the parent layout's default growth.
    #[must_use]
    pub fn without_grow(mut self) -> Self {
        self.grow = None;
        self
    }

    /// Sets whether the form shows, the opposite of `hidden()`.
    #[must_use]
    pub fn visible(mut self, visible: impl Into<Prop<bool>>) -> Self {
        self.hidden = !visible.into();
        self
    }

    /// Sets whether every field inside the form is disabled: a `bool`, a closure or an
    /// [`Expression`](crate::expression::Expression). A disabled form can't be submitted, and its
    /// writing methods return a `403`.
    #[must_use]
    pub fn disabled(mut self, disabled: impl Into<Prop<bool>>) -> Self {
        self.disabled = disabled.into();
        self
    }

    /// Sets HTML attributes for the form element, replacing those set before: a map of names to
    /// text, numbers or booleans, or a closure that works them out from the [`Context`].
    #[must_use]
    pub fn extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.extra_attributes = vec![attributes.into()];
        self
    }

    /// Adds HTML attributes for the form element to those set before, as
    /// [`extra_attributes()`](Self::extra_attributes) takes them. A later `class` joins an
    /// earlier one, other names replace earlier values, and `false` or `null` removes one.
    #[must_use]
    pub fn merge_extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.extra_attributes.push(attributes.into());
        self
    }

    /// Runs `hook` after a field inside the form changes, once a request, after the hooks of the
    /// components inside it. Each call adds a hook, which runs after those added before.
    #[must_use]
    pub fn after_state_updated<F, Fut>(mut self, hook: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.after_state_updated = AfterStateUpdated::add(
            self.after_state_updated.take(),
            AfterStateUpdated::new(hook),
        );
        self
    }

    /// Removes all hooks added to this form with `after_state_updated()`.
    #[must_use]
    pub fn clear_after_state_updated_hooks(mut self) -> Self {
        self.after_state_updated = None;
        self
    }

    /// Replaces a modal owned by this form, in its draft scope.
    #[must_use]
    pub fn surface(mut self, name: impl Into<String>, modal: Modal) -> Self {
        self.surfaces.set(name.into(), Some(modal));
        self
    }

    /// Removes a named modal owned by this form.
    #[must_use]
    pub fn without_surface(mut self, name: impl Into<String>) -> Self {
        self.surfaces.set(name.into(), None);
        self
    }

    /// Binds a trusted subject. With `persistence()`, it supplies the root record:
    /// a resolver selects the record to edit, and a type alone creates one.
    /// Every form starts a fresh boundary, even inside a bound component.
    #[must_use]
    pub fn subject(mut self, subject: impl Into<Subject>) -> Self {
        self.subject = Some(subject.into());
        self
    }

    /// Identifies the subject of a protected manual edit across requests. Use a stable
    /// key, not a version number. This does not enable real-time updates.
    #[must_use]
    pub fn subject_key(mut self, key: impl Into<Prop<String>>) -> Self {
        self.subject_key = Some(Arc::new(key.into()));
        self
    }

    /// Removes the manual edit key.
    #[must_use]
    pub fn without_subject_key(mut self) -> Self {
        self.subject_key = None;
        self
    }

    /// Loads and saves the mapped root and related records in one transaction, for the record
    /// that [`Self::subject`] resolves, or a new one without it. It authorizes reading the
    /// record with its `authorize_using()`. This form remains independent of sibling forms.
    /// Use this instead of `fill_using()` and `submit_using()`.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn persistence<M: laravel::model::Model>(
        mut self,
        persistence: ModelPersistence<M>,
    ) -> Self {
        self.persistence = Some(Box::new(persistence.into_form()));
        self
    }

    /// Checks for concurrent changes to an existing model or a manually resolved subject.
    /// For manual edits use [`Self::subject_key`], [`Self::fill_using`] and [`Self::submit_using`].
    /// Check the subject's version atomically when saving and return [`EditConflict`] on rejection.
    #[must_use]
    pub fn protect_against_conflicts(mut self, condition: bool) -> Self {
        self.protects_against_conflicts = condition;
        self.conflict_protection_set = true;
        self
    }

    /// Opens a protected edit with `draft` as its values, compared with `original` instead of
    /// the values the subject fills. After a save, the form shows what it fills again.
    #[cfg(feature = "database")]
    pub(crate) fn open_from(
        mut self,
        original: Map<String, Value>,
        draft: Map<String, Value>,
    ) -> Self {
        self.opened_from = Some(Arc::new((original, draft)));
        self
    }

    /// Refreshes untouched values of a protected edit when its subject changes.
    /// Pass a boolean or a server callback. A fixed `false` removes the configuration.
    #[must_use]
    pub fn realtime(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        self.realtime = (condition.value() != Some(&false)).then(|| Arc::new(condition));
        self
    }

    async fn subscription(
        &self,
        context: &Context,
        key: &str,
    ) -> laravel::Result<Option<Subscription>> {
        if let Some(condition) = &self.realtime
            && condition.resolve(context).await?
        {
            if context
                .subject_instance()
                .is_none_or(|subject| subject.downcast_ref::<Value>().is_some_and(Value::is_null))
            {
                return Err(laravel::Error::msg(
                    "real-time updates require a resolved subject",
                ));
            }
            return Realtime::subscription(context, key, "form", self.subject_key.as_deref(), None)
                .await
                .map(Some);
        }
        Ok(None)
    }

    #[cfg(feature = "database")]
    fn requires_request_id(&self) -> bool {
        self.action
            .as_deref()
            .is_some_and(ActionForm::requires_request_id)
    }

    fn is_manual_editor(&self) -> bool {
        self.subject
            .as_ref()
            .is_some_and(Subject::resolves_instance)
            && self
                .subject_key
                .as_ref()
                .is_some_and(|key| key.value().is_none_or(|key| !key.trim().is_empty()))
            && self.fill_using.is_some()
            && (self.submit_using.is_some() || self.submits_to_action)
    }

    pub(crate) fn inherits_conflict_protection(&self) -> bool {
        if self.conflict_protection_set || self.submits_directly {
            return false;
        }
        if self.persistence.is_some() {
            return self
                .subject
                .as_ref()
                .is_some_and(Subject::resolves_instance);
        }
        self.is_manual_editor()
    }

    pub(crate) fn check_conflict_protection(&self) -> laravel::Result<()> {
        #[cfg(feature = "database")]
        if self.submits_directly && self.requires_request_id() {
            return Err(laravel::Error::msg(
                "a retryable create page form requires a request ID and cannot use submit_directly()",
            ));
        }
        if self.protects_against_conflicts && self.submits_directly {
            return Err(laravel::Error::msg(
                "protect_against_conflicts() requires an ordinary form without submit_directly()",
            ));
        }
        if self.realtime.as_deref().is_some_and(Prop::is_expression) {
            return Err(laravel::Error::msg(
                "realtime() does not accept an expression",
            ));
        }
        if self.realtime.is_some() && !self.protects_against_conflicts {
            return Err(laravel::Error::msg(
                "real-time forms require protect_against_conflicts()",
            ));
        }
        if self.subject_key.as_deref().is_some_and(Prop::is_expression) {
            return Err(laravel::Error::msg(
                "subject_key() does not accept an expression",
            ));
        }
        if self.protects_against_conflicts && self.persistence.is_none() && !self.is_manual_editor()
        {
            return Err(laravel::Error::msg(
                "protect_against_conflicts() requires model persistence or a subject() resolver, a nonblank subject_key(), fill_using() and submit_using() without submit_directly()",
            ));
        }
        Ok(())
    }

    pub(crate) async fn bind_edit_subject(
        &self,
        context: &Context,
        snapshot: &EditSnapshot,
    ) -> laravel::Result<bool> {
        if self.persistence.is_some() {
            return Ok(true);
        }
        if context.subject_instance().is_none_or(|subject| {
            subject
                .downcast_ref::<Value>()
                .is_some_and(|value| !value.is_object())
        }) {
            return Err(laravel::Error::msg(
                "a protected manual form must resolve an existing subject",
            ));
        }
        let key = self
            .subject_key
            .as_ref()
            .expect("manual edit key")
            .resolve(context)
            .await?;
        if key.trim().is_empty() {
            return Err(laravel::Error::msg(
                "a protected manual form requires a nonblank subject key",
            ));
        }
        Ok(snapshot.bind_subject(&key))
    }

    /// Removes the form's model mapping before replacing it with a manual handler.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn without_persistence(mut self) -> Self {
        self.persistence = None;
        self
    }

    fn persistence_handler_problem(&self) -> Option<&'static str> {
        (self.persistence.is_some() && (self.fill_using.is_some() || self.submit_using.is_some()))
            .then_some("persistence cannot be combined with a form's fill or submit handler")
    }

    #[cfg(feature = "database")]
    async fn resolve_action_columns(&self, context: &mut Context) -> laravel::Result<()> {
        if let Some(columns) = self
            .action
            .as_ref()
            .and_then(|action| action.columns.as_ref())
        {
            context.form_columns = Some(Arc::new(columns(context.clone()).await?));
        }
        Ok(())
    }

    pub(crate) async fn bound(&self, context: &Context, key: &str) -> laravel::Result<Context> {
        self.bind(context, key, false).await
    }

    async fn bind(
        &self,
        context: &Context,
        key: &str,
        #[cfg_attr(
            not(feature = "database"),
            expect(
                unused_variables,
                reason = "only resource views have open-only fill hooks"
            )
        )]
        opening: bool,
    ) -> laravel::Result<Context> {
        #[cfg(feature = "database")]
        let page_record = context.subject.clone();
        #[cfg(feature = "database")]
        let pivot_link = context.row_link();
        let mut context = context.with_subject(None).with_entry_scope(&EntryScope {
            read_only_table: context.entry_scope.read_only_table,
            ..EntryScope::default()
        });
        context.form_key = Some(Arc::from(key));
        context.converts_for.clone_from(&context.form_key);
        context.edit = None;
        context.persistence = PersistenceMode::None;
        #[cfg(feature = "database")]
        {
            context.form_columns = None;
            context.pivot_link = pivot_link;
            if let Some(view) = &self.view {
                context.subject = page_record;
                if opening && let Some(hook) = &view.before {
                    hook(context.clone()).await?;
                }
                // Polling and lazy reads reconstruct disabled fields from this subject too.
                if let Some(subject) = &view.subject {
                    return subject.context(&context, key).await;
                }
                return Ok(context);
            }
        }

        if let Some(persistence) = &self.persistence {
            if let Some(problem) = self.persistence_handler_problem() {
                return Err(laravel::Error::msg(problem));
            }

            (persistence.check)()?;
            #[cfg(feature = "database")]
            if let Some(parent) = self
                .action
                .as_ref()
                .and_then(|action| action.parent.as_ref())
            {
                context = parent(context).await?;
            }
            #[cfg(feature = "database")]
            if self
                .action
                .as_ref()
                .is_some_and(|action| action.columns.is_none())
            {
                context.persistence = PersistenceMode::Bound;
                return Ok(context.for_instance(persistence.model, None));
            }
            let subject = self.subject.as_ref().unwrap_or(&persistence.subject);
            let mut bound = subject.context(&context, key).await?;
            if bound.subject_type() != Some(persistence.model) {
                return Err(laravel::Error::msg(
                    "a persistent form's subject must be its persistence's model",
                ));
            }
            (persistence.authorize_read)(bound.clone()).await?;
            #[cfg(feature = "database")]
            self.resolve_action_columns(&mut bound).await?;
            bound.persistence = PersistenceMode::Bound;
            return Ok(bound);
        }

        match &self.subject {
            Some(subject) => subject.context(&context, key).await,
            None => Ok(context),
        }
    }

    /// Sets the fields and other components inside the form. Components of different types go in
    /// a tuple.
    #[must_use]
    pub fn schema(mut self, schema: impl Into<Schema>) -> Self {
        self.schema = schema.into();
        #[cfg(feature = "database")]
        if let Some(form) = &self.action_persistence {
            form.schema.get_or_init(|| self.schema.clone());
        }
        self
    }

    /// Sets content above the form body. Fields inside it use the `header` state path.
    #[must_use]
    pub fn header<Kind>(mut self, components: impl Into<ContentSlot<Kind>>) -> Self {
        self.header = Some(CustomComponent::content_slot("header", components.into().0).into());
        self
    }

    /// Removes the content above the form body.
    #[must_use]
    pub fn without_header(mut self) -> Self {
        self.header = None;
        self
    }

    /// Sets content below the form body. Fields inside it use the `footer` state path.
    #[must_use]
    pub fn footer<Kind>(mut self, components: impl Into<ContentSlot<Kind>>) -> Self {
        self.footer = Some(CustomComponent::content_slot("footer", components.into().0).into());
        self
    }

    /// Removes the content below the form body.
    #[must_use]
    pub fn without_footer(mut self) -> Self {
        self.footer = None;
        self
    }

    /// Overrides the form schema's column counts, even when [`Self::schema`] is called later.
    /// Accepts the same values as [`Schema::columns`].
    ///
    /// # Panics
    ///
    /// Panics for a zero count or an empty array.
    #[must_use]
    pub fn columns(mut self, columns: impl Into<GridSetting<usize>>) -> Self {
        self.layout.columns.merge(columns.into());
        self
    }

    crate::component_builders!(@spacing self, self.layout);

    crate::component_builders!(@grid self, self.placement);

    /// Sets the most items the form's fields with items, such as nested repeaters, hold together
    /// from a request, [`DEFAULT_FORM_MAX_ITEMS_FOR_PROCESSING`] until it's set: a number, or a closure that
    /// works it out from the [`Context`] each time a request needs it, which gets the request but
    /// no form state, as a [`Limit`] says. A request with more fails with a `422`. Each field's
    /// own `max_items_for_processing()` applies too.
    #[must_use]
    pub fn max_items_for_processing(mut self, count: impl Into<Limit>) -> Self {
        self.max_items_for_processing = count.into();
        self
    }

    /// Sets the label of the submit button: text, or a closure that works it out from the
    /// [`Context`] and the form's initial state each time the page renders, such as "Create" or
    /// "Save" for a new or an existing record. Empty text hides the button.
    #[must_use]
    pub fn submit_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.submit_action_label = label.into();
        self
    }

    /// Customizes the default submit action with a closure, removes it with `false`, or
    /// restores the default with `true`. The action inherits [`Self::submit_action_label`]
    /// unless the closure sets its own label.
    #[must_use]
    pub fn submit_action<Kind>(mut self, action: impl Into<FooterAction<Kind>>) -> Self {
        self.submit_action = action.into().0;
        self
    }

    /// Shows a popup after a successful submission, replacing any title-only setting. A
    /// closure reads the form's initial state.
    #[must_use]
    pub fn success_notification(mut self, notification: impl Into<Prop<Notification>>) -> Self {
        self.success_notification = Feedback::Message(Box::new(notification.into()));
        self
    }

    /// Shows just this title after a successful submission, replacing the default "Saved" of
    /// ordinary forms. A closure or expression reads the form's initial state. Blank text
    /// shows no popup.
    #[must_use]
    pub fn success_notification_title(mut self, title: impl Into<Prop<String>>) -> Self {
        self.success_notification = Feedback::Title(title.into());
        self
    }

    /// Shows no popup after a successful submission.
    #[must_use]
    pub fn without_success_notification(mut self) -> Self {
        self.success_notification = Feedback::Without;
        self
    }

    /// Shows a popup when validation fails or a failure has no reason, replacing any
    /// title-only setting. An explicit reason from [`Context::failure`] takes precedence.
    #[must_use]
    pub fn failure_notification(mut self, notification: impl Into<Prop<Notification>>) -> Self {
        self.failure_notification = Feedback::Message(Box::new(notification.into()));
        self
    }

    /// Shows just this title when validation fails or a failure has no reason. Blank text
    /// shows no popup.
    #[must_use]
    pub fn failure_notification_title(mut self, title: impl Into<Prop<String>>) -> Self {
        self.failure_notification = Feedback::Title(title.into());
        self
    }

    /// Posts the form directly and redirects instead of syncing its state or calling methods.
    /// Only page forms support direct submission, not forms in mounted surfaces.
    /// Use an ordinary form for uploads and fields with item schemas.
    #[must_use]
    pub fn submit_directly(mut self, condition: bool) -> Self {
        self.submits_directly = condition;
        self
    }

    /// Loads the form's initial values each time the page renders, such as a record's
    /// attributes. `T` serializes to a JSON object, such as a struct with a field for each form
    /// field. Fields without a value here use their defaults. Filled numbers and booleans become
    /// the strings the browser sends back, such as a select's integer ID, and `null` stays `null`.
    /// Returning a value that isn't an object or `null` fails the request with a `500`.
    #[must_use]
    pub fn fill_using<T, F, Fut>(mut self, fill: F) -> Self
    where
        T: Serialize,
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    {
        self.fill_using = Some(Arc::new(move |context| {
            let future = fill(context);
            Box::pin(async move {
                let value = future.await?;
                serde_json::to_value(value).map_err(|error| {
                    laravel::Error::msg(format!(
                        "the form's state doesn't serialize to JSON: {error}"
                    ))
                })
            })
        }));
        self
    }

    /// Handles a valid submission. `T` receives the values of the form's enabled, visible
    /// fields, nested by state path, such as a struct with a field for each one, and so does
    /// [`Context::state`], without disabled and hidden fields. The form then shows the values
    /// that [`Form::fill_using`] loads.
    ///
    /// [`Context::arguments`] holds untrusted submitter arguments separately from `T`.
    /// They override matching opening arguments for this submission.
    ///
    /// An empty text input and an empty select submit `null`, so their fields in `T` need an
    /// `Option` unless they're required. A disabled field isn't submitted, so its field in `T`
    /// needs `#[serde(default)]` or an `Option`, and so does a field that can be hidden.
    /// Otherwise the request fails with a `500`.
    ///
    /// An error the handler returns fails the request, such as `laravel::abort(409)`, except an
    /// [`InvalidInput`], whose messages show under the fields whose state paths it names, as
    /// validation messages do.
    ///
    /// The handler returns `()`, or a serializable result for a mounted form, which an owner
    /// handoff reads through [`Context::submit_result`].
    #[must_use]
    pub fn submit_using<T, R, F, Fut>(mut self, submit: F) -> Self
    where
        T: DeserializeOwned,
        R: Serialize,
        F: Fn(Context, T) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<R>> + Send + 'static,
    {
        self.throttles_submission = false;
        self.submit_using = Some(Arc::new(move |context, values, direct| {
            match serde_json::from_value(Value::Object(values)) {
                Ok(input) => {
                    let result = submit(context, input);
                    Box::pin(async move {
                        let result = result.await?;
                        if direct {
                            return Ok(Value::Null);
                        }
                        Ok(serde_json::to_value(result).map_err(ResultSerializationError)?)
                    })
                }
                // The handler's type doesn't match the fields: a bug in the app, not invalid input.
                Err(error) => Box::pin(async move {
                    Err(laravel::Error::msg(format!(
                        "the form's state doesn't fit its submit handler's type: {error}"
                    )))
                }),
            }
        }));
        self
    }

    /// The form's components resolved for `state`, the values of the form whose absolute key
    /// is `key`. Two components with the same key, which only a `schema()` callback can
    /// make once the app started, fail the request.
    pub(crate) async fn tree(
        &self,
        context: &Context,
        key: &str,
        state: &FormState,
    ) -> laravel::Result<Arc<Tree>> {
        if let Some(tree) = context.memo().tree(key, state) {
            return Ok(tree);
        }

        let tree = Arc::new(
            tree::resolve(
                &self.schema,
                &levels(key),
                &[],
                Mode::Live {
                    context,
                    state,
                    discover_hidden_schemas: false,
                    schemas_hidden: false,
                },
            )
            .await?,
        );

        if let Some(problem) = self.direct_component_problem(&tree) {
            return Err(laravel::Error::msg(format!("form \"{key}\": {problem}")));
        }
        tree.validate_form_targets(Some(context), None)?;
        context.memo().keep_tree(key, Arc::clone(&tree));

        Ok(tree)
    }

    async fn refill(
        &self,
        context: &Context,
        key: &str,
        opening: bool,
        saved: Option<(&FormState, &[String])>,
    ) -> laravel::Result<(FormState, Arc<Tree>, Map<String, Value>, Option<String>)> {
        if !opening {
            context.memo().forget();
            if self.persistence.is_none()
                && (self.protects_against_conflicts || saved.is_some())
                && let Some(subject) = self
                    .subject
                    .as_ref()
                    .filter(|subject| subject.resolves_instance())
            {
                // tenantquery:allow refresh: Resolve the manual subject again after saving.
                subject.refresh(context).await?;
            }
        }
        let previous = context.edit.as_deref().zip(saved.map(|(_, paths)| paths));
        let context = &{
            let mut filling = context.clone();
            filling.edit = (self.protects_against_conflicts && context.has_subject()).then(|| {
                // Keep the manual write's identity until the refreshed subject has been checked.
                if self.persistence.is_none() {
                    context.edit.clone().unwrap_or_default()
                } else {
                    Arc::default()
                }
            });
            if let Some(snapshot) = &filling.edit
                && !self.bind_edit_subject(context, snapshot).await?
            {
                return Err(laravel::Error::msg(
                    "the saved form resolved a different subject",
                ));
            }
            filling
        };
        #[cfg(feature = "database")]
        if let Some(hook) = self
            .action
            .as_ref()
            .and_then(|action| action.before_fill.as_ref())
        {
            hook(context.clone()).await?;
        }
        let state = match self
            .opened_from
            .as_deref()
            .filter(|_| opening && context.edit.is_some())
        {
            Some((original, _)) => self.state_from(context, key, original.clone()).await?,
            None if let Some((draft, _)) = saved => {
                let tree = self.tree(context, key, draft).await?;
                self.edit_state(context, key, draft, &tree).await?.0
            }
            None => self.initial_state(context, key).await?,
        };
        #[cfg(feature = "database")]
        if let Some(hook) = self
            .action
            .as_ref()
            .and_then(|action| action.after_fill.as_ref())
            .or_else(|| self.view.as_ref()?.after.as_ref().filter(|_| opening))
        {
            hook(context.sharing(&state)).await?;
        }
        let state = if opening
            && let Some(name) = &self.opening_argument
            && !context.disabled_outside()
        {
            match context.arguments().get(name) {
                None | Some(Value::Null) => state,
                Some(Value::Array(values)) if values.is_empty() => state,
                Some(Value::Object(values)) if values.is_empty() => state,
                Some(Value::Object(values)) => {
                    context.memo().keep_fill(key, &state);
                    self.submitted_state(
                        context,
                        key,
                        Input::Argument(&FormState::new(values.clone())),
                        true,
                    )
                    .await?
                }
                _ => return Err(laravel::abort(422)),
            }
        } else {
            state
        };
        let tree = self.tree(context, key, &state).await?;
        let displayed = Self::browser_flat(&tree, context, &state).await?;
        if let Some(snapshot) = &context.edit {
            let proof = snapshot
                .seal(context, &state, &tree, &displayed, previous)
                .await?;
            return Ok((state, tree, displayed, Some(proof)));
        }
        Ok((state, tree, displayed, None))
    }

    /// Shows the draft a `protected` edit opened from, returning the displayed values it
    /// replaces as the edit's `baselineState` prop.
    async fn show_opened_draft(
        &self,
        context: &Context,
        key: &str,
        protected: bool,
        displayed: &mut Map<String, Value>,
    ) -> laravel::Result<Option<(String, Value)>> {
        let Some((_, draft)) = self.opened_from.as_deref().filter(|_| protected) else {
            return Ok(None);
        };
        let draft = self.state_from(context, key, draft.clone()).await?;
        let tree = self.tree(context, key, &draft).await?;
        let shown = Self::browser_flat(&tree, context, &draft).await?;
        let baseline = mem::replace(displayed, shown);
        Ok(Some(("baselineState".to_owned(), Value::Object(baseline))))
    }

    /// The form as the frontend receives it, with its initial values.
    #[expect(
        clippy::too_many_lines,
        reason = "the form's props are assembled in one place, in contract order"
    )]
    pub(crate) async fn render(&self, context: &Context, key: &str) -> laravel::Result<Node> {
        let mut bound = boxed(|| self.bind(context, key, true)).await?;
        let (state, tree, mut displayed, proof) =
            boxed(|| self.refill(&bound, key, true, None)).await?;
        let baseline =
            boxed(|| self.show_opened_draft(&bound, key, proof.is_some(), &mut displayed)).await?;

        if let Some(paths) = context.fill_paths.get(key) {
            'paths: for path in paths {
                for (index, field) in tree.fields_at(path) {
                    if field.item_schema().is_none()
                        && !tree.identities(index, &state).contains_key(path)
                        && tree.hidden_disabled(index, &bound, &state).await? == (false, false)
                    {
                        tree.reveal_lazy_ancestors(index, &mut bound);
                        continue 'paths;
                    }
                }
                return Err(laravel::Error::msg(format!(
                    "surface fill target `{key}.{path}` must be an editable leaf field"
                )));
            }
        }

        let context = &bound;
        let root = tree.root(context).sharing(&state);
        let surfaces = boxed(|| self.surfaces.render(&root)).await?;
        let mut props = Map::from_iter([
            ("state".to_owned(), Value::Object(displayed)),
            (
                "submitActionLabel".to_owned(),
                non_empty(self.submit_action_label.resolve(&root).await?).into(),
            ),
        ]);
        #[cfg(feature = "database")]
        if self.requires_request_id() {
            props.insert("requiresRequestId".to_owned(), Value::Bool(true));
        }
        #[cfg(feature = "database")]
        if self
            .action
            .as_deref()
            .is_some_and(|action| action.uses_fresh_defaults)
        {
            props.insert("usesFreshDefaults".to_owned(), Value::Bool(true));
        }
        #[cfg(feature = "database")]
        if self.edit_page_redirect.is_some() {
            props.insert("refreshPage".to_owned(), Value::Bool(true));
        }
        for (name, notification, default) in [
            (
                "successNotification",
                &self.success_notification,
                (!self.submits_directly)
                    .then_some("filament-forms::components.form.notifications.saved.title"),
            ),
            ("failureNotification", &self.failure_notification, None),
        ] {
            let title = match notification {
                Feedback::Default => default.map(crate::localization::get),
                Feedback::Without => None,
                Feedback::Title(title) => Some(title.resolve(&root).await?),
                Feedback::Message(message) => {
                    props.insert(name.to_owned(), message.popup(&root).await?);
                    continue;
                }
            };
            if let Some(title) = title.filter(|title| !title.trim().is_empty()) {
                props.insert(name.to_owned(), json!({ "title": title }));
            }
        }
        if let Some(proof) = proof {
            props.insert("editBaseline".to_owned(), proof.into());
            props.extend(baseline);
            if let Some(subscription) = boxed(|| self.subscription(context, key)).await? {
                props.insert("realtime".to_owned(), json!(subscription));
            }
        }
        if self.submits_directly {
            props.insert("submitDirectly".to_owned(), Value::Bool(true));
        }
        let attributes =
            attributes(&self.extra_attributes, self.id.as_deref(), &root, &state).await?;
        if !attributes.is_empty() {
            props.insert("extraAttributes".to_owned(), Value::Object(attributes));
        }
        let mut inside = context.clone();
        inside.submits_directly = self.submits_directly;
        let schema = boxed(|| tree.render_all(&tree.roots, &inside, &state)).await?;
        if tree.has_collections()
            && let Some(items) = self.local_items(context, key, &schema, &root.items).await
        {
            props.insert("localItems".to_owned(), items);
        }

        Ok(Node {
            kind: "form".to_owned(),
            key: Some(key.to_owned()).filter(|key| !key.is_empty()),
            surfaces,
            props,
            schema,
            schema_layout: self
                .schema
                .layout
                .with_overrides(&self.layout, &root, &state)
                .await?,
            grid: self.placement.resolve(&root, &state).await?,
            ..Node::default()
        })
    }

    #[cfg(feature = "database")]
    pub(crate) async fn action_input(
        &self,
        context: &Context,
        input: &Map<String, Value>,
    ) -> laravel::Result<(Value, Arc<Tree>)> {
        let form = self
            .bound(context, "input")
            .await?
            .with_subject(context.subject.clone());
        let (bound, state, tree) = self.resolve_bound(form, "input", input).await?;
        let values = self.validated_input(&bound, "input", &state, input).await?;
        Ok((values, tree))
    }

    pub(crate) async fn filter_input(
        &self,
        context: &Context,
        input: &Map<String, Value>,
    ) -> laravel::Result<Value> {
        let key = &self.key;
        let (bound, state, tree) = self.resolve_request(context, key, input).await?;
        if input
            .keys()
            .any(|name| tree.fields_at(name).next().is_none())
        {
            return Err(crate::resources::invalid_selection(format!(
                "filters.{key}"
            )));
        }
        for (index, field, path) in tree.state_fields() {
            // A removed bound must not reappear from its initial default.
            if !input.contains_key(path) && !tree.path_from_server(path, &bound, &state).await? {
                state.set(path, Value::Null);
                continue;
            }
            // Query parameters arrive as text, so convert them as the field converts its state
            // for the browser. Never coerce malformed arrays or objects into a valid scalar.
            let value = state.get(path);
            if value.is_string() {
                let at = tree.at(&bound.sharing(&state), index);
                let converted = field.browser_state(&at, value).await?;
                state.set(path, converted);
            }
        }
        self.validated_input(&bound, key, &state, input).await
    }

    async fn validated_input(
        &self,
        context: &Context,
        key: &str,
        state: &FormState,
        input: &Map<String, Value>,
    ) -> laravel::Result<Value> {
        match self
            .handle_submit(context, key, state, input, None, None)
            .await?
        {
            Submission::Accepted(data) => Ok(data.result),
            Submission::Invalid(errors) => Err(errors.into_input().into()),
            _ => unreachable!("validation does not save"),
        }
    }

    /// Submit a form directly without syncing or reloading its draft.
    pub(crate) async fn submit_once(
        &self,
        context: &Context,
        key: &str,
        input: &Map<String, Value>,
    ) -> laravel::Result<Context> {
        let (bound, state, _) = self.resolve_request(context, key, input).await?;
        match self
            .handle_submit(&bound, key, &state, input, Some(Submit::Direct), None)
            .await?
        {
            Submission::Accepted(_) => Ok(bound),
            Submission::AfterCommitFailed(error) => Err(error),
            Submission::Invalid(errors) => Err(errors.into_input().into()),
            _ => unreachable!("direct submissions cannot conflict or replay"),
        }
    }

    async fn validate_parent(
        &self,
        context: &Context,
        key: &str,
        write: &Write<'_>,
        action: &mut Context,
    ) -> laravel::Result<Option<Value>> {
        match self
            .handle_submit(context, key, context.state(), write.input, None, None)
            .await?
        {
            Submission::Accepted(data) => {
                action.parent_data = Some(Arc::new(data.result));
                Ok(None)
            }
            Submission::AfterCommitFailed(error) => Err(error),
            Submission::Invalid(errors) => {
                let mut response = json!({"result":null, "outcome":"halt"});
                if write.mode == MethodMode::Apply {
                    response = json!({"result":response});
                }
                response["errors"] = Value::Object(errors.fields);
                Ok(Some(response))
            }
            _ => unreachable!("validation does not save"),
        }
    }

    /// Validates `state` and passes the values of the enabled, visible fields that are submitted,
    /// and of the hidden or disabled ones that opt in, to the submit handler, each after its
    /// `submit_using()` callback, and each repeater's as a list of its items. A component scope
    /// limits rules and submission, not comparison values.
    #[expect(
        clippy::too_many_lines,
        reason = "one pass over the fields decides, in order, what each validates and submits"
    )]
    async fn handle_submit(
        &self,
        context: &Context,
        key: &str,
        state: &FormState,
        input: &Map<String, Value>,
        mut submit: Option<Submit<'_>>,
        only: Option<Only<'_>>,
    ) -> laravel::Result<Submission> {
        #[cfg(feature = "database")]
        if submit.is_some()
            && let Some(hook) = self
                .action
                .as_ref()
                .and_then(|action| action.before_validate.as_ref())
        {
            hook(context.sharing(state)).await?;
        }
        let mut tree = self.tree(context, key, state).await?;
        let target = submit.as_ref().and_then(Submit::scope);
        let only = only.or_else(|| target.map(|(key, writing)| Only::Schema(key, writing)));
        let (only, scope) = match only {
            Some(Only::Schema(key, writing)) => {
                // Prefer the updated children. If a hook removed the scope itself, validate
                // the original components against the changed draft, not their old values.
                let (owner, present) = if let Some(owner) = tree.index_of(key) {
                    (owner, true)
                } else if submit.is_some() {
                    return Err(laravel::abort(404));
                } else {
                    tree = Arc::clone(&writing.tree);
                    (
                        tree.index_of(key).ok_or_else(|| laravel::abort(404))?,
                        false,
                    )
                };
                if submit.is_some()
                    && tree
                        .ancestors(owner)
                        .iter()
                        .any(|&index| tree.entries[index].item.is_some())
                {
                    return Err(laravel::abort(422));
                }
                (None, Some((owner, present, &writing.validation)))
            }
            Some(Only::Item(path, validate)) => (Some((path, validate)), None),
            None => (None, None),
        };
        let mut paths = Vec::new();
        let mut roots = Vec::new();
        let should_validate = only.is_none_or(|(_, validate)| validate);
        let mut invalid = SubmissionErrors::default();
        let mut values = Map::new();
        let mut left_out = HashSet::new();
        let mut skipped = HashSet::new();
        let mut unvalidated = HashSet::new();
        let mut repeaters = Vec::new();
        let mut scalars = Vec::new();
        let mut submitted = HashSet::new();
        // The fields whose rules run once their built-in validation passed, and the fields whose
        // values the rules read as submitted.
        let mut ruled = Vec::new();
        let mut converted = Vec::new();
        // Cache cleanup by component, not path: fields sharing a path can clean it differently.
        let mut cleaned = HashMap::new();
        // A Builder dialog edits the owner's browser draft, not a server fill.
        let initial = (!self.schema.edits_draft).then(|| {
            Arc::new(InitialValues {
                form: self.clone(),
                context: context.clone(),
                key: key.to_owned(),
                tree: Arc::clone(&tree),
                state: state.snapshot(),
                loaded: OnceLock::new(),
            })
        });
        #[cfg(feature = "database")]
        let saving = context.edit.as_ref().filter(|edit| edit.locking);

        for (index, field, path) in tree.fields() {
            if let Some((item, _)) = only
                && !path
                    .strip_prefix(item)
                    .is_some_and(|rest| rest.starts_with('.'))
            {
                continue;
            }

            // Exclusion applies to both items and slots, even when a slot field
            // has a sibling state path and opts in to submitting.
            let ancestors = tree.ancestors(index);
            let in_scope =
                scope.is_none_or(|(owner, ..)| index == owner || ancestors.contains(&owner));
            if scope.is_some() && in_scope && !tree.server_hidden(index, context, state).await? {
                paths.push(path.to_owned());
            }
            if ancestors.iter().any(|outer| skipped.contains(outer)) {
                continue;
            }

            // Exclude inaccessible columns before validation and custom save callbacks, too.
            #[cfg(feature = "database")]
            if !tree.allows_field_column(context, index, field) {
                skipped.insert(index);
                continue;
            }

            // Filling a newly revealed collection is not permission to replace its rows.
            // Adopted rows still need their full submitted shape, but are never written.
            if self.persistence.is_some() && field.base().has_relationship() {
                let included = input.get(path).is_some_and(Value::is_array);
                #[cfg(feature = "database")]
                let included = included || saving.is_some_and(|edit| edit.adopted(path));
                if !included {
                    skipped.insert(index);
                    continue;
                }
            }

            // The form keeps the stored value, but a request that changes it is refused rather
            // than ignored. The browser holds a collection as its item keys.
            if in_scope
                && let Some(attribute) = field.base().attribute_case()
                && input.get(path).is_some_and(|sent| {
                    !crate::expression::same(sent, &field.flat(state.get(path)))
                })
                && let Some(message) = crate::attribute::denial_message(
                    attribute.update_access(&tree.at(context, index)).await?,
                )
            {
                invalid
                    .fields
                    .insert(path.to_owned(), Value::String(message));
                skipped.insert(index);
                continue;
            }

            let resolved = &tree.resolve_field(index, context, state).await?.field;

            if resolved.relationship_over_limit()
                || (resolved.disabled || resolved.hidden)
                    && !submitted_anyway(&tree, index, resolved, context, state).await?
            {
                skipped.insert(index);
                continue;
            }

            // Each callback reads the form's state, in its own copy.
            let at = tree.at(&context.with_state(state.snapshot()), index);
            let mut value = state.get(path);
            // A draft opened above the limit sends null, not the explicit [] that clears
            // links. Validate the current selection, but don't synchronize it.
            let stale_selection = value.is_null() && resolved.persisted_selection.is_some();
            if stale_selection && let Some(selection) = resolved.persisted_selection.as_deref() {
                value = field.to_browser(&at, state, selection.clone()).await?;
                cleaned.insert(index, value.clone());
            }
            if field.base().has_state_cleanup()
                && let Value::String(text) = &mut value
            {
                field.base().clean_state(&at, text).await?;
                cleaned.insert(index, value.clone());
            }

            // An excluded field can still validate its descendants.
            let outer_left_out = ancestors.iter().any(|outer| left_out.contains(outer));
            let is_submitted =
                !outer_left_out && !stale_selection && field.is_submitted(&at, state).await?;

            let validated = should_validate
                && !ancestors.iter().any(|outer| unvalidated.contains(outer))
                && (is_submitted || field.is_validated(&at, state).await?);

            if !validated {
                unvalidated.insert(index);
            }

            // Derived values depend on edits. Other protected values only need validation
            // when the field rechecks them, such as a reference that may have expired.
            if (!in_scope && validated)
                || (resolved.disabled || resolved.hidden)
                    && field.base().derive_using.is_none()
                    && !(is_submitted && field.validates_protected_state())
                    && tree.path_from_server(path, context, state).await?
            {
                converted.push((index, field, path));
            } else if validated {
                let mut resolved = field.for_validation(&at, state, resolved).await?;
                resolved.initial = initial.as_ref().map(|initial| (Arc::clone(initial), index));

                if let Some(message) = field.validate_value(&at, &value, state, &resolved).await? {
                    let shows_all = &field.base().show_all_validation_messages;
                    let error = if shows_all.resolve_in(&at, state).await? {
                        Value::Array(vec![Value::String(message)])
                    } else {
                        Value::String(message)
                    };
                    invalid.fields.insert(path.to_owned(), error);
                    continue;
                }

                converted.push((index, field, path));

                if field.has_rules() {
                    ruled.push((index, field, path, resolved));
                }
            }

            if outer_left_out {
                continue;
            }

            if !is_submitted {
                left_out.insert(index);
                continue;
            }

            if !in_scope || (scope.is_some() && submit.is_none()) {
                continue;
            }

            if scope.is_some()
                && !ancestors
                    .iter()
                    .any(|&ancestor| tree.entries[ancestor].item.is_some())
            {
                roots.push(path);
            }
            submitted.insert(index);

            if field.item_schema().is_some() {
                // Shared paths have one set of rows. Keep children placed by earlier fields
                // and collapse the list only once, after all its nested lists.
                if get_path(&values, path).is_none() {
                    set_path(&mut values, path, field.item_skeleton(&value));
                    repeaters.push((field, path));
                } else if field.base().has_relationship()
                    && let (Some(identity), Value::Object(rows)) = (field.item_identity(), &value)
                {
                    // A plain repeater may have placed the rows without their selectors.
                    for (key, row) in rows {
                        set_path(
                            &mut values,
                            &format!("{path}.{key}.{identity}"),
                            row[identity].clone(),
                        );
                    }
                }
            } else {
                set_path(&mut values, path, value);
                scalars.push((index, field, path));
            }
        }

        // The `submitted_state()` of each converted field without items, worked out once for its
        // rules and the submit handler.
        let mut submitted_states = HashMap::new();

        if !ruled.is_empty() {
            for (index, field, path) in &converted {
                if field.item_schema().is_none() {
                    let at = tree.at(&context.with_state(state.snapshot()), *index);
                    let value = cleaned.remove(index).unwrap_or_else(|| state.get(path));
                    submitted_states.insert(*index, field.submitted_state(&at, value).await?);
                }
            }

            let mut checked = (*state.snapshot()).clone();
            for (index, _, path) in tree.fields() {
                if let Some(value) = submitted_states.get(&index).or_else(|| cleaned.get(&index)) {
                    set_path(&mut checked, path, value.clone());
                }
            }

            Self::validate_rules(
                &tree,
                context,
                state,
                Arc::new(checked),
                only.and_then(|(item, _)| item.rsplit_once('.').map(|(repeater, _)| repeater)),
                ruled,
                &mut invalid.fields,
            )
            .await?;
        }

        if let Some((owner, present, validation)) = scope {
            // Keep fields revealed by a hook editable unless it removed or hid their scope.
            let keep_draft = submit.is_none()
                && !invalid.fields.is_empty()
                && present
                && !tree.hidden_disabled(owner, context, state).await?.0;
            let mut checked = tree::lock(validation);
            let checked = checked.get_or_insert_default();
            checked.paths.extend(paths);
            if submit.is_none() {
                if invalid.fields.is_empty() {
                    return Ok(Submission::Accepted(Value::Null.into()));
                }
                let fields = invalid.fields.clone();
                let error: laravel::Error = invalid.into_input().into();
                checked.failure = Some((error.clone(), fields));
                checked.draft = keep_draft.then(|| state.checkpoint());
                return Err(error);
            }
            if invalid.fields.is_empty() && roots.is_empty() {
                return Err(laravel::abort(422));
            }
            let mut seen = HashSet::new();
            checked.saved = roots
                .into_iter()
                .filter(|path| seen.insert(*path))
                .map(str::to_owned)
                .collect();
        }
        if !invalid.fields.is_empty() {
            return Ok(Submission::Invalid(invalid));
        }

        if self.schema.edits_draft
            && matches!(&submit, Some(Submit::Method { dispatch, .. }) if dispatch.applies())
        {
            // Keep the declared draft, including nested item keys and pending uploads.
            values.clone_from(&state.snapshot());
            scalars.clear();
            repeaters.clear();
        }

        // The submitted input is stable across retries; stored uploads and transformed values aren't.
        #[cfg(feature = "database")]
        let pending = if let Some(Submit::Method {
            arguments,
            dispatch,
            ..
        }) = &submit
            && let Some(action) = &self.action
        {
            // A dialog sends its request ID with the arguments it opened with.
            let arguments = match dispatch {
                Dispatch::Mounted { owner, .. } => owner.arguments(),
                _ => arguments,
            };
            if action.requires_request_id() {
                let Some(pending) = action.claim(context, arguments, input).await? else {
                    return Ok(Submission::Replayed);
                };
                Some(pending)
            } else if arguments.contains_key("requestId") {
                // A delayed retry must not fall through to an ordinary write.
                return Err(laravel::abort(409));
            } else {
                None
            }
        } else {
            None
        };

        let conditions = HashMap::new();
        #[cfg(feature = "database")]
        let conditions = if self.persistence.is_some() || self.action_persistence.is_some() {
            tree.relationship_conditions(context, state, &values, "", &submitted, Some(input))
                .await?
        } else {
            conditions
        };
        #[cfg(feature = "database")]
        if let Some(edit) = saving
            && edit.deletion_conflict(&tree, state, &submitted, &conditions)?
        {
            return Ok(Submission::Conflict(conflict("structure")));
        }

        // Field transforms and the form handler must use the same access checks and
        // original item keys. An empty map still denies access to hidden fields that
        // opted into submission. Snapshots share the state until a callback changes it.
        let mut submission = context.clone();
        let mut uploads = None;
        for (index, entry) in tree.entries.iter().enumerate() {
            if entry.upload_policy().is_some()
                && let Some(key) = &entry.key
            {
                let targets = uploads.get_or_insert_with(HashMap::new);
                let (hidden, disabled) = tree.hidden_disabled(index, context, state).await?;
                if !hidden {
                    let at = tree.at(context, index).with_state(state.snapshot());
                    targets.insert(key.clone(), at.disabled_around(disabled));
                }
            }
        }
        submission.form_uploads = uploads.map(Arc::new);

        let saves = self.submit_using.is_some() || self.persistence.is_some();
        let stores_uploads = saves
            && matches!(
                submit,
                Some(Submit::Method {
                    dispatch: Dispatch::Page,
                    ..
                })
            );
        for (index, field, path) in scalars {
            let at = tree.at(&submission, index);
            let mut value = if let Some(value) = submitted_states.remove(&index) {
                value
            } else {
                let value = cleaned.remove(&index).unwrap_or_else(|| state.get(path));
                field
                    .submitted_state(&at.with_state(state.snapshot()), value)
                    .await?
            };
            if stores_uploads
                && let Some(Submit::Method { moves, .. }) = &mut submit
                && let Some(store) = &field.base().store_uploads
            {
                value = Box::pin(store.store_references(
                    at.with_state(state.snapshot()),
                    value,
                    moves,
                    target.is_none() || self.fill_using.is_some() || self.persistence.is_some(),
                ))
                .await?;
            }
            let mut value = field
                .submit_value(&at.with_state(state.snapshot()), value)
                .await?;
            if stores_uploads && field.upload_policy().is_some() {
                value = field
                    .save_file_attachments(&at.with_state(state.snapshot()), value)
                    .await?;
            }
            let value = field.apply_submit(&at, state, value).await?;
            set_path(&mut values, path, value);
        }

        // Collections inside others become lists or objects first, while the outer ones' items
        // still have their keys.
        let mut lists = HashMap::new();
        for (field, path) in repeaters.into_iter().rev() {
            // A simple repeater's items each become the value of the one field they hold.
            let simple = field.simple_item();
            let map_item = field.map_item();
            let collections: Vec<_> = tree
                .fields_at(path)
                .filter(|(index, _)| submitted.contains(index))
                .map(|(_, field)| field)
                .collect();
            let mut keys = Vec::new();
            let mut items = Vec::new();
            let mut named = HashMap::new();
            let mut object = Map::new();
            if let Some(Value::Object(rows)) = get_path(&values, path) {
                for (key, item) in rows {
                    if !collections
                        .iter()
                        .all(|field| field.should_submit_item(item))
                    {
                        continue;
                    }
                    if let Some((key_name, value_name)) = map_item {
                        let row = item.as_object();
                        // An unvalidated key can hold anything.
                        let name = match row.and_then(|row| get_path(row, key_name)) {
                            Some(Value::String(name)) if !name.is_empty() => name.clone(),
                            Some(Value::Number(name)) => name.to_string(),
                            _ => continue,
                        };
                        let value = row.and_then(|row| get_path(row, value_name)).cloned();
                        named.insert(name.clone(), join(key, value_name));
                        object.insert(name, value.unwrap_or(Value::Null));
                        continue;
                    }
                    keys.push(key.clone());
                    items.push(match simple {
                        Some(name) => item
                            .as_object()
                            .and_then(|values| get_path(values, name))
                            .cloned()
                            .unwrap_or(Value::Null),
                        None => item.clone(),
                    });
                }
            }

            let mut value = if map_item.is_some() {
                Value::Object(object)
            } else {
                Value::Array(items)
            };
            for (index, field) in tree.fields_at(path) {
                if !submitted.contains(&index) || field.item_schema().is_none() {
                    continue;
                }
                if field.simple_item() != simple || field.map_item() != map_item {
                    keys.clear();
                    named.clear();
                }
                if field.base().submit_using.is_none() {
                    continue;
                }
                let transformed = field
                    .apply_submit(&tree.at(&submission, index), state, value.clone())
                    .await?;
                if transformed != value {
                    #[cfg(feature = "database")]
                    if let Some(edit) = saving
                        && field.base().has_relationship()
                        && edit.subtree_changed(&tree, state, index)?
                        && EditSnapshot::selectors(&value) != EditSnapshot::selectors(&transformed)
                    {
                        return Ok(Submission::Conflict(conflict("structure")));
                    }
                    // A transform may reorder, remove or replace rows without retaining identity.
                    keys.clear();
                    named.clear();
                }
                value = transformed;
            }
            lists.insert(
                path,
                SubmittedList {
                    keys,
                    simple,
                    named: map_item.map(|_| named),
                },
            );
            set_path(&mut values, path, value);
        }

        let (dispatch, arguments, direct) = match submit {
            None => return Ok(Submission::Accepted(Value::Object(values).into())),
            Some(Submit::Direct) => (Dispatch::Page, Map::new(), true),
            Some(Submit::Method {
                dispatch,
                arguments,
                ..
            }) => (dispatch, arguments, false),
        };
        submission.converts_for = None;
        let writing = submission.with_state(values.clone()).writing();
        let result = async {
            let result = match (&self.persistence, &self.submit_using) {
                (Some(persistence), _) => {
                    #[cfg(feature = "database")]
                    let writing = if let Some(action) = &self.action {
                        // The next draft must not inherit the newly created subject.
                        let writing = if direct {
                            writing.clone()
                        } else if self.protects_against_conflicts || target.is_some() {
                            writing.with_arguments(arguments)
                        } else {
                            writing.with_arguments(arguments).writing()
                        };
                        action.authorize_submit(&writing).await?;
                        writing
                    } else {
                        writing.clone()
                    };
                    let save = (persistence.save)(
                        writing.clone(),
                        Arc::clone(&tree),
                        submitted,
                        conditions,
                    );
                    #[cfg(feature = "database")]
                    let outcome = if let Some(action) = &self.action {
                        action.save(&writing, pending, save).await
                    } else {
                        save.await
                    };
                    #[cfg(not(feature = "database"))]
                    let outcome = save.await;
                    #[cfg(feature = "database")]
                    if let Some(action) = &self.action
                        && !direct
                    {
                        match outcome {
                            // The comparison transaction still owns the lock. Delay feedback
                            // until it commits, keeping the saved subject for the next draft.
                            Ok(None) if self.protects_against_conflicts || target.is_some() => {
                                return Ok(Submission::Accepted(Value::Object(values).into()));
                            }
                            Ok(None) => {
                                context.mark_saved(key, true);
                                let record = writing
                                    .form_parent()
                                    .for_instance(persistence.model, writing.subject_instance());
                                let success =
                                    Box::pin(action.success(record, context, Some((&tree, state))))
                                        .await;
                                return Ok(match success {
                                    Ok(success) => Submission::Accepted(success.into()),
                                    Err(error) => Submission::AfterCommitFailed(error),
                                });
                            }
                            Ok(Some(error)) => return Ok(Submission::AfterCommitFailed(error)),
                            Err(error)
                                if !error.status().is_client_error()
                                    && !error.is::<ActionStop>()
                                    && !error.is::<StructureConflict>()
                                    && !error.is::<InvalidInput>() =>
                            {
                                return Err(ActionFailed::fail_write(error, action.failure));
                            }
                            Err(error) => return Err(error),
                        }
                    }
                    if let Some(error) = outcome? {
                        return Ok(Submission::AfterCommitFailed(error));
                    }
                    // The owner handoff runs only after the edit transaction has committed.
                    return Ok(Submission::Accepted(Value::Object(values).into()));
                }
                (_, Some(submit)) => {
                    // Only a handoff needs the original input after the handler consumes it.
                    let data = if dispatch.applies() {
                        values.clone()
                    } else {
                        mem::take(&mut values)
                    };
                    let handler = if arguments.is_empty() {
                        writing.clone()
                    } else {
                        let mut merged = writing.arguments().clone();
                        merged.extend(arguments);
                        writing.with_arguments(merged)
                    };
                    match submit(handler, data, direct).await {
                        Err(error)
                            if self.protects_against_conflicts && error.is::<EditConflict>() =>
                        {
                            return Ok(Submission::Rejected);
                        }
                        result => result?,
                    }
                }
                _ => Value::Null,
            };
            if saves && target.is_none() {
                context.mark_saved(key, true);
            }
            #[cfg(feature = "database")]
            if dispatch.applies()
                && let Some(form) = &self.action_persistence
            {
                form.retain_submission(context, &tree, &submitted, &conditions)
                    .await?;
            }
            dispatch
                .handoff(values, result)
                .await
                .map(Submission::Accepted)
        }
        .await;

        if let Err(error) = result {
            // Direct submissions return the original validation messages without draft paths.
            // Handoff validation cannot undo a successful local write.
            if direct || context.saved.get().is_some() {
                return Err(error);
            }
            if error.downcast_ref::<ResultSerializationError>().is_some() {
                return Ok(Submission::AfterCommitFailed(error));
            }
            let Some(handler_invalid) = editable_input(&error) else {
                return Err(error);
            };

            // Excluded lists have no submitted positions. A numeric browser key
            // there must never be mistaken for a handler's index.
            for (_, field, path) in tree.fields() {
                if field.item_schema().is_some() {
                    lists.entry(path).or_default();
                }
            }

            return Ok(Submission::Invalid(SubmissionErrors::from_input(
                handler_invalid,
                &lists,
            )));
        }

        if matches!(result, Ok(Submission::Accepted(_)))
            && let Some(rollback) = writing.publish_subject()
            && let Some((_, form)) = target
        {
            tree::lock(&form.validation)
                .as_mut()
                .expect("validated component")
                .rollback = Some(Box::new(rollback));
        }
        result
    }

    /// Validates `fields` against their `rules()`, adding the first message of each
    /// that fails to `invalid` by its state path, or every message as a list for a field that
    /// shows them all. Each field's rules run against its container,
    /// the object holding it, such as a repeater item or the form's root, keyed by its name
    /// within it, so a rule naming another field reads it as `Context::get` does. A shortcut may
    /// name a field outside the container with `../` or a leading `/`. Rules read submitted
    /// values, or the cleaned value for a field that didn't pass its built-in validation.
    async fn validate_rules(
        tree: &Arc<Tree>,
        context: &Context,
        state: &FormState,
        checked: Arc<Map<String, Value>>,
        single_item_repeater: Option<&str>,
        fields: Vec<(usize, &dyn Field, &str, ResolvedField)>,
        invalid: &mut Map<String, Value>,
    ) -> laravel::Result<()> {
        // One validation for each container, whose fields' rules all run, with the values of
        // the fields that shortcuts name outside it.
        let mut containers: BTreeMap<String, (Rules, Map<String, Value>)> = BTreeMap::new();
        // The paths of the fields that list every failing rule's message.
        let mut listed = HashSet::new();
        // The paths of the fields whose items have rules, whose items' messages show on them.
        let mut lists = HashSet::new();
        let shaped = rule_values(tree, &checked);

        for (index, field, path, resolved) in fields {
            let at = tree.at(&context.with_state(state.snapshot()), index);
            let levels = &tree.entries[index].container;
            let container = levels.join(".");
            let (rules, outside) = containers.entry(container.clone()).or_default();
            let mut named = Vec::new();
            // A repeater nested inside the selected item still validates all its own rows.
            let siblings = if single_item_repeater.is_some()
                && at.parent_repeater_state_path() == single_item_repeater
            {
                SiblingValues::Unchecked(Arc::clone(tree))
            } else {
                SiblingValues::Checked(Arc::clone(&checked))
            };

            // A path that leaves the container can't be read from it, so the rule reads the value
            // under an internal key, which messages name by the path's last segment in snake case, with
            // spaces for underscores.
            let rules_of_field = field
                .rules(&at, &siblings, &resolved, |other| {
                    if !other.starts_with('/') && !other.starts_with("../") {
                        return other.to_owned();
                    }

                    let absolute = relative(levels, &[], other);
                    let key = format!("__filament_path_{}", outside.len() + named.len());
                    let label = absolute
                        .rsplit('.')
                        .next()
                        .unwrap_or_default()
                        .snake()
                        .replace('_', " ");
                    let value = shaped
                        .get(&absolute)
                        .or_else(|| get_path(&checked, &absolute));
                    named.push((key.clone(), label, value.cloned().unwrap_or(Value::Null)));
                    key
                })
                .await?;

            for (key, label, value) in named {
                *rules = mem::take(rules).label(&key, label);
                outside.insert(key, value);
            }

            let item_rules = field.item_rules(&at).await?;

            if (rules_of_field.is_empty() && item_rules.is_empty()) || invalid.contains_key(path) {
                continue;
            }

            let name = if container.is_empty() {
                path
            } else {
                path.strip_prefix(&container)
                    .and_then(|name| name.strip_prefix('.'))
                    .unwrap_or(path)
            };
            // A field that shows each failing rule's message runs all of them.
            let shows_all = &field.base().show_all_validation_messages;
            let bail = if shows_all.resolve_in(&at, state).await? {
                listed.insert(path.to_owned());
                Vec::new()
            } else {
                vec![Rule::bail()]
            };
            let label = resolved.validation_label();
            *rules = mem::take(rules)
                .field(name, [bail.clone(), rules_of_field].concat())
                .label(name, label.clone())
                .nullable(name);

            // Each item's messages name the field.
            if !item_rules.is_empty() {
                *rules = mem::take(rules)
                    .each_value(name, [bail, item_rules].concat())
                    .item_label(name, label);
                lists.insert(path.to_owned());
            }
        }

        for (container, (rules, outside)) in containers {
            let mut input = if container.is_empty() {
                (*checked).clone()
            } else {
                match get_path(&checked, &container) {
                    Some(Value::Object(object)) => object.clone(),
                    _ => Map::new(),
                }
            };
            input.extend(outside);
            apply_rule_values(&mut input, &shaped, &container);

            // `Dimensions` rules find the files the file upload checked by their full path.
            if laravel::context::Context::current().is_some() {
                laravel::context::add_hidden(RULES_CONTAINER_KEY, &container);
            }
            match rules.validate(&input).await {
                Ok(()) => {}
                Err(ValidationError::Invalid(errors)) => {
                    add_rule_errors(invalid, &container, errors.errors(), &listed, &lists);
                }
                Err(ValidationError::Failed(error)) => return Err(error),
            }
        }

        Ok(())
    }

    /// Runs a method of the form, whose absolute key is `key`, or of a component inside it, for
    /// `request`, with the values the browser sent, and returns the response, or `None` when
    /// the form has no such component or method, or the component is hidden.
    ///
    /// A reading method, such as a select's `search`, may run alongside the form's other
    /// requests, so its changes to the values are dropped.
    ///
    /// The form's `afterStateUpdated` and `submit`, and the writing methods of the components
    /// inside it, such as a repeater's `add`, send the user's changes: the
    /// `after_state_updated()` hooks of the fields in `request.updated` run in order, then the
    /// writing method, then the hooks of the components around what changed, each once.
    /// Actions that validate the form run pending ancestor hooks before validation instead.
    /// The response holds the `state` they changed, by state path. The form renders again, as its
    /// `schema`, or as `nodes` by absolute key when everything that changed renders partially.
    /// `submit` then validates the values and returns `errors` by state path, or runs the
    /// form's submit handler and returns `submitted` with the form's state and schema as they load
    /// again. A disabled component's writing method, before or after the hooks, and the form's
    /// own methods when a component around the form disables it, fail with a `403`.
    pub(crate) async fn call(
        &self,
        context: &Context,
        key: &str,
        request: MethodRequest,
        dispatch: Dispatch<'_>,
    ) -> laravel::Result<Option<Value>> {
        let bound = self.bound(context, key).await?;
        match self.call_bound(bound, key, request, dispatch).await {
            Err(error) if error.is::<StructureConflict>() => Ok(Some(
                json!({"result":null,"conflict":conflict("structure")}),
            )),
            result => result,
        }
    }

    #[expect(
        clippy::too_many_lines,
        reason = "reads, hooks and submissions share one request and response"
    )]
    async fn call_bound(
        &self,
        bound: Context,
        key: &str,
        request: MethodRequest,
        dispatch: Dispatch<'_>,
    ) -> laravel::Result<Option<Value>> {
        if request.component == key
            && matches!(
                request.method.as_str(),
                "filament:authorizeForm" | "filament:refreshForm"
            )
        {
            dispatch.check(MethodMode::Read)?;
            return boxed(|| self.read_edit(bound, key, request)).await;
        }
        let MethodRequest {
            component,
            form: _,
            table,
            method: name,
            arguments,
            state: input,
            loaded_schemas,
            edit_baseline,
            resolutions,
            updated,
            old,
        } = request;
        if !self.protects_against_conflicts && edit_baseline.is_some() {
            return Ok(Some(
                json!({"result":null,"conflict":{"fields":[],"reason":"reload"}}),
            ));
        }
        let input = input.unwrap_or_default();
        let arguments = arguments.unwrap_or_default();
        let bound = {
            let mut bound = bound;
            if let Some(proof) = &edit_baseline
                && bound.has_subject()
            {
                let edit = EditSnapshot::open(
                    proof,
                    name == SUBMIT && component == key,
                    &input,
                    updated.as_deref().unwrap_or_default(),
                );
                if boxed(|| edit.different_actor(&bound)).await? {
                    return Ok(Some(
                        json!({"result":null,"conflict":conflict("unavailable")}),
                    ));
                }
                if !boxed(|| self.bind_edit_subject(&bound, &edit)).await? {
                    return Ok(Some(json!({"result":null,"conflict":conflict("reload")})));
                }
                bound.edit = Some(Arc::new(edit));
            }
            bound
        };
        let (mut bound, state, mut tree) = boxed(|| self.resolve_bound(bound, key, &input)).await?;
        let context = &bound;

        if name == "filament:load" {
            dispatch.check(MethodMode::Read)?;
            return Ok(Some(
                json!({ "result": boxed(|| tree.load(&component, context, &state, &arguments)).await? }),
            ));
        }

        if name == "filament:refresh" {
            dispatch.check(MethodMode::Read)?;
            return Ok(Some(
                json!({ "result": boxed(|| tree.poll(&component, context, &state, &arguments)).await? }),
            ));
        }

        let mut submit = None;
        let updated = updated.unwrap_or_default();
        let render_form = component == key
            && name == AFTER_STATE_UPDATED
            && arguments.get("render") == Some(&Value::Bool(true));
        let mut collection_write = updated.iter().any(|path| {
            tree.fields_at(path)
                .any(|(_, field)| field.item_schema().is_some())
        });
        let write = if component == key && matches!(name.as_str(), AFTER_STATE_UPDATED | SUBMIT) {
            dispatch.check(MethodMode::Write)?;

            // A form inside a disabled component can't change, so it can't send changes or
            // save, which would pass its handler none of its fields.
            if context.disabled_outside() {
                return Err(disabled_component());
            }

            if name == SUBMIT {
                submit = Some(SubmitRequest {
                    dispatch,
                    arguments,
                    has_baseline: edit_baseline.is_some(),
                    resolutions,
                    scope: None,
                });
            }
            None
        } else {
            let Some((method, index)) = self.method(&tree, key, &component, &name) else {
                return Ok(None);
            };

            // A hidden component can't be used. Its changes still reach the server through the
            // form, whose `run_hooks()` skips its hook, as it does a disabled one's.
            if let Some(index) = index
                && !boxed(|| tree.usable(index, context, &state, method.mode != MethodMode::Read))
                    .await?
            {
                return Ok(None);
            }
            dispatch.check(method.mode)?;
            if context.disabled_outside() && method.mode != MethodMode::Read {
                return Err(disabled_component());
            }

            if !method.mode.writes() {
                let at = match index {
                    Some(index) => {
                        boxed(|| tree.method_context(context, &state, index, table)).await?
                    }
                    None => tree.root(context),
                };
                let mut response =
                    boxed(|| method.call(at.with_state(state.snapshot()), arguments)).await?;
                boxed(|| {
                    tree.render_method_schema(index, &name, &mut response.result, context, &state)
                })
                .await?;
                return Ok(Some(response.into()));
            }

            collection_write |= index
                .and_then(|index| tree.entries[index].field())
                .and_then(Field::item_schema)
                .is_some();
            Some(Write {
                input: &input,
                component: component.clone(),
                table,
                name,
                mode: method.mode,
                validate_parent: method.validate_parent,
                settle_pending: method.settle_pending,
                identities: index.map(|index| tree.identities(index, &state)),
                arguments,
                resolutions,
            })
        };

        let mut manual =
            (self.persistence.is_none() && context.edit.is_some()).then(|| ManualInput {
                values: input.clone(),
                pending: updated.clone(),
                written: HashSet::new(),
            });
        if let Some(manual) = &mut manual {
            (tree, _) =
                boxed(|| self.restore_manual(context, key, (tree, state), manual, None)).await?;
        }

        let old = old.unwrap_or_default();
        let ran = boxed(|| {
            self.run_changes(
                context,
                key,
                &mut tree,
                (&updated, &input, &old),
                write,
                manual.as_mut(),
            )
        })
        .await?;
        let Some(Changes {
            mut response,
            mut render,
            written,
            convert_all,
            saved,
        }) = ran
        else {
            return Ok(None);
        };

        if response["conflict"].get("reason").is_some() {
            return Ok(Some(response));
        }
        #[cfg(feature = "database")]
        if !saved.is_empty() {
            // Redirecting after a section save would discard the rest of the draft.
            if let Some(redirect) = &self.edit_page_redirect
                && !matches!(redirect.resolve(&bound).await?, EditDestination::Stay)
            {
                return Ok(Some(json!({"result":null, "savedWithoutReload":true})));
            }
            if bound.form_columns.is_some() {
                boxed(|| self.resolve_action_columns(&mut bound)).await?;
            }
        }
        let context = &bound;
        let after = boxed(|| {
            self.state_after_changes(
                context,
                (key, &input),
                &tree,
                (&written, convert_all),
                manual.as_mut(),
                None,
            )
        })
        .await?;
        if !saved.is_empty() {
            if self.persistence.is_some() || self.fill_using.is_some() {
                let (fresh, _, _, proof) =
                    boxed(|| self.refill(context, key, false, Some((&after, &saved)))).await?;
                let fresh = fresh.snapshot();
                for path in &saved {
                    if let Some(value) = get_path(&fresh, path) {
                        after.set(path, value.clone());
                    }
                }
                if let Some(proof) = proof {
                    response["editBaseline"] = proof.into();
                }
            }
            response["savedPaths"] = saved.into();
        }
        let (changes, selection_limit_changed) =
            boxed(|| self.changed_state(context, key, &input, &after)).await?;

        if !changes.is_empty() {
            response["state"] = Value::Object(changes.clone());
        }

        if let Some(submit) = submit
            && boxed(|| self.submit_into(&mut response, context, key, &after, &input, submit))
                .await?
        {
            return Ok(Some(response));
        }

        #[cfg(feature = "database")]
        if self.persistence.is_some()
            && response.get("editBaseline").is_none()
            && let Some(snapshot) = &context.edit
            && let Some(extended) =
                boxed(|| self.extend_edit(context, key, &after, snapshot)).await?
        {
            response["editBaseline"] = extended.into();
        }

        // A hook can reveal rows the browser retained. They aren't in the old
        // tree or the response delta, which includes only changed values.
        let settled = boxed(|| self.tree(context, key, &after)).await?;
        // A dynamic schema can remove or introduce a preview, so check both trees.
        if render_form
            || selection_limit_changed
            || (collection_write && (tree.has_display_items() || settled.has_display_items()))
        {
            render = Render::Form;
        }
        let mut held = Self::flat(&settled, &after);
        boxed(|| self.render_surfaces(&mut response, &settled, context, &after)).await?;
        held.extend(changes);
        boxed(|| {
            self.render_into(
                &mut response,
                render,
                &mut bound,
                key,
                &held,
                (
                    &updated,
                    &component,
                    loaded_schemas.as_deref().unwrap_or_default(),
                ),
            )
        })
        .await?;

        Ok(Some(response))
    }

    async fn read_edit(
        &self,
        mut context: Context,
        key: &str,
        request: MethodRequest,
    ) -> laravel::Result<Option<Value>> {
        if !self.protects_against_conflicts || !context.has_subject() {
            return Ok(None);
        }
        let arguments = request.arguments.unwrap_or_default();
        let joining = request.method == "filament:authorizeForm";
        if joining || arguments.contains_key("scope") {
            let Some(subscription) = self.subscription(&context, key).await? else {
                return Ok(None);
            };
            if arguments.get("scope").and_then(Value::as_str) != Some(&subscription.scope) {
                return Ok(None);
            }
            if joining {
                return Ok(Some(
                    json!({"result": subscription.authorize(arguments.get("socketId"))?}),
                ));
            }
        }

        let proof = request.edit_baseline.ok_or_else(|| laravel::abort(422))?;
        let mut input = request.state.unwrap_or_default();
        let pending = request.updated.as_deref().unwrap_or_default();
        let snapshot = Arc::new(EditSnapshot::open(&proof, true, &input, pending));
        if snapshot.different_actor(&context).await? {
            return Ok(Some(
                json!({"result":null,"conflict":conflict("unavailable")}),
            ));
        }
        if !self.bind_edit_subject(&context, &snapshot).await? {
            return Ok(None);
        }
        context.edit = Some(Arc::clone(&snapshot));
        let only = arguments
            .get("only")
            .filter(|value| !value.is_null())
            .map(|paths| HashSet::<String>::deserialize(paths).map_err(|_| laravel::abort(422)))
            .transpose()?;
        if only.iter().flatten().any(|path| path.trim().is_empty()) {
            return Err(laravel::abort(422));
        }
        let fresh = self.initial_state(&context, key).await?;
        let current = self.tree(&context, key, &fresh).await?;
        context.memo().keep_fill(key, &fresh);
        let (context, draft, tree) = self.resolve_bound(context, key, &input).await?;
        let refresh = snapshot
            // tenantquery:allow refresh: Merge the saved form values into this draft.
            .refresh(
                &context,
                (&current, &fresh),
                (&tree, &draft),
                &mut input,
                only.as_ref(),
                pending,
            )
            .await?;
        let source = if tree.persistent {
            Input::State {
                state: &draft,
                writes: &[],
                before: &tree,
                sent: &input,
            }
        } else {
            Input::Flat(&input)
        };
        let state = self.submitted_state(&context, key, source, false).await?;
        let settled = self.tree(&context, key, &state).await?;
        let displayed = Self::browser_flat(&settled, &context, &state).await?;
        let proof = snapshot.finish_refresh(
            refresh,
            (&current, &fresh),
            &tree,
            (&settled, &state),
            &displayed,
        )?;
        let mut response = json!({
            "result": null,
            "editBaseline": proof,
            "state": displayed,
            "schema": settled.render_all(&settled.roots, &context, &state).await?,
            "surfaces": {},
        });
        self.render_layout(&mut response, &settled, &context, &state)
            .await?;
        self.render_surfaces(&mut response, &settled, &context, &state)
            .await?;
        Ok(Some(response))
    }

    pub(crate) async fn resolve_request(
        &self,
        context: &Context,
        key: &str,
        input: &Map<String, Value>,
    ) -> laravel::Result<(Context, FormState, Arc<Tree>)> {
        self.resolve_bound(self.bound(context, key).await?, key, input)
            .await
    }

    async fn resolve_bound(
        &self,
        mut bound: Context,
        key: &str,
        input: &Map<String, Value>,
    ) -> laravel::Result<(Context, FormState, Arc<Tree>)> {
        // Uploads trust existing files the server fills, never values only the browser sent.
        // A dialog's form may fill from the browser's arguments or the owner's draft.
        if !bound.is_mounted() {
            let (form, filling, form_key) = (self.clone(), bound.clone(), key.to_owned());
            bound.filled = Some(FilledState(Arc::new(move || {
                let (form, filling, form_key) = (form.clone(), filling.clone(), form_key.clone());
                Box::pin(async move { form.filled(&filling, &form_key).await })
            })));
        }
        let state = self
            .submitted_state(&bound, key, Input::Flat(input), true)
            .await?;
        let tree = self.tree(&bound, key, &state).await?;
        self.check_collection_keys(&tree, input)?;
        Ok((bound, state, tree))
    }

    fn method(
        &self,
        tree: &Tree,
        key: &str,
        component: &str,
        name: &str,
    ) -> Option<(Method, Option<usize>)> {
        if component == key {
            return Some((self.surfaces.method(name)?, None));
        }
        let index = tree.index_of(component)?;
        Some((tree.entries[index].method(name)?, Some(index)))
    }

    fn changing(&self, context: &Context, tree: &Tree) -> Context {
        let called = context.with_state(Arc::clone(&tree.values));
        if self.persistence.is_some() || context.edit.is_some() {
            called.state().track_writes();
        }
        called
    }

    /// Runs the hooks and optional write. `tree` tracks the last settled values so a
    /// validating action's own changes aren't converted together with earlier hook writes.
    #[expect(
        clippy::too_many_lines,
        reason = "the hooks, the write and both bubbling passes share one draft and one run of the form's own hook"
    )]
    async fn run_changes(
        &self,
        context: &Context,
        key: &str,
        tree: &mut Arc<Tree>,
        (updated, input, old): (&[String], &Map<String, Value>, &Map<String, Value>),
        write: Option<Write<'_>>,
        mut manual: Option<&mut ManualInput>,
    ) -> laravel::Result<Option<Changes>> {
        let mut called = self.changing(context, tree);
        // A field changed more than once counts in the place of its last change.
        let form_hooked = self.after_state_updated.is_some();
        let updated = last_changes(tree, updated, form_hooked)?;
        let direct = self.run_hooks(&called, key, &updated, input, old).await?;
        let mut bubbling: Vec<Changed> = updated.iter().cloned().map(Changed::Path).collect();
        let mut render = Render::after(tree, &updated, &called, form_hooked).await?;
        let mut ran_form = false;
        let mut response = json!({"result":null});
        let mut convert_all = false;
        let mut saved = Vec::new();

        if let Some(mut write) = write {
            let mut bubbled = Vec::new();
            if (write.validate_parent || write.settle_pending) && !bubbling.is_empty() {
                bubbled = self
                    .run_bubbled(
                        &called,
                        key,
                        &bubbling,
                        &direct,
                        Some(&write.component),
                        &mut ran_form,
                    )
                    .await?;
                bubbling.clear();

                // Settle defaults and protected values as on submit, before rechecking the action.
                let settled = self
                    .state_after_changes(
                        context,
                        (key, write.input),
                        tree,
                        (called.state(), false),
                        manual.as_deref_mut(),
                        None,
                    )
                    .await?;
                *tree = self.tree(context, key, &settled).await?;
                called = self.changing(context, tree);
            }
            let called = &called;
            let method_tree = self.tree(called, key, called.state()).await?;
            let Some((method, index)) = self
                .resolve_write(&method_tree, called, key, &write)
                .await?
            else {
                return Ok(None);
            };

            let (before, write_count) = called.state().checkpoint();
            let mut writing = index
                .map_or_else(
                    || method_tree.root(called),
                    |index| method_tree.at_method(called, index, write.table.clone()),
                )
                .writing();
            let form = Arc::new(WritingForm {
                form: self.clone(),
                context: called.clone(),
                key: key.to_owned(),
                input: write.input.clone(),
                resolutions: write.resolutions.take(),
                manual: manual.as_deref().cloned(),
                write_count,
                settled: Mutex::new(Arc::clone(tree)),
                tree: Arc::clone(&method_tree),
                index,
                validation: Mutex::default(),
                rejection: Mutex::default(),
            });
            writing.writing_form = Some(Arc::clone(&form));
            if method.validate_parent {
                if let Some(invalid) = self
                    .validate_parent(called, key, &write, &mut writing)
                    .await?
                {
                    return Ok(Some(Changes {
                        response: invalid,
                        render: Render::Form,
                        written: called.state().clone(),
                        convert_all: false,
                        saved,
                    }));
                }
                response["errors"] = json!({});
            }
            let applying = method.mode == MethodMode::Apply;
            let result = method.call(writing.clone(), write.arguments).await;
            let mut scoped_errors = None;
            if let Some(rejection) = tree::lock(&form.rejection).take() {
                response = rejection;
            }
            let validation = tree::lock(&form.validation).take();
            if let Some(mut validation) = validation {
                #[cfg(feature = "database")]
                if let Some((transaction, moves)) = validation.pending {
                    let committed = match transaction.outcome() {
                        Some(TransactionOutcome::Committed) => true,
                        Some(TransactionOutcome::RolledBack) => false,
                        // Neither copy is safe to delete without a known outcome.
                        _ => {
                            return Err(
                                ActionStop::Unknown(crate::localization::get(UNCOMMITTED)).into()
                            );
                        }
                    };
                    validation.committed = committed;
                    if !committed && let Some(rollback) = validation.rollback {
                        rollback();
                    }
                    for pending in moves {
                        pending.finish(committed).await;
                    }
                }
                let mut seen = HashSet::new();
                validation.paths.retain(|path| seen.insert(path.clone()));
                response["validatedPaths"] = validation.paths.into();
                if validation.committed {
                    context.mark_saved(key, true);
                    saved = validation.saved;
                }
                scoped_errors = validation
                    .failure
                    .map(|(error, fields)| (error, fields, validation.draft));
            }
            let mut rejected_draft = None;
            let (mut method_response, rejected) = match result {
                Ok(result) => {
                    let rejected = applying && result.result.get("submitted").is_none();
                    (result, rejected)
                }
                // Discard the stopped action's draft changes, but still acknowledge the committed save.
                Err(ref error)
                    if !saved.is_empty()
                        && let Some(stop) = error.downcast_ref::<ActionStop>() =>
                {
                    stop.write_to(&mut response);
                    (Value::Null.into(), true)
                }
                Err(ref error) if let Some(stop) = context.action_stop(error) => {
                    stop.write_to(&mut response);
                    (Value::Null.into(), true)
                }
                // A method may catch the scoped failure and return a different 422.
                Err(ref error)
                    if let Some((original, errors, draft)) = scoped_errors
                        && let Some(input) = editable_input(error)
                        && original
                            .downcast_ref::<InvalidInput>()
                            .is_some_and(|scoped| ptr::eq(input, scoped)) =>
                {
                    rejected_draft = draft;
                    response["errors"] = Value::Object(errors);
                    (Value::Null.into(), true)
                }
                Err(ref error)
                    if method.mode == MethodMode::Action
                        && let Some(invalid) = editable_input(error) =>
                {
                    // Direct actions use draft paths, not submitted repeater positions.
                    let errors = SubmissionErrors::from_input(invalid, &HashMap::new());
                    response["errors"] = Value::Object(errors.fields);
                    (Value::Null.into(), true)
                }
                Err(error) => return Err(error),
            };
            // Preserve the writing scope while the item check resolves the changed state.
            let rollback = if rejected {
                let (values, writes) =
                    rejected_draft.unwrap_or_else(|| (before.clone(), write_count));
                called.state().restore(values, writes);
                None
            } else {
                writing.publish_subject()
            };

            // Keep the replacement only when the form and its repeaters pass the item check.
            let too_many = self.holds_too_many_items(called, key, &before).await;
            let subject_changed = if matches!(too_many, Ok(false)) {
                rollback.is_some()
            } else {
                if let Some(rollback) = rollback {
                    rollback();
                }
                too_many?;
                called.state().restore(before.clone(), write_count);
                if applying && !rejected {
                    reject_handoff(context, &mut method_response.result)?;
                } else if !applying {
                    method_response = Value::Null.into();
                }
                false
            };
            method_response.write_to(&mut response);

            // Only field methods without hooks can render partially.
            let partial = index.filter(|&index| {
                !applying
                    && !subject_changed
                    && method_tree.entries[index].field().is_some()
                    && !form_hooked
                    && !method_tree.has_hooks(index)
            });
            render = render.and(partial.map(|_| vec![write.component]));

            // An action may change how a sibling converts without editing that field.
            // A successful subject replacement affects conversion but isn't a field edit.
            let changed = !called.state().holds(&before);
            convert_all =
                (applying || method.mode == MethodMode::Action) && (changed || subject_changed);
            if changed {
                let settled = tree::lock(&form.settled);
                if !Arc::ptr_eq(tree, &settled) {
                    *tree = Arc::clone(&settled);
                    convert_all &= subject_changed || !called.state().holds(&tree.values);
                }
            }
            if let Some(index) = index.filter(|_| changed) {
                bubbling.push(Changed::Component {
                    tree: method_tree,
                    index,
                    bubbled,
                });
            }
        }

        if !bubbling.is_empty() {
            self.run_bubbled(&called, key, &bubbling, &direct, None, &mut ran_form)
                .await?;
        }

        let written = called.state().clone();
        Ok(Some(Changes {
            response,
            render,
            written,
            convert_all,
            saved,
        }))
    }

    // Hooks can replace the method or its item, hide the component or disable it.
    async fn resolve_write(
        &self,
        tree: &Tree,
        called: &Context,
        key: &str,
        write: &Write<'_>,
    ) -> laravel::Result<Option<(Method, Option<usize>)>> {
        let Some((method, index)) = self.method(tree, key, &write.component, &write.name) else {
            return Ok(None);
        };
        if method.mode != write.mode
            || method.validate_parent != write.validate_parent
            || method.settle_pending != write.settle_pending
        {
            return Ok(None);
        }
        if let Some(index) = index
            && !tree.usable(index, called, called.state(), true).await?
        {
            return Ok(None);
        }
        if index.map(|index| tree.identities(index, called.state())) != write.identities {
            return Err(InvalidInput::new()
                .with(
                    "arguments",
                    crate::localization::get("filament-forms::validation.items.stale_action"),
                )
                .into());
        }
        Ok(Some((method, index)))
    }

    async fn holds_too_many_items(
        &self,
        context: &Context,
        key: &str,
        before: &Map<String, Value>,
    ) -> laravel::Result<bool> {
        let tree = self.tree(context, key, context.state()).await?;
        let mut total = 0;
        for (_, field, path) in tree.state_fields() {
            if field.item_schema().is_none() {
                continue;
            }
            let count = item_keys(&context.state().get(path)).count();
            total += count;
            if count > get_path(before, path).map_or(0, |value| item_keys(value).count())
                && count > tree.max_items_for_processing_at(context, path).await?
            {
                return Ok(true);
            }
        }

        Ok(total > self.max_items_for_processing.resolve(context).await?)
    }

    // A driver can reveal another omitted field, or an edit dropped by the
    // previous projection. Rebuild from browser values and actual writes only.
    async fn restore_manual(
        &self,
        context: &Context,
        key: &str,
        (mut tree, mut state): (Arc<Tree>, FormState),
        manual: &mut ManualInput,
        source: Option<Input<'_>>,
    ) -> laravel::Result<(Arc<Tree>, FormState)> {
        let snapshot = context.edit.as_ref().expect("protected manual edit");
        for _ in 0..RESOLVE_LIMIT {
            let mut reproject = false;
            if let Some(source @ Input::State { state: held, .. }) = source {
                for (_, field, path) in tree.fields() {
                    if source.wrote(path) {
                        manual.written.insert(path.to_owned());
                        manual
                            .values
                            .insert(path.to_owned(), field.flat(held.get(path)));
                    } else if field.item_schema().is_some() && source.implicit(path) {
                        // A child write doesn't replace the browser's membership or order.
                        // Don't silently drop a write to a row the editor removed, either.
                        if let Some(rows) = manual.values.get(path) {
                            let keys: HashSet<_> = item_keys(rows).collect();
                            if item_keys(&held.get(path)).any(|key| !keys.contains(&key)) {
                                return Err(StructureConflict.into());
                            }
                        }
                    } else if get_path(&held.snapshot(), path).is_some() {
                        continue;
                    }
                    if let Some(value) = manual.values.get(path)
                        && field.flat(state.get(path)) != *value
                        && !tree.path_from_server(path, context, &state).await?
                    {
                        reproject = true;
                    }
                }
            }
            if tree
                .fields()
                .any(|(_, _, path)| !manual.values.contains_key(path))
            {
                reproject |= snapshot
                    .restore_manual(
                        self,
                        context,
                        (&tree, &state),
                        &mut manual.values,
                        &manual.pending,
                        &manual.written,
                    )
                    .await?;
            }
            if !reproject {
                return Ok((tree, state));
            }
            state = self
                .submitted_state(context, key, Input::Flat(&manual.values), source.is_none())
                .await?;
            tree = self.tree(context, key, &state).await?;
        }
        Err(StructureConflict.into())
    }

    async fn state_after_changes(
        &self,
        context: &Context,
        (key, input): (&str, &Map<String, Value>),
        before: &Tree,
        (written, convert_all): (&FormState, bool),
        manual: Option<&mut ManualInput>,
        scope: Option<(&str, &Tree)>,
    ) -> laravel::Result<FormState> {
        let (held, writes) = written.finish_writes();

        // Keep each write's source: a later sibling may change its conversion settings.
        let mut originals = HashMap::new();

        for _ in 0..RESOLVE_LIMIT {
            let source = Input::State {
                state: &held,
                writes: &writes,
                before,
                sent: input,
            };
            let after = self.submitted_state(context, key, source, false).await?;
            let tree = self.tree(context, key, &after).await?;
            let mut converted = false;
            let mut seen = HashSet::new();

            // Convert a removed step's answers in the same passes, without overwriting
            // protected or defaulted values on surviving fields.
            let mut restored = Vec::new();
            if let Some((scope, original)) = scope
                && tree.index_of(scope).is_none()
                && let Some(owner) = original.index_of(scope)
            {
                let values = held.snapshot();
                for entry @ (index, _, path) in original.fields() {
                    if get_path(&tree.values, path).is_none()
                        && original.ancestors(index).contains(&owner)
                        && let Some(value) = get_path(&values, path)
                    {
                        after.set(path, value.clone());
                        restored.push((original, entry));
                    }
                }
            }

            let current = tree.fields().map(|entry| (tree.as_ref(), entry));
            for (owner, (index, field, path)) in current.chain(restored) {
                if field.item_schema().is_some() || !seen.insert(path) {
                    continue;
                }

                let value = originals
                    .get(path)
                    .cloned()
                    .or_else(|| get_path(&held.snapshot(), path).cloned());
                let Some(value) = value else {
                    continue;
                };

                if (!convert_all && get_path(&before.values, path) == Some(&value))
                    || tree.path_from_server(path, context, &after).await?
                {
                    continue;
                }

                // A newly revealed relationship may have restored a different record at
                // a helper's item key. Only explicit writes can override its loaded value.
                if convert_all
                    && self.persistence.is_some()
                    && !source.wrote(path)
                    && get_path(&held.snapshot(), path) != get_path(&after.snapshot(), path)
                {
                    continue;
                }

                originals.insert(path.to_owned(), value.clone());
                let value = field
                    .to_browser(&owner.at(context, index), &after, value)
                    .await?;

                if value != after.get(path) {
                    held.set(path, value.clone());
                    after.set(path, value);
                    converted = true;
                }
            }

            if !converted {
                if let Some(manual) = manual {
                    let (_, after) = self
                        .restore_manual(context, key, (tree, after), manual, Some(source))
                        .await?;
                    return Ok(after);
                }
                return Ok(after);
            }
        }

        Err(laravel::Error::msg(format!(
            "the values of the form `{key}` kept changing as they converted to browser representation"
        )))
    }

    #[cfg(feature = "database")]
    async fn extend_edit(
        &self,
        context: &Context,
        key: &str,
        after: &FormState,
        snapshot: &EditSnapshot,
    ) -> laravel::Result<Option<String>> {
        let tree = self.tree(context, key, after).await?;
        let Some(shown) = snapshot.extending(context, &tree, after).await? else {
            return Ok(None);
        };
        let (state, current) = self.edit_state(context, key, after, &tree).await?;
        snapshot.extend(&current, &state, &shown)
    }

    async fn compare_edit(
        &self,
        context: &Context,
        key: &str,
        draft: &FormState,
        tree: &Tree,
        resolutions: &Value,
        scope: Option<&str>,
    ) -> laravel::Result<Option<Value>> {
        let snapshot = context.edit.as_ref().expect("protected edit");
        let (fresh, current) = self.edit_state(context, key, draft, tree).await?;
        context.memo().keep_fill(key, &fresh);
        snapshot
            .reconcile(
                self,
                context,
                resolutions,
                &fresh,
                &current,
                draft,
                tree,
                scope,
            )
            .await
    }

    async fn submit_edit(
        &self,
        context: &Context,
        key: &str,
        after: &FormState,
        input: &Map<String, Value>,
        resolutions: &Value,
        submit: Submit<'_>,
    ) -> laravel::Result<Submission> {
        let Some(snapshot) = &context.edit else {
            return Ok(Submission::Conflict(conflict("reload")));
        };
        let draft = FormState::new(after.snapshot());
        let tree = self.tree(context, key, &draft).await?;
        let scope = submit.scope().map(|(key, _)| key);
        if let Some(conflict) = self
            .compare_edit(context, key, &draft, &tree, resolutions, scope)
            .await?
        {
            return Ok(Submission::Conflict(conflict));
        }
        let merged = self
            .submitted_state(
                context,
                key,
                Input::State {
                    state: &draft,
                    writes: &[],
                    before: &tree,
                    sent: input,
                },
                false,
            )
            .await?;
        let candidate = self.tree(context, key, &merged).await?;
        if !snapshot.checked_mapping(&candidate, &merged, scope)? {
            return Ok(Submission::Conflict(conflict("structure")));
        }
        let result = self
            .handle_submit(context, key, &merged, input, Some(submit), None)
            .await?;
        if !matches!(result, Submission::Rejected) {
            return Ok(result);
        }

        // The service refused the conditional write. Compare the original draft,
        // not the values adopted from the service during the failed attempt.
        self.subject
            .as_ref()
            .expect("manual edit")
            // tenantquery:allow refresh: Resolve the manual subject again after a rejected write.
            .refresh(context)
            .await?;
        if !self.bind_edit_subject(context, snapshot).await? {
            return Ok(Submission::Conflict(conflict("reload")));
        }
        let draft = FormState::new(after.snapshot());
        let tree = self.tree(context, key, &draft).await?;
        let conflict = self
            .compare_edit(context, key, &draft, &tree, resolutions, scope)
            .await?;
        Ok(Submission::Conflict(
            conflict.unwrap_or_else(|| json!({"fields":[]})),
        ))
    }

    async fn submit_request(
        &self,
        context: &Context,
        key: &str,
        after: &FormState,
        input: &Map<String, Value>,
        request: SubmitRequest<'_>,
        moves: &mut Vec<UploadMove>,
    ) -> laravel::Result<Submission> {
        let submit = Submit::Method {
            dispatch: request.dispatch,
            arguments: request.arguments,
            moves,
            scope: request.scope,
        };
        let resolutions = request.resolutions.as_ref().unwrap_or(&Value::Null);
        if self.protects_against_conflicts && self.persistence.is_none() {
            return self
                .submit_edit(context, key, after, input, resolutions, submit)
                .await;
        }
        #[cfg(feature = "database")]
        if self.protects_against_conflicts
            && context.has_subject()
            && let Some(persistence) = &self.persistence
        {
            let connection = match persistence.connection {
                Some(name) => db::connection(name)?,
                None => db::default_connection()?,
            };
            let mut writing = context.clone();
            writing.edit = Some(Arc::new(EditSnapshot::locking(context)));
            let mut written = false;
            let result = connection
                .transaction(async |_| {
                    (persistence.lock)(writing.with_state(after.snapshot())).await?;
                    self.resolve_action_columns(&mut writing).await?;
                    let result = Box::pin(self.submit_edit(
                        &writing,
                        key,
                        after,
                        input,
                        resolutions,
                        submit,
                    ))
                    .await?;
                    written = matches!(result, Submission::Accepted(_));
                    Ok(result)
                })
                .await;
            return match result {
                Err(error) if error.is::<StructureConflict>() => {
                    Ok(Submission::Conflict(conflict("structure")))
                }
                Err(error) if written && error.is::<db::AfterCommitError>() => {
                    Ok(Submission::AfterCommitFailed(error))
                }
                result => result,
            };
        }
        if request.has_baseline || request.resolutions.is_some() {
            return Ok(Submission::Conflict(json!({"fields":[],"reason":"reload"})));
        }
        self.handle_submit(context, key, after, input, Some(submit), None)
            .await
    }

    /// Validates `after` and submits it as the browser holds it, adding the validation messages
    /// to `response` as `errors`, or, once the handler succeeded, the form's state and schema as
    /// they load again as `submitted`. Returns whether it submitted.
    async fn submit_into(
        &self,
        response: &mut Value,
        context: &Context,
        key: &str,
        after: &FormState,
        input: &Map<String, Value>,
        submit: SubmitRequest<'_>,
    ) -> laravel::Result<bool> {
        let dispatch = submit.dispatch;
        let scope = submit.scope;
        let mut moves = Vec::new();
        let result =
            Box::pin(self.submit_request(context, key, after, input, submit, &mut moves)).await;
        // The footer action's after hook can still roll back the enclosing transaction.
        #[cfg(feature = "database")]
        if matches!(result, Ok(Submission::Accepted(_)))
            && let Some((_, form)) = scope
            && let Some(transaction) = db::observe_transaction()
        {
            tree::lock(&form.validation)
                .as_mut()
                .expect("validated component")
                .pending = Some((transaction, moves));
            return Ok(true);
        }
        let saved = matches!(
            result,
            Ok(Submission::Accepted(_) | Submission::AfterCommitFailed(_))
        );
        for pending in moves {
            pending.finish(saved).await;
        }
        #[cfg(feature = "database")]
        if scope.is_none()
            && self.action.is_some()
            && let Err(error) = &result
            && let Some(stop) = context.action_stop(error)
        {
            stop.write_to(response);
            return Ok(true);
        }
        match result? {
            Submission::Rejected => unreachable!("a rejected write is compared again"),
            #[cfg(feature = "database")]
            Submission::Replayed => {}
            Submission::Conflict(conflict) => {
                if conflict.get("reason").is_some() {
                    *response = json!({"result":null,"conflict":conflict});
                    return Ok(true);
                }
                response["conflict"] = conflict;
                return Ok(false);
            }
            Submission::Invalid(errors) => {
                if !errors.fields.is_empty() {
                    response["errors"] = Value::Object(errors.fields);
                }
                if !errors.form.is_empty() {
                    response["formErrors"] = json!(errors.form);
                }
                return Ok(false);
            }
            Submission::AfterCommitFailed(error) => {
                context.mark_saved(key, true);
                return Err(error);
            }
            Submission::Accepted(_) if let Some((_, form)) = scope => {
                tree::lock(&form.validation)
                    .as_mut()
                    .expect("validated component")
                    .committed = true;
                return Ok(true);
            }
            Submission::Accepted(mut result) => {
                #[cfg(feature = "database")]
                if let Some(action) = &self.action {
                    let data = mem::replace(&mut result.result, json!({}));
                    response["actionSuccess"] = if let Some(record) = result.saved_record.take() {
                        context.mark_saved(key, false);
                        let saved = context
                            .form_parent()
                            .for_instance(record.as_ref().type_id(), Some(record));
                        action.success(saved, context, None).await?
                    } else if self.protects_against_conflicts {
                        context.mark_saved(key, true);
                        let saved = context.with_state(persisted_values(data));
                        action.success(saved, context, None).await?
                    } else {
                        data
                    };
                }
                if self.persistence.is_some() {
                    context.mark_saved(key, true);
                    let values = persisted_values(result.result);
                    result = dispatch.handoff(values, Value::Null).await?;
                }
                if dispatch.applies() {
                    context.mark_saved(key, false);
                }
                result.write_to(response);
            }
        }

        self.render_submitted(response, context, key, after, dispatch.close())
            .await?;
        Ok(true)
    }

    async fn render_submitted(
        &self,
        response: &mut Value,
        context: &Context,
        key: &str,
        after: &FormState,
        close: Option<bool>,
    ) -> laravel::Result<()> {
        if let Some(close) = close {
            response["completion"] = json!({"close":close});
        }
        // A committed edit may revoke access. Never refill a draft the user is leaving.
        #[cfg(feature = "database")]
        if let Some(redirect) = &self.edit_page_redirect
            && response["actionSuccess"]["redirectUrl"].is_null()
        {
            match redirect.resolve(context).await? {
                EditDestination::Stay => {}
                EditDestination::Redirect(url) => {
                    response["actionSuccess"]["redirectUrl"] = url.into();
                }
                EditDestination::Unavailable => {
                    *response = json!({"result":null, "savedWithoutReload":true});
                    return Ok(());
                }
            }
        }
        #[cfg(feature = "database")]
        if (close == Some(true) && self.action.is_some() && self.protects_against_conflicts)
            || (self.edit_page_redirect.is_some()
                && response["actionSuccess"]["redirectUrl"].is_string())
        {
            response["submitted"] = json!({"state":{}, "schema":[]});
            if !self.schema.layout.is_local_with_overrides(&self.layout) {
                response["schemaLayout"] = Value::Null;
            }
            if !self.placement.is_local() {
                response["gridPlacement"] = Value::Null;
            }
            return Ok(());
        }
        // The saved record can change which attributes the next draft may read.
        #[cfg(feature = "database")]
        let mut refreshed;
        #[cfg(feature = "database")]
        let context = if context.form_columns.is_some() {
            refreshed = context.clone();
            self.resolve_action_columns(&mut refreshed).await?;
            &refreshed
        } else {
            context
        };
        // Mounted editors need the new baseline and selectors before another save.
        let (reloaded, tree, displayed, proof) =
            if close.is_some() && self.persistence.is_none() && !self.protects_against_conflicts {
                let tree = self.tree(context, key, after).await?;
                let displayed = Self::browser_flat(&tree, context, after).await?;
                (after.clone(), tree, displayed, None)
            } else {
                self.refill(context, key, false, None).await?
            };
        self.render_surfaces(response, &tree, context, &reloaded)
            .await?;
        response["submitted"] = json!({
            "state": displayed,
            "schema": tree.render_all(&tree.roots, context, &reloaded).await?,
        });
        self.render_layout(response, &tree, context, &reloaded)
            .await?;
        if let Some(proof) = proof {
            response["submitted"]["editBaseline"] = proof.into();
            if let Some(subscription) = self.subscription(context, key).await? {
                response["submitted"]["realtime"] = json!(subscription);
            }
        }
        Ok(())
    }

    async fn render_layout(
        &self,
        response: &mut Value,
        tree: &Tree,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<()> {
        let render_layout = !self.schema.layout.is_local_with_overrides(&self.layout);
        let render_placement = !self.placement.is_local();
        if !render_layout && !render_placement {
            return Ok(());
        }

        let root = tree.root(context);
        // Omission keeps previous settings, so explicitly clear ones that no longer apply.
        if render_layout {
            let layout = self
                .schema
                .layout
                .with_overrides(&self.layout, &root, state)
                .await?;
            response["schemaLayout"] = if layout.is_default() {
                Value::Null
            } else {
                json!(layout)
            };
        }
        if render_placement {
            let placement = self.placement.resolve(&root, state).await?;
            response["gridPlacement"] = if placement.is_default() {
                Value::Null
            } else {
                json!(placement)
            };
        }
        Ok(())
    }

    async fn render_surfaces(
        &self,
        response: &mut Value,
        tree: &Tree,
        context: &Context,
        state: &FormState,
    ) -> laravel::Result<()> {
        if !self.surfaces.is_empty() {
            response["surfaces"] = Value::Object(
                self.surfaces
                    .render(&tree.root(context).sharing(state))
                    .await?,
            );
        }
        Ok(())
    }

    /// Adds what `render` asks for to `response`: the form's `schema`, or its `nodes` by
    /// absolute key, with `held`, the values the browser holds once it sets the changes.
    async fn render_into(
        &self,
        response: &mut Value,
        render: Render,
        context: &mut Context,
        key: &str,
        held: &Map<String, Value>,
        (updated, component, loaded_schemas): (&[String], &str, &[String]),
    ) -> laravel::Result<()> {
        if matches!(render, Render::Nothing) {
            return Ok(());
        }

        let rendered = self
            .submitted_state(context, key, Input::Flat(held), false)
            .await?;
        let tree = self.tree(context, key, &rendered).await?;

        // Only current field-bearing bodies can stay open. The browser cannot opt a
        // read-only component into rendering or change visibility and access checks.
        if !loaded_schemas.is_empty() {
            let mut loaded: HashSet<_> = loaded_schemas.iter().map(String::as_str).collect();
            for (index, _, _) in tree.fields() {
                if loaded.is_empty() {
                    break;
                }
                if !tree
                    .lazy_ancestor_keys(index)
                    .any(|key| loaded.contains(key))
                    || tree.server_hidden(index, context, &rendered).await?
                {
                    continue;
                }
                for key in tree.lazy_ancestor_keys(index) {
                    if loaded.remove(key) {
                        Arc::make_mut(context.revealed_schemas.get_or_insert_with(Arc::default))
                            .insert(key.to_owned());
                    }
                }
            }
        }

        // A hook can replace the branch containing the active control before it renders.
        for path in updated {
            for (index, _) in tree.fields_at(path) {
                tree.reveal_lazy_ancestors(index, context);
            }
        }
        if component != key
            && let Some(index) = tree.index_of(component)
        {
            tree.reveal_lazy_ancestors(index, context);
        }

        if let Render::Keys(keys) = render
            && let Some(nodes) = tree.render_keys(&keys, context, &rendered).await?
        {
            response["nodes"] = Value::Object(nodes);
        } else {
            response["schema"] =
                serde_json::to_value(tree.render_all(&tree.roots, context, &rendered).await?)
                    .map_err(|error| {
                        laravel::Error::msg(format!("the form doesn't serialize to JSON: {error}"))
                    })?;
            self.render_layout(response, &tree, context, &rendered)
                .await?;
        }

        Ok(())
    }

    fn direct_component_problem(&self, tree: &Tree) -> Option<String> {
        if !self.submits_directly {
            return None;
        }
        let entry = tree.entries.iter().find(|entry| {
            entry.upload_policy().is_some()
                || entry.has_polling_configuration()
                || entry.has_lazy_loading_configuration()
                || entry
                    .field()
                    .is_some_and(|field| field.item_schema().is_some())
        })?;
        Some(format!(
            "component \"{}\" needs an ordinary form for uploads, collections, polling or lazy loading; remove submit_directly()",
            entry.key.as_deref().unwrap_or(&entry.location)
        ))
    }

    /// What's wrong with the setup of the form and its fields, each with its location, such as
    /// `field "owner": ...`. `key` is the form's absolute key. Components that only a
    /// `schema()` callback returns aren't checked, and a repeater's items show as `*`.
    pub(crate) async fn problems(
        &self,
        key: &str,
        protects_editors: bool,
    ) -> laravel::Result<Vec<String>> {
        let tree = tree::resolve(
            &self.schema,
            &levels(key),
            &[],
            Mode::Static(protects_editors),
        )
        .await?;
        let keys: Vec<&str> = tree
            .entries
            .iter()
            .filter_map(|entry| entry.key.as_deref())
            .collect();
        let fields: Vec<_> = tree.fields().collect();
        let mut problems = Vec::new();

        if let Some(problem) = self.persistence_handler_problem() {
            problems.push(problem.to_owned());
        }
        if let Some(problem) = self.direct_component_problem(&tree) {
            problems.push(problem);
        }

        for (index, field, path) in &fields {
            let entry = &tree.entries[*index];

            for problem in super::validate_field(&**field).err().unwrap_or_default() {
                problems.push(format!("field \"{path}\": {problem}"));
            }

            if field.base().derive_using.is_some() && tree.fields_at(path).nth(1).is_some() {
                problems.push(format!(
                    "field \"{path}\": a derived field needs its own state path"
                ));
            }

            for name in field
                .partially_rendered_components()
                .value()
                .into_iter()
                .flatten()
            {
                let wanted = relative(&entry.keys, &tree.root_keys, name);

                if !keys.contains(&wanted.as_str()) && !tree.may_be_dynamic(&wanted) {
                    problems.push(format!(
                        "field \"{path}\": partially_render_components_after_state_updated() names \"{name}\", which isn't a component in the form"
                    ));
                }
            }

            if field.base().has_live_expression() {
                problems.push(format!(
                    "field \"{path}\": {}",
                    super::field::LIVE_EXPRESSION_PROBLEM
                ));
            }

            if field.item_schema().is_none() && field.base().max_items_for_processing.is_some() {
                problems.push(format!(
                    "field \"{path}\": max_items_for_processing() only applies to a field with items, such as a repeater"
                ));
            }

            // A value can't be both a field's and an object holding others', except a
            // repeater's, which holds its items'.
            if field.item_schema().is_none() {
                for (_, _, inner) in &fields {
                    if inside(inner, path) {
                        problems.push(format!(
                            "field \"{path}\": the field \"{inner}\" is inside its state path, so their values would replace each other"
                        ));
                    }
                }
            }
        }

        Ok(problems)
    }
}

impl fmt::Debug for Form {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Form")
            .field("key", &self.key)
            .field("schema", &self.schema)
            .field("header", &self.header)
            .field("footer", &self.footer)
            .field("layout", &self.layout)
            .field("placement", &self.placement)
            .field("submit_action_label", &self.submit_action_label)
            .field("submit_action", &self.submit_action)
            .field("success_notification", &self.success_notification)
            .field("failure_notification", &self.failure_notification)
            .field("submits_directly", &self.submits_directly)
            .field(
                "protects_against_conflicts",
                &self.protects_against_conflicts,
            )
            .finish_non_exhaustive()
    }
}

impl From<Form> for Component {
    fn from(mut form: Form) -> Self {
        if let Some(header) = form.header.take() {
            Arc::make_mut(&mut form.schema.components).insert(0, header);
        }
        if let Some(footer) = form.footer.take() {
            Arc::make_mut(&mut form.schema.components).push(footer);
        }

        // Only the default button uses the compact label. Build a customized action once,
        // after both the label and the schema have been set.
        if !matches!(form.submit_action, DefaultAction::Default) {
            let label = mem::replace(&mut form.submit_action_label, "".into());
            if !label.value().is_some_and(String::is_empty)
                && let Some(action) = form
                    .submit_action
                    .resolve(SUBMIT, Action::new(SUBMIT).submit().label(label))
            {
                let slot = CustomComponent::new("slot", json!({"slot":"submitAction"}))
                    .key("submitAction")
                    .state_path("")
                    .schema([action]);
                Arc::make_mut(&mut form.schema.components).push(slot.into());
            }
        }

        Component(Arc::new(Inner::Form(form)))
    }
}

/// The original method target and the shared, changing draft, not a settings callback's copy.
pub(crate) struct WritingForm {
    form: Form,
    context: Context,
    key: String,
    input: Map<String, Value>,
    resolutions: Option<Value>,
    manual: Option<ManualInput>,
    write_count: usize,
    settled: Mutex<Arc<Tree>>,
    pub(crate) tree: Arc<Tree>,
    pub(crate) index: Option<usize>,
    validation: Mutex<Option<Validation>>,
    rejection: Mutex<Option<Value>>,
}

impl WritingForm {
    pub(crate) async fn item(
        &self,
        path: &str,
        data_path: &str,
        validate: bool,
    ) -> laravel::Result<Map<String, Value>> {
        let data = self.check(Only::Item(path, validate)).await?;
        let path = if data_path.is_empty() {
            path.to_owned()
        } else {
            join(path, data_path)
        };
        Ok(data
            .as_object()
            .and_then(|data| get_path(data, &path))
            .and_then(Value::as_object)
            .cloned()
            .unwrap_or_default())
    }

    pub(crate) async fn validate_schema(&self, key: &str) -> laravel::Result<()> {
        let absolute;
        let key = if key == "." || key.starts_with("./") {
            let owner = self
                .index
                .and_then(|index| self.tree.entries[index].key.as_deref())
                .ok_or_else(|| laravel::abort(404))?;
            absolute = join(owner, key.strip_prefix("./").unwrap_or_default());
            absolute.trim_end_matches('.')
        } else {
            key
        };

        self.settle(Some(key)).await?;
        self.check(Only::Schema(key, self)).await?;
        Ok(())
    }

    pub(crate) async fn save(
        &self,
        key: &str,
        arguments: Map<String, Value>,
    ) -> laravel::Result<()> {
        if self.form.submit_using.is_none()
            && (self.form.persistence.is_none() || !self.context.has_subject())
        {
            return Err(laravel::Error::msg(
                "saving a form component requires submit_using() or an existing record",
            ));
        }
        self.settle(None).await?;
        let key = join(&self.key, key);
        let request = SubmitRequest {
            dispatch: Dispatch::Page,
            arguments,
            has_baseline: self.context.edit.is_some(),
            resolutions: self.resolutions.clone(),
            scope: Some((&key, self)),
        };
        let mut response = Value::Null;
        self.form
            .submit_into(
                &mut response,
                &self.context,
                &self.key,
                self.context.state(),
                &self.input,
                request,
            )
            .await?;
        if !response.is_null() {
            *tree::lock(&self.rejection) = Some(response);
            return Err(self.context.halt());
        }
        Ok(())
    }

    async fn settle(&self, scope: Option<&str>) -> laravel::Result<()> {
        let state = self.context.state();
        let before = Arc::clone(&tree::lock(&self.settled));
        if !state.holds(&before.values) {
            if self
                .form
                .holds_too_many_items(&self.context, &self.key, &self.tree.values)
                .await?
            {
                state.restore(Arc::clone(&self.tree.values), self.write_count);
            } else {
                let draft = self
                    .form
                    .state_after_changes(
                        &self.context,
                        (&self.key, &self.input),
                        &before,
                        (&state.draft(), false),
                        self.manual.clone().as_mut(),
                        scope.map(|key| (key, self.tree.as_ref())),
                    )
                    .await?;
                let settled = self.form.tree(&self.context, &self.key, &draft).await?;
                state.restore(draft.snapshot(), state.checkpoint().1);
                *tree::lock(&self.settled) = settled;
            }
        }

        Ok(())
    }

    async fn check(&self, only: Only<'_>) -> laravel::Result<Value> {
        let submission = self
            .form
            .handle_submit(
                &self.context,
                &self.key,
                self.context.state(),
                &self.input,
                None,
                Some(only),
            )
            .await?;
        match submission {
            Submission::Accepted(data) => Ok(data.result),
            Submission::Invalid(errors) => Err(errors.into_input().into()),
            _ => unreachable!("validation does not save"),
        }
    }
}

impl fmt::Debug for WritingForm {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("WritingForm")
            .field("key", &self.key)
            .finish_non_exhaustive()
    }
}

pub(super) struct InitialValues {
    form: Form,
    context: Context,
    key: String,
    tree: Arc<Tree>,
    state: Arc<Map<String, Value>>,
    loaded: OnceLock<CachedFill>,
}

impl InitialValues {
    pub(super) async fn value(&self, index: usize, path: &str) -> laravel::Result<Value> {
        let initial = if let Some(loaded) = self.loaded.get() {
            loaded
        } else {
            // A conflict comparison can cache a dynamic schema's draft controls beside
            // the stored attributes. Only a fresh server fill can establish their origin.
            let loaded = if self.context.edit.is_some()
                && self.form.persistence.is_some()
                && self.tree.entries.iter().any(|entry| entry.dynamic)
            {
                CachedFill::from(&self.form.initial_state(&self.context, &self.key).await?)
            } else {
                self.form.cached_fill(&self.context, &self.key).await?
            };
            self.loaded.get_or_init(|| loaded)
        };
        if let Some(loaded) = values::initial_path(&self.tree, &initial.values, &self.state, path)?
            && let Some(value) = get_path(&initial.values, &loaded)
        {
            return Ok(if initial.is_dynamic(&loaded) {
                Value::Null
            } else {
                value.clone()
            });
        }

        // A dynamic schema can choose even a literal default from browser input.
        let entry = &self.tree.entries[index];
        let field = entry.field().expect("validated field");
        let base = field.base();
        if !(entry.from_dynamic_schema
            || self.context.is_mounted() && self.context.from_dynamic_schema)
            && base.fill_using.is_none()
            && base.default.as_deref().and_then(Prop::value).is_some()
        {
            return field
                .default(
                    &self.tree.at(&self.context, index),
                    &FormState::new(Arc::clone(&initial.values)),
                )
                .await;
        }
        Ok(Value::Null)
    }
}

impl fmt::Debug for InitialValues {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("InitialValues")
            .finish_non_exhaustive()
    }
}

#[derive(Default)]
struct Validation {
    paths: Vec<String>,
    saved: Vec<String>,
    committed: bool,
    rollback: Option<Box<dyn FnOnce() + Send>>,
    #[cfg(feature = "database")]
    pending: Option<(TransactionObserver, Vec<UploadMove>)>,
    failure: Option<(laravel::Error, Map<String, Value>)>,
    draft: Option<(Arc<Map<String, Value>>, usize)>,
}

enum Only<'a> {
    Item(&'a str, bool),
    Schema(&'a str, &'a WritingForm),
}

struct SubmitRequest<'a> {
    dispatch: Dispatch<'a>,
    arguments: Map<String, Value>,
    has_baseline: bool,
    resolutions: Option<Value>,
    scope: Option<(&'a str, &'a WritingForm)>,
}

enum Submit<'a> {
    Direct,
    Method {
        dispatch: Dispatch<'a>,
        arguments: Map<String, Value>,
        moves: &'a mut Vec<UploadMove>,
        scope: Option<(&'a str, &'a WritingForm)>,
    },
}

impl<'a> Submit<'a> {
    fn scope(&self) -> Option<(&'a str, &'a WritingForm)> {
        match self {
            Self::Direct => None,
            Self::Method { scope, .. } => *scope,
        }
    }
}

enum Submission {
    Conflict(Value),
    Rejected,
    #[cfg(feature = "database")]
    Replayed,
    Invalid(SubmissionErrors),
    AfterCommitFailed(laravel::Error),
    Accepted(MethodResponse),
}

fn persisted_values(result: Value) -> Map<String, Value> {
    let Value::Object(values) = result else {
        unreachable!("persistence submits a map")
    };
    values
}

#[derive(Default)]
struct SubmissionErrors {
    fields: Map<String, Value>,
    form: Vec<String>,
}

impl SubmissionErrors {
    fn into_input(self) -> InvalidInput {
        let mut invalid = InvalidInput::new();
        for (path, message) in self.fields {
            if let Value::Array(messages) = message {
                for message in messages.iter().filter_map(Value::as_str) {
                    invalid.add(&path, message);
                }
            } else if let Value::String(message) = message {
                invalid.add(path, message);
            }
        }
        invalid
    }

    fn from_input(input: &InvalidInput, lists: &HashMap<&str, SubmittedList<'_>>) -> Self {
        let mut errors = Self::default();
        for (path, messages) in input.errors() {
            if let Some(message) = messages.first() {
                if let Some(path) = handler_path(path, lists) {
                    errors
                        .fields
                        .entry(path)
                        .or_insert_with(|| Value::String(message.clone()));
                } else {
                    errors.form.push(message.clone());
                }
            }
        }
        errors
    }
}

fn editable_input(error: &laravel::Error) -> Option<&InvalidInput> {
    error
        .downcast_ref::<InvalidInput>()
        .filter(|input| error.status() == 422 && !input.is_empty())
}

#[derive(Default)]
struct SubmittedList<'a> {
    keys: Vec<String>,
    simple: Option<&'a str>,
    /// The paths of an object's values inside the field, by key, or `None` for a list.
    named: Option<HashMap<String, String>>,
}

/// Only handler errors use submitted positions. Each enclosing list must be translated
/// before looking up the next one, whose path contains its parents' browser keys.
fn handler_path(path: &str, lists: &HashMap<&str, SubmittedList<'_>>) -> Option<String> {
    let mut browser = String::new();
    let mut rest = Some(path);
    while let Some(remaining) = rest {
        let (part, after) = match remaining.split_once('.') {
            Some((part, after)) => (part, Some(after)),
            None => (remaining, None),
        };
        rest = after;
        if let Some(list) = lists.get(browser.as_str()) {
            if let Some(named) = &list.named {
                // The rest of the path is one key, which can contain dots.
                return Some(join(&browser, named.get(remaining)?));
            }
            let position = part.parse::<usize>().ok()?;
            if part != position.to_string() {
                return None;
            }
            browser = join(&browser, list.keys.get(position)?);
            if let Some(name) = list.simple {
                browser = join(&browser, name);
            }
        } else {
            browser = join(&browser, part);
        }
    }
    Some(browser)
}

#[derive(Clone)]
struct ManualInput {
    values: Map<String, Value>,
    pending: Vec<String>,
    written: HashSet<String>,
}

/// A writing method that a request calls: the absolute key of its component, the method and the
/// arguments the browser sent.
struct Write<'a> {
    input: &'a Map<String, Value>,
    component: String,
    table: Option<Map<String, Value>>,
    name: String,
    mode: MethodMode,
    validate_parent: bool,
    settle_pending: bool,
    identities: Option<Map<String, Value>>,
    arguments: Map<String, Value>,
    resolutions: Option<Value>,
}

struct Changes {
    response: Value,
    render: Render,
    written: FormState,
    convert_all: bool,
    saved: Vec<String>,
}

/// What a request renders again of a form. Everything in the request that changes the form
/// asks for the whole form, or only some keys, and the requests combine: one that asks for the
/// whole form wins, and otherwise the keys add up.
enum Render {
    Nothing,
    Keys(Vec<String>),
    Form,
}

impl Render {
    /// What renders again once the fields at the state paths `updated` changed, for the state
    /// in `context` after the request's hooks: each asks for its form, or only some keys.
    async fn after(
        tree: &Tree,
        updated: &[String],
        context: &Context,
        form_hooked: bool,
    ) -> laravel::Result<Self> {
        let mut render = Self::Nothing;

        for path in updated {
            for (index, field) in tree.fields_at(path) {
                let entry = &tree.entries[index];
                let here = tree.at(context, index);
                let keys = field.partially_rendered_components().resolve(&here).await?;
                let itself = field
                    .base()
                    .partially_render_after_state_updated
                    .resolve(&here)
                    .await?;
                // A deferred hook can replace the collection's rows outside the requested keys.
                if field.item_schema().is_some() && (form_hooked || tree.has_hooks(index)) {
                    render = Self::Form;
                    continue;
                }
                render = render.and(field.partially_rendered_keys(keys, itself).map(|names| {
                    names
                        .iter()
                        .map(|name| relative(&entry.keys, &tree.root_keys, name))
                        .collect()
                }));
            }
        }

        Ok(render)
    }

    /// This render combined with a request for `keys`, or the whole form for `None`.
    fn and(self, keys: Option<Vec<String>>) -> Self {
        match (self, keys) {
            (Render::Form, _) | (_, None) => Render::Form,
            (Render::Nothing, Some(keys)) => Render::Keys(keys),
            (Render::Keys(mut all), Some(keys)) => {
                for key in keys {
                    if !all.contains(&key) {
                        all.push(key);
                    }
                }
                Render::Keys(all)
            }
        }
    }
}

/// An owner can reject a handoff even though the mounted form's own validation passed.
fn reject_handoff(context: &Context, result: &mut Value) -> laravel::Result<()> {
    if context.saved.get().is_some_and(|saved| saved.local) {
        return Err(laravel::Error::msg(
            "the handoff exceeds the form item limit",
        ));
    }
    if let Some(response) = result.as_object_mut() {
        if let Some(submitted) = response.remove("submitted") {
            response.insert("schema".to_owned(), submitted["schema"].clone());
        }
        response.remove("completion");
        response.remove("replacement");
        response.insert("result".to_owned(), Value::Null);
        response.insert(
            "formErrors".to_owned(),
            json!([crate::localization::get(
                "filament-forms::validation.form.item_limit_exceeded"
            )]),
        );
    }
    Ok(())
}

/// The `403` for a writing method, or a form's change or submission, that a disabled component
/// can't take.
pub(crate) fn disabled_component() -> laravel::Error {
    laravel::abort_with(
        403,
        crate::localization::get("filament-schemas::errors.disabled"),
    )
}

/// The levels of a form's absolute key `key`, which the keys inside it start from: one level,
/// or none for a form without a key.
fn levels(key: &str) -> Vec<String> {
    if key.is_empty() {
        Vec::new()
    } else {
        vec![key.to_owned()]
    }
}

/// Whether the field at `index`, hidden or disabled as `resolved` says, is submitted anyway: for
/// each, whether it or a field around it, such as a repeater, opts in.
pub(crate) async fn submitted_anyway(
    tree: &Tree,
    index: usize,
    resolved: &ResolvedField,
    context: &Context,
    state: &FormState,
) -> laravel::Result<bool> {
    let (mut hidden, mut disabled) = (!resolved.hidden, !resolved.disabled);

    for at in iter::once(index).chain(tree.ancestors(index)) {
        let entry = &tree.entries[at];
        let Some(field) = entry.field() else {
            continue;
        };
        let here = tree.at(context, at);
        hidden = hidden
            || field
                .base()
                .submitted_when_hidden
                .resolve_in(&here, state)
                .await?;
        disabled = disabled
            || field
                .base()
                .submitted_when_disabled
                .resolve_in(&here, state)
                .await?;

        if hidden && disabled {
            return Ok(true);
        }
    }

    Ok(false)
}

/// The values that rules read for the fields with items whose callbacks read another shape,
/// such as a key-value field's object of keys to values, by their state paths. Sorted, so a
/// field's value goes in before the fields inside it.
fn rule_values(tree: &Tree, checked: &Map<String, Value>) -> BTreeMap<String, Value> {
    tree.fields()
        .filter(|(_, field, _)| field.item_schema().is_some())
        .filter_map(|(_, field, path)| {
            let value = get_path(checked, path)?;
            let shaped = field.callback_state(value.clone());
            (shaped != *value).then(|| (path.to_owned(), shaped))
        })
        .collect()
}

/// Adds the messages of the rules that failed in `container` to `invalid` by state path: the
/// first of each field's, or all of them for a field in `listed`. An item's messages show on its
/// field in `lists`, after the field's own, without repeating one.
fn add_rule_errors<'a>(
    invalid: &mut Map<String, Value>,
    container: &str,
    errors: impl IntoIterator<Item = (&'a String, &'a Vec<String>)>,
    listed: &HashSet<String>,
    lists: &HashSet<String>,
) {
    for (name, messages) in errors {
        let path = join(container, name);
        let (path, is_item) = match path.rsplit_once('.') {
            Some((list, index))
                if !index.is_empty()
                    && index.bytes().all(|byte| byte.is_ascii_digit())
                    && lists.contains(list) =>
            {
                (list.to_owned(), true)
            }
            _ => (path, false),
        };
        let message = if listed.contains(&path) {
            Value::from(messages.clone())
        } else if let Some(message) = messages.first() {
            Value::String(message.clone())
        } else {
            continue;
        };

        match invalid.entry(path) {
            map::Entry::Vacant(entry) => {
                entry.insert(message);
            }
            map::Entry::Occupied(mut entry) => {
                if is_item
                    && let (Value::Array(earlier), Value::Array(later)) = (entry.get_mut(), message)
                {
                    for message in later {
                        if !earlier.contains(&message) {
                            earlier.push(message);
                        }
                    }
                }
            }
        }
    }
}

/// Puts the [`rule_values`] of the fields inside `container` into its rules' input, so rules read
/// them as [`Context::get`] does.
fn apply_rule_values(
    input: &mut Map<String, Value>,
    values: &BTreeMap<String, Value>,
    container: &str,
) {
    for (path, value) in values {
        let name = if container.is_empty() {
            Some(path.as_str())
        } else {
            path.strip_prefix(container)
                .and_then(|name| name.strip_prefix('.'))
        };
        if let Some(name) = name {
            set_path(input, name, value.clone());
        }
    }
}
