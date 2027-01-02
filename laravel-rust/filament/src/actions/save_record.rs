use std::collections::BTreeSet;
use std::fmt;
use std::future::Future;
use std::marker::PhantomData;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::model::Model;
use laravel::rate_limit::{self, Limit};
use laravel::validation::InvalidInput;
use serde::Serialize;
use serde_json::{Map, Value, json};

use super::action::Feedback;
use super::receipts::{Attempt, Claim, Pending, settle, uncertain};
use super::{Action, ActionFailed};
use crate::context::ActionStop;
use crate::forms::{BoxFuture, CallbackFuture, FieldName, Form, FormState, get_path};
use crate::notifications::{Notification, Status};
use crate::props::{Prop, non_empty};
use crate::tree::Tree;
use crate::{Color, Context, Schema};

pub(super) type Data = Map<String, Value>;
type Hook = Arc<dyn Fn(Context) -> CallbackFuture<()> + Send + Sync>;
type Transform = Arc<dyn Fn(Context, Data) -> CallbackFuture<Data> + Send + Sync>;
type ClaimSubmission =
    Arc<dyn for<'a> Fn(&'a Context, &'a str, Value) -> BoxFuture<'a, Claim> + Send + Sync>;

type Columns = Arc<dyn Fn(Context) -> CallbackFuture<BTreeSet<&'static str>> + Send + Sync>;

/// Field paths or a callback that returns the next draft's retained values.
pub struct PreservedData<Kind>(pub(super) Preserve, PhantomData<fn() -> Kind>);

impl<Kind> fmt::Debug for PreservedData<Kind> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("PreservedData")
            .finish_non_exhaustive()
    }
}

impl<I, T> From<I> for PreservedData<(T,)>
where
    I: IntoIterator<Item = T>,
    T: Into<FieldName>,
{
    fn from(paths: I) -> Self {
        Self(
            Preserve::Paths(paths.into_iter().map(|path| path.into().name).collect()),
            PhantomData,
        )
    }
}

impl<F, Fut> From<F> for PreservedData<(F, Fut)>
where
    F: Fn(Context, Data) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Data>> + Send + 'static,
{
    fn from(callback: F) -> Self {
        Self(
            Preserve::Using(Arc::new(move |context, data| {
                Box::pin(callback(context, data))
            })),
            PhantomData,
        )
    }
}

#[derive(Clone)]
pub(super) enum Preserve {
    Paths(Vec<String>),
    Using(Transform),
}

#[derive(Clone)]
pub(crate) struct ActionForm {
    claim: Option<ClaimSubmission>,
    pub(crate) uses_fresh_defaults: bool,
    pub(crate) parent: Option<Arc<dyn Fn(Context) -> CallbackFuture<Context> + Send + Sync>>,
    pub(crate) columns: Option<Columns>,
    pub(super) mutate_record: Option<Transform>,
    pub(crate) failure: &'static str,
    pub(crate) before_fill: Option<Hook>,
    pub(crate) after_fill: Option<Hook>,
    pub(crate) before_validate: Option<Hook>,
    pub(crate) after_validate: Option<Hook>,
    pub(super) limit: Option<(Prop<String>, Limit)>,
    pub(super) another: Prop<bool>,
    pub(super) preserve: Preserve,
    pub(super) notification: Option<Feedback>,
    pub(super) redirect: Option<Prop<String>>,
}

impl fmt::Debug for ActionForm {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("ActionForm").finish_non_exhaustive()
    }
}

impl ActionForm {
    pub(super) fn new(title: &'static str, failure: &'static str, another: bool) -> Self {
        Self {
            claim: None,
            uses_fresh_defaults: false,
            parent: None,
            columns: None,
            mutate_record: None,
            failure,
            before_fill: None,
            after_fill: None,
            before_validate: None,
            after_validate: None,
            limit: None,
            another: another.into(),
            preserve: Preserve::Paths(Vec::new()),
            notification: Some(Feedback::Title(Prop::translated(title))),
            redirect: None,
        }
    }

    pub(super) fn on_create_page(
        mut form: Form,
        another: Option<Action>,
        index: Prop<String>,
    ) -> Form {
        Arc::make_mut(form.action.as_mut().expect("bound create form")).uses_fresh_defaults = true;
        let cancel = Self::cancel(
            index,
            "filament-panels::resources/pages/create-record.form.actions.cancel.label",
        );
        let form = form.submit_action_label(Prop::translated(
            "filament-panels::resources/pages/create-record.form.actions.create.label",
        ));
        Self::inline(form, another, Some(cancel))
    }

    pub(super) fn cancel(index: Prop<String>, label: &'static str) -> Action {
        Action::new("cancel")
            .label(Prop::translated(label))
            .color(Color::Gray)
            .url(index.clone())
            .visible(move |context: Context| {
                let index = index.clone();
                async move { Ok(!index.resolve(&context).await?.is_empty()) }
            })
    }

    pub(super) fn inline(mut form: Form, another: Option<Action>, cancel: Option<Action>) -> Form {
        let actions = another.into_iter().chain(cancel).collect::<Vec<_>>();
        if !actions.is_empty() {
            form = form.footer(Schema::start(actions));
        }
        form
    }

    /// Claims a retryable create action's receipt before the form saves.
    pub(super) fn claim_create<M: Model + Serialize, A: Authenticatable>(
        form: &mut Form,
        identity: Arc<()>,
        definition: Arc<Action>,
    ) {
        let action = Arc::make_mut(form.action.as_mut().expect("bound create form"));
        action.claim = Some(Arc::new(move |context, id, data| {
            let identity = Arc::clone(&identity);
            let definition = Arc::clone(&definition);
            Box::pin(async move {
                // tenantquery:allow create: Claim the scoped action receipt before saving the form.
                Attempt::<A, M>::create(context, &identity, &definition, id, Some(data)).await
            })
        }));
    }

    pub(crate) fn requires_request_id(&self) -> bool {
        self.claim.is_some()
    }

    pub(crate) async fn claim(
        &self,
        context: &Context,
        arguments: &Data,
        input: &Data,
    ) -> laravel::Result<Option<Arc<Pending>>> {
        if arguments.contains_key("approvalId") {
            return Err(laravel::abort(409));
        }
        let id = arguments
            .get("requestId")
            .and_then(Value::as_str)
            .or_abort(422)?;
        let data = json!({"state": input, "arguments": arguments});
        match self.claim.as_ref().expect("create page")(context, id, data).await? {
            Claim::New(pending) => Ok(Some(pending)),
            Claim::Replay(receipt) => {
                receipt.replay()?;
                Ok(None)
            }
        }
    }

    pub(crate) async fn save(
        &self,
        context: &Context,
        pending: Option<Arc<Pending>>,
        save: impl Future<Output = laravel::Result<Option<laravel::Error>>>,
    ) -> laravel::Result<Option<laravel::Error>> {
        let write = async {
            if let Some(hook) = &self.after_validate {
                hook(context.clone()).await?;
            }
            save.await
        };
        let Some(pending) = pending else {
            return write.await;
        };
        let result = Pending::run(Some(&pending), write).await;
        let outcome = match &result {
            Ok(_) => "success",
            Err(error) if error.is::<InvalidInput>() || error.is::<ActionFailed>() => "failure",
            Err(error) => match error.downcast_ref::<ActionStop>() {
                Some(stop) => stop.feedback().0,
                None => return result.map_err(uncertain),
            },
        };
        let settled = settle(pending.id(), "unknown", outcome, &Data::new(), None).await;
        let after_commit = result?;
        match settled {
            Ok(true) => Ok(after_commit),
            Ok(false) => Ok(Some(laravel::Error::msg(
                "the create receipt could not be settled",
            ))),
            Err(error) => Ok(Some(error)),
        }
    }

    pub(crate) async fn authorize_submit(&self, context: &Context) -> laravel::Result<()> {
        if context.arguments().get("another") == Some(&Value::Bool(true))
            && !self.another.resolve(context).await?
        {
            return Err(laravel::abort(403));
        }
        if let Some((key, limit)) = &self.limit {
            rate_limit::attempt(&key.resolve(context).await?, *limit).await??;
        }
        Ok(())
    }

    pub(crate) async fn success(
        &self,
        context: Context,
        source: &Context,
        draft: Option<(&Tree, &FormState)>,
    ) -> laravel::Result<Value> {
        let mut success = Data::new();
        let notification = match &self.notification {
            Some(Feedback::Title(title)) => non_empty(title.resolve(&context).await?)
                .map(|title| Notification::new().title(title)),
            Some(Feedback::Message(notification)) => Some(notification.resolve(&context).await?),
            None => None,
        };
        if let Some((tree, state)) = draft
            && context.arguments().get("another") == Some(&Value::Bool(true))
        {
            // A listed field keeps its submitted value, and a listed repeater keeps its rows.
            let (values, listed) = match &self.preserve {
                Preserve::Paths(paths) if paths.is_empty() => (None, None),
                Preserve::Paths(paths) => (Some((*state.snapshot()).clone()), Some(paths)),
                Preserve::Using(preserve) => (
                    Some(preserve(context.clone(), (*state.snapshot()).clone()).await?),
                    None,
                ),
            };
            if let Some(values) = values {
                let mut retained = Data::new();
                let source = source.sharing(state);
                for (index, field, path) in tree.fields() {
                    if listed.is_some_and(|roots| {
                        !roots.iter().any(|root| {
                            path == root
                                || path
                                    .strip_prefix(root.as_str())
                                    .is_some_and(|rest| rest.starts_with('.'))
                        })
                    }) {
                        continue;
                    }
                    if let Some(value) = get_path(&values, path)
                        && !tree.hidden_disabled(index, &source, state).await?.0
                        && field.can_preserve_value(&tree.at(&source, index)).await?
                    {
                        retained.insert(path.to_owned(), field.flat(value.clone()));
                    }
                }
                success.insert("preserve".to_owned(), Value::Object(retained));
            }
        } else if let Some(url) = &self.redirect
            && let Some(url) = non_empty(url.resolve(&context).await?)
        {
            success.insert("redirectUrl".to_owned(), url.into());
        }
        if let Some(notification) = notification {
            notification
                .or_status(Status::Success)
                .send_in(source.request(), &context)
                .await?;
        }
        Ok(Value::Object(success))
    }
}

macro_rules! hook {
    ($name:ident, $field:ident, $doc:literal) => {
        #[doc = $doc]
        #[must_use]
        pub fn $name<F, Fut>(mut self, callback: F) -> Self
        where
            F: Fn(Context) -> Fut + Send + Sync + 'static,
            Fut: Future<Output = laravel::Result<()>> + Send + 'static,
        {
            Arc::make_mut(&mut self.action);
            self.form.$field = Some(Arc::new(move |context| Box::pin(callback(context))));
            self
        }
    };
}

// Every setter keeps the registered definition immutable: changing a clone
// creates a new definition, including when only its form changes.
macro_rules! save_action_methods {
    ($data:ident) => {
        /// Navigates to this URL instead of opening a form.
        #[must_use]
        pub fn url(mut self, url: impl Into<Prop<String>>) -> Self {
            Arc::make_mut(&mut self.action).destination = Some(url.into());
            self
        }

        /// Changes the registered action name.
        #[must_use]
        pub fn key(mut self, key: impl Into<String>) -> Self {
            self.action = Arc::new((*self.action).clone().key(key));
            self
        }

        /// Configures the dialog or slide-over.
        #[must_use]
        pub fn modal(mut self, modal: impl ModalConfiguration) -> Self {
            self.action = Arc::new((*self.action).clone().modal(modal));
            self
        }

        /// Replaces the resource schema with a wizard for the dialog and full page.
        #[must_use]
        pub fn steps<Kind>(mut self, steps: impl Into<WizardSteps<Kind>>) -> Self {
            self.action = Arc::new((*self.action).clone().steps(steps));
            self
        }

        /// Starts the wizard at this one-based position among visible steps.
        #[must_use]
        pub fn start_on_step(mut self, step: impl Into<Prop<usize>>) -> Self {
            self.action = Arc::new((*self.action).clone().start_on_step(step));
            self
        }

        /// Allows free navigation without skipping final validation.
        #[must_use]
        pub fn skippable_steps(mut self, condition: impl Into<Prop<bool>>) -> Self {
            self.action = Arc::new((*self.action).clone().skippable_steps(condition));
            self
        }

        /// Customizes the wizard after applying the action's settings.
        #[must_use]
        pub fn modify_wizard_using(
            mut self,
            modify: impl Fn(Wizard) -> Wizard + Send + Sync + 'static,
        ) -> Self {
            self.action = Arc::new((*self.action).clone().modify_wizard_using(modify));
            self
        }

        /// Removes the wizard customization without changing its steps or other settings.
        #[must_use]
        pub fn without_modify_wizard_using(mut self) -> Self {
            self.action = Arc::new((*self.action).clone().without_modify_wizard_using());
            self
        }

        /// Supplies the initial data before field defaults are applied.
        #[must_use]
        pub fn fill_form<Kind>(mut self, fill: impl Into<FormFill<Kind>>) -> Self {
            self.action = Arc::new((*self.action).clone().fill_form(fill));
            self
        }

        /// Removes the initial form fill without changing the action schema.
        #[must_use]
        pub fn without_fill_form(mut self) -> Self {
            self.action = Arc::new((*self.action).clone().without_fill_form());
            self
        }

        hook!(
            before_form_filled,
            before_fill,
            "Runs before filling the form."
        );
        hook!(
            after_form_filled,
            after_fill,
            "Runs after filling the form."
        );
        hook!(
            before_form_validated,
            before_validate,
            "Runs before validating the draft."
        );
        hook!(
            after_form_validated,
            after_validate,
            "Runs once validation succeeds."
        );

        /// Replaces the attributes that may be written to the link to the owner of a many-to-many
        /// relationship. Their rules, options and access decisions on the owner apply even with a
        /// custom schema or write.
        #[must_use]
        pub fn allow_pivot_attributes(
            mut self,
            attributes: impl IntoIterator<Item = impl crate::Attributes>,
        ) -> Self {
            Arc::make_mut(&mut self.action);
            self.mapping.pivot = super::PivotAttributes::new(attributes);
            self
        }

        save_action_methods!(@form);
    };

    (@shared $data:ident) => {
        save_action_methods!(@settings);
        save_action_methods!(@hooks $data);
        save_action_methods!(@after pub after);
    };

    (@hooks $data:ident) => {
        /// Changes submitted data before the write.
        #[must_use]
        pub fn mutate_data_using<F, Fut>(mut self, mutate: F) -> Self
        where
            F: Fn(Context, $data<M>) -> Fut + Send + Sync + 'static,
            Fut: Future<Output = laravel::Result<$data<M>>> + Send + 'static,
        {
            Arc::make_mut(&mut self.action);
            M::hooks(&mut self.mapping).mutate_action = Some(Arc::new(move |context, data| {
                Box::pin(mutate(context, data))
            }));
            self
        }

        /// Restores the validated data without a custom mutation.
        #[must_use]
        pub fn without_mutate_data_using(mut self) -> Self {
            Arc::make_mut(&mut self.action);
            M::hooks(&mut self.mapping).mutate_action = None;
            self
        }

        /// Runs after data mutation, before the write.
        #[must_use]
        pub fn before<F, Fut>(mut self, callback: F) -> Self
        where
            F: Fn(Context) -> Fut + Send + Sync + 'static,
            Fut: Future<Output = laravel::Result<()>> + Send + 'static,
        {
            Arc::make_mut(&mut self.action);
            M::hooks(&mut self.mapping).before_write = Some(Arc::new(move |context| Box::pin(callback(context))));
            self
        }
    };

    (@after $vis:vis $name:ident) => {
        /// Runs with the saved record. Model writes can still roll back; source writes cannot.
        #[must_use]
        $vis fn $name<F, Fut>(mut self, callback: F) -> Self
        where
            F: Fn(Context, M) -> Fut + Send + Sync + 'static,
            Fut: Future<Output = laravel::Result<()>> + Send + 'static,
        {
            Arc::make_mut(&mut self.action);
            M::hooks(&mut self.mapping).after_write = Some(Arc::new(move |mut context: Context, model, api| {
                let state = Arc::clone(context.action.get_or_insert_with(Arc::default));
                let after = callback(context, model);
                Box::pin(async move {
                    after.await?;
                    // Like an error, reported feedback rolls back the write.
                    if let Some(stop) = lock(&state).feedback.take() {
                        // Rolling back can't confirm external effects for the API receipt.
                        if api && stop.is_terminal() {
                            return Err(stop.into());
                        }
                        return Err(ActionStop::Failure(stop.feedback().1.into_owned()).into());
                    }
                    Ok(())
                })
            }));
            self
        }
    };

    (@settings) => {
        /// Restricts this action in addition to the host's checks.
        #[must_use]
        pub fn authorize(mut self, authorized: impl Into<Prop<bool>>) -> Self {
            self.action = Arc::new((*self.action).clone().authorize(authorized));
            self
        }

        /// Replaces the inferred trigger label.
        #[must_use]
        pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
            Arc::make_mut(&mut self.action);
            self.label = Some(label.into());
            self
        }

        /// Sends this popup on success.
        #[must_use]
        pub fn success_notification(mut self, notification: impl Into<Prop<Notification>>) -> Self {
            Arc::make_mut(&mut self.action);
            self.form.notification = Some(Feedback::Message(notification.into()));
            self
        }

        /// Sets the success notification title.
        #[must_use]
        pub fn success_notification_title(mut self, title: impl Into<Prop<String>>) -> Self {
            Arc::make_mut(&mut self.action);
            self.form.notification = Some(Feedback::Title(title.into()));
            self
        }

        /// Suppresses the success notification.
        #[must_use]
        pub fn without_success_notification_title(mut self) -> Self {
            Arc::make_mut(&mut self.action);
            self.form.notification = None;
            self
        }

        /// Redirects after a successful non-repeating submission.
        #[must_use]
        pub fn success_redirect_url(mut self, url: impl Into<Prop<String>>) -> Self {
            Arc::make_mut(&mut self.action);
            self.form.redirect = Some(url.into());
            self
        }

        /// Stays on the current page after saving.
        #[must_use]
        pub fn without_success_redirect_url(mut self) -> Self {
            Arc::make_mut(&mut self.action);
            self.form.redirect = Some("".into());
            self
        }
    };

    (@form) => {
        fn form<A: ActionAccess>(
            &self,
            key: &str,
            resource: Option<&Resource<M, A>>,
            mut mapping: crate::persistence::ModelPersistence<M>,
        ) -> Form {
            let mut action = self.form.clone();
            let pivot_attributes = mapping.pivot.clone();
            if self.action.parent_relationship.is_some()
                || resource.and_then(Resource::action_parent).is_some()
            {
                let resolve = Prebuilt::form_resolver(&self.action, resource);
                let child = resolve.clone();
                let definition = Arc::clone(&self.action);
                let key = self.parent_key.clone();
                let source = Arc::clone(&definition);
                let binding = key.clone();
                action.parent = Some(Arc::new(move |context| {
                    let child = child(&context);
                    let source = Arc::clone(&source);
                    let binding = binding.clone();
                    let pivot_attributes = pivot_attributes.clone();
                    Box::pin(async move {
                        let child = child?;
                        let user = A::caller(&context).await?.or_abort(401)?;
                        let records = super::ActionRecords {
                            resource: child.as_deref(),
                            access: &user,
                            context: &context,
                        };
                        let parent = records.parent(&source, binding.as_deref())?.or_abort(404)?;
                        let owner = (parent.resolve)(&user, false).await?.owner;
                        Ok(context.for_pivot_owner(owner, pivot_attributes))
                    })
                }));
                mapping.parent = Some(Arc::new(move |context, record, operation| {
                    let owner = resolve(&context);
                    let definition = Arc::clone(&definition);
                    let key = key.clone();
                    Box::pin(async move {
                        let owner = owner?;
                        let user = A::caller(&context).await?.or_abort(401)?;
                        let records = super::ActionRecords {
                            resource: owner.as_deref(),
                            access: &user,
                            context: &context,
                        };
                        records
                            .parent(&definition, key.as_deref())?
                            .or_abort(404)?
                            .lock_for_save(&records, record, operation)
                            .await
                    })
                }));
            }
            let schema = match self.action.action_schema() {
                Some(schema) => schema
                    .value()
                    .expect("a save form has a fixed root schema")
                    .clone(),
                None => resource.map(Resource::get_form).unwrap_or_default(),
            };
            let mut form = Form::new(key)
                .schema(schema)
                .without_success_notification()
                .persistence(mapping);
            form.action = Some(Arc::new(action));
            form
        }
    };
}

macro_rules! save_schema {
    () => {
        /// Overrides the resource's schema for this action.
        #[must_use]
        pub fn schema(mut self, schema: impl Into<Schema>) -> Self {
            self.action = Arc::new(
                (*self.action)
                    .clone()
                    .form_schema(Prop::fixed(schema.into())),
            );
            self
        }

        /// Restores the resource's form schema.
        #[must_use]
        pub fn without_schema(mut self) -> Self {
            self.action = Arc::new((*self.action).clone().without_schema());
            self
        }
    };
}

pub(super) use {hook, save_action_methods, save_schema};
