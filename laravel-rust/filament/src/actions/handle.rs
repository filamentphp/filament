#[cfg(feature = "database")]
use std::any::type_name;
use std::collections::BTreeMap;
use std::marker::PhantomData;
use std::sync::Arc;

use laravel::OrAbort;
#[cfg(feature = "database")]
use laravel::auth::Access;
use laravel::auth::Authenticatable;
#[cfg(feature = "database")]
use laravel::model::{Model, ModelNotFound};
#[cfg(feature = "database")]
use serde::Serialize;
use serde::de::{DeserializeOwned, IgnoredAny};
#[cfg(feature = "database")]
use serde_json::{Map, Value};

use super::Action;
#[cfg(feature = "database")]
use super::ActionReceipts;
#[cfg(feature = "database")]
use super::action::HandlerKind;
#[cfg(feature = "database")]
use super::approval::{
    ApprovalBinding, ApprovalConflict, Guarded, Owner, Snapshot, approved, ensure_approved,
    page_outcome, run_approved,
};
#[cfg(feature = "database")]
use super::parent_relationship::VerifiedParent;
#[cfg(feature = "database")]
use super::receipts::{BoundReceipts, Guard, Pending, Target};
#[cfg(feature = "database")]
use super::resource_action::ActionAccess;
use crate::Panel;
#[cfg(feature = "database")]
use crate::props::Prop;
#[cfg(feature = "database")]
use crate::resources::{ActionRecord, Resource};
use crate::schemas::Method;
#[cfg(feature = "database")]
use crate::subject::Instance;
#[cfg(feature = "database")]
use crate::{Context, actions::StaleRecord, context::ActionStop, forms::BoxFuture, tree::lock};

/// The handler's signature determines where its action can be registered.
pub trait Handler<S> {}

impl<F, A, R> Handler<((A,), (), R)> for F where F: AsyncFn(&A) -> laravel::Result<R> {}

impl<F, A, I, R> Handler<((A,), (I,), R)> for F where F: AsyncFn(&A, I) -> laravel::Result<R> {}

#[cfg(feature = "database")]
impl<F, A, M: Model, I, R> Handler<((A, M), (I,), R)> for F where
    F: AsyncFn(&A, M, I) -> laravel::Result<R>
{
}

#[doc(hidden)]
pub trait Signature {
    type User;
    type Record;
    type Output;
}

impl<A, Input, R> Signature for ((A,), Input, R) {
    type User = A;
    type Record = ();
    type Output = R;
}

impl<A, M, Input, R> Signature for ((A, M), Input, R) {
    type User = A;
    type Record = M;
    type Output = R;
}

/// The typed entry point returned by [`Action::handler`].
#[derive(Debug)]
pub struct ActionHandle<F, S: Signature> {
    pub(crate) action: Arc<Action>,
    pub(crate) handler: Arc<F>,
    signature: PhantomData<fn() -> S>,
}

impl<F, S: Signature> ActionHandle<F, S> {
    pub(super) fn new(action: Action, handler: F) -> Self {
        #[cfg(feature = "database")]
        let action = action.with_handler_kind(HandlerKind::Function(type_name::<F>()));
        Self::from_parts(Arc::new(action), Arc::new(handler))
    }

    pub(super) fn from_parts(action: Arc<Action>, handler: Arc<F>) -> Self {
        Self {
            action,
            handler,
            signature: PhantomData,
        }
    }
}

impl<F, A: 'static, R: 'static> ActionHandle<F, ((A,), (), R)>
where
    F: AsyncFn(&A) -> laravel::Result<R>,
{
    /// Runs the registered handler without invoking UI hooks.
    ///
    /// # Errors
    /// Returns registration and handler errors.
    pub async fn run<Owner>(&self, owner: &Owner, access: &A) -> laravel::Result<R>
    where
        Owner: HasActions<(A,)>,
    {
        self.require(owner)?;
        #[cfg(feature = "database")]
        if let Some(required) = self.action.approval::<A, ()>()? {
            required
                .require_direct(access, None, None, Some(&Map::new()))
                .await?;
        }
        let handler = (self.handler)(access);
        #[cfg(feature = "database")]
        let pending = self.pending_receipt(owner, access, (), None)?;
        #[cfg(feature = "database")]
        let handler = Pending::run(pending.as_ref(), handler);
        handler.await
    }
}

impl<F, A: 'static, I: 'static, R: 'static> ActionHandle<F, ((A,), (I,), R)>
where
    F: AsyncFn(&A, I) -> laravel::Result<R>,
{
    /// Runs the registered handler with application input, without UI validation or hooks.
    ///
    /// # Errors
    /// Returns registration and handler errors.
    pub async fn run<Owner>(&self, owner: &Owner, access: &A, input: I) -> laravel::Result<R>
    where
        Owner: HasActions<(A,)>,
    {
        self.require(owner)?;
        #[cfg(feature = "database")]
        if let Some(required) = self.action.approval::<A, ()>()? {
            required
                .require_direct(access, None, None, Some(&required.input(&input)?))
                .await?;
        }
        let handler = (self.handler)(access, input);
        #[cfg(feature = "database")]
        let pending = self.pending_receipt(owner, access, (), None)?;
        #[cfg(feature = "database")]
        let handler = Pending::run(pending.as_ref(), handler);
        handler.await
    }
}

impl<F, A: Authenticatable, Input: 'static, R: 'static> ActionHandle<F, ((A,), Input, R)> {
    /// Binds a copy to a panel or shared resource and the signed-in user.
    ///
    /// # Errors
    /// Returns an error if the handle isn't registered here.
    pub fn for_user<Owner, Data>(&self, owner: &Owner) -> laravel::Result<Action>
    where
        Owner: UserActionSource<A>,
        Data: DeserializeOwned + Send + 'static,
        F: for<'a> UiHandler<'a, A, (), Input, Data, R> + Send + Sync + 'static,
    {
        self.require(owner)?;
        let handler = Arc::clone(&self.handler);
        #[cfg(feature = "database")]
        let project = self.ui_projection();
        #[cfg(feature = "database")]
        let definition = Arc::clone(&self.action);
        let method = Method::write(move |context, input: Data| {
            let handler = Arc::clone(&handler);
            #[cfg(feature = "database")]
            let project = project.clone();
            #[cfg(feature = "database")]
            let definition = Arc::clone(&definition);
            async move {
                let user = context.request().user::<A>().await?.or_abort(401)?;
                #[cfg(feature = "database")]
                ensure_approved(&definition)?;
                #[cfg(feature = "database")]
                Pending::invoke(&context, handler.invoke(&user, (), input), project).await?;
                #[cfg(not(feature = "database"))]
                drop(handler.invoke(&user, (), input).await?);
                Ok(())
            }
        });
        #[cfg_attr(
            not(feature = "database"),
            expect(unused_mut, reason = "approvals need a database")
        )]
        let mut action = self
            .action
            .bind(method, owner.registration(Arc::clone(&self.action)));
        #[cfg(feature = "database")]
        if let Some(required) = self.action.approval::<A, ()>()? {
            let binding = ApprovalBinding::recordless(
                Arc::clone(&self.action),
                owner.approval_resource(),
                required,
            );
            action = action.with_approvals(binding);
        }
        #[cfg(feature = "database")]
        if self.action.result_guard.is_some() {
            return owner.bind_receipts(action, self.guard()?, &self.action);
        }
        Ok(action)
    }
}

#[cfg(feature = "database")]
impl<F, A: 'static, M: Model, Input, R: 'static> ActionHandle<F, ((A, M), Input, R)> {
    pub(crate) fn shared(&self) -> Arc<Self> {
        Arc::new(Self::from_parts(
            Arc::clone(&self.action),
            Arc::clone(&self.handler),
        ))
    }

    pub(crate) async fn run_record(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        record: ActionRecord<M>,
        identifier: Option<&str>,
        data: Map<String, Value>,
        handler: impl AsyncFnOnce(M) -> laravel::Result<R>,
    ) -> laravel::Result<R> {
        self.require(resource)?;
        let required = self.action.approval::<A, M>()?;
        let mut pending = None;
        let locked = matches!(record, ActionRecord::Locked(..));
        let approval = match &record {
            ActionRecord::Locked(_, approval) => approval.clone(),
            ActionRecord::Key(_) => None,
        };
        let run = async |model| {
            if approval.is_some() {
                ensure_approved(&self.action)?;
            } else if let Some(required) = required {
                if locked {
                    // History already checked each mapped attribute on this locked record.
                    required
                        .require_direct(
                            access,
                            Some(&model),
                            Some(&M::META.key.get(&model).to_string()),
                            Some(&data),
                        )
                        .await?;
                } else {
                    required
                        .direct_record(&self.action, resource, access, &model, Some(&data))
                        .await?;
                }
            }
            pending = self.pending_receipt::<(A, M)>(
                resource,
                access,
                M::META.key.get(&model),
                approval.as_deref(),
            )?;
            Pending::run(pending.as_ref(), handler(model)).await
        };
        let result = match record {
            ActionRecord::Key(key) => {
                resource
                    .with_action_record(access, key, &self.action, identifier, run)
                    .await
            }
            ActionRecord::Locked(model, _) => {
                if self.action.requires_read_identifier || identifier.is_some() {
                    resource.check_read_identifier(access, &model, identifier)?;
                }
                run(model).await
            }
        };
        // Laravel can report a failed deferred queue push after the record transaction commits.
        if result.is_err()
            && let Some(pending) = pending.filter(|pending| pending.accepted())
        {
            ActionReceipts::unknown(pending.id()).await?;
        }
        result
    }
}

#[cfg(feature = "database")]
impl<F, A: 'static, M: Model, R: 'static> ActionHandle<F, ((A, M), (), R)>
where
    F: AsyncFn(&A, M) -> laravel::Result<R>,
{
    /// Loads a fresh scoped model and runs the handler without additional input.
    ///
    /// # Errors
    /// Returns registration, lookup and handler errors.
    pub async fn run(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        key: M::Key,
    ) -> laravel::Result<R> {
        self.run_record(
            resource,
            access,
            ActionRecord::Key(key),
            None,
            Map::new(),
            async |model| (self.handler)(access, model).await,
        )
        .await
    }

    /// Runs only if the scoped record still matches this read.
    ///
    /// # Errors
    /// Returns registration, lookup, freshness and handler errors.
    pub async fn run_with_read_identifier(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        key: M::Key,
        identifier: &str,
    ) -> laravel::Result<R> {
        self.run_record(
            resource,
            access,
            ActionRecord::Key(key),
            Some(identifier),
            Map::new(),
            async |model| (self.handler)(access, model).await,
        )
        .await
    }
}

#[cfg(feature = "database")]
impl<F, A: 'static, M: Model, I: 'static, R: 'static> ActionHandle<F, ((A, M), (I,), R)>
where
    F: AsyncFn(&A, M, I) -> laravel::Result<R>,
{
    /// Loads a fresh scoped model. The handler authorizes the write and validates business rules.
    ///
    /// # Errors
    /// Returns registration, lookup and handler errors.
    pub async fn run(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        key: M::Key,
        input: I,
    ) -> laravel::Result<R> {
        let data = self
            .action
            .approval::<A, M>()?
            .map(|required| required.input(&input))
            .transpose()?
            .unwrap_or_default();
        self.run_record(
            resource,
            access,
            ActionRecord::Key(key),
            None,
            data,
            async |model| (self.handler)(access, model, input).await,
        )
        .await
    }

    /// Runs only if the scoped record still matches this read.
    ///
    /// # Errors
    /// Returns registration, lookup, freshness and handler errors.
    pub async fn run_with_read_identifier(
        &self,
        resource: &Resource<M, A>,
        access: &A,
        key: M::Key,
        input: I,
        identifier: &str,
    ) -> laravel::Result<R> {
        let data = self
            .action
            .approval::<A, M>()?
            .map(|required| required.input(&input))
            .transpose()?
            .unwrap_or_default();
        self.run_record(
            resource,
            access,
            ActionRecord::Key(key),
            Some(identifier),
            data,
            async |model| (self.handler)(access, model, input).await,
        )
        .await
    }
}

#[cfg(feature = "database")]
type Identifier = Arc<dyn Fn(&Context) -> BoxFuture<'_, Option<String>> + Send + Sync>;

#[cfg(feature = "database")]
#[derive(Clone)]
pub(super) struct RecordBinding {
    pub(super) identifier: Identifier,
    pub(super) wrap: Arc<dyn Fn(Method, bool) -> Method + Send + Sync>,
}

#[cfg(feature = "database")]
impl std::fmt::Debug for RecordBinding {
    fn fmt(&self, formatter: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        formatter
            .debug_struct("RecordBinding")
            .finish_non_exhaustive()
    }
}

#[cfg(feature = "database")]
impl<F, A: Authenticatable, M: Model, Input, R> ActionHandle<F, ((A, M), Input, R)> {
    /// Requires a current read identifier for every invocation, including direct calls.
    #[must_use]
    pub fn requires_read_identifier(mut self, required: bool) -> Self {
        Arc::make_mut(&mut self.action).requires_read_identifier = required;
        self
    }
}

#[cfg(feature = "database")]
impl<F, A: Authenticatable, M: Model + Serialize, Input: 'static, R: 'static>
    ActionHandle<F, ((A, M), Input, R)>
{
    /// Binds a copy to the signed-in user, current subject's key and validated form input.
    /// The handler's native result stays on the server.
    ///
    /// # Errors
    /// Returns an error if the handle isn't registered here.
    pub fn for_subject<Data>(&self, resource: &Arc<Resource<M, A>>) -> laravel::Result<Action>
    where
        Data: DeserializeOwned + Send + 'static,
        F: for<'a> UiHandler<'a, A, (M,), Input, Data, R> + Send + Sync + 'static,
    {
        self.require(resource.as_ref())?;
        if self.action.handler_kind.is_none() {
            return Err(laravel::Error::msg(
                "use a bulk action for a selection-only handler",
            ));
        }
        let is_registered = resource.registration(Arc::clone(&self.action));
        let receipts = self.bind_receipts(resource)?;
        let project = self.ui_projection();
        let handler = Arc::clone(&self.handler);
        let definition = Arc::clone(&self.action);
        let method = Method::write(move |mut context, input: Data| {
            let handler = Arc::clone(&handler);
            let project = project.clone();
            let definition = Arc::clone(&definition);
            async move {
                let user = context.request().user::<A>().await?.or_abort(401)?;
                // A hook's pending replacement must not retarget the checked handler.
                if let Some(state) = &context.receipt
                    && let Some(target) = &lock(state).target
                    && let Some(subject) = context.subject::<M>()?
                    && *target != serde_json::to_value(M::META.key.get(&subject))?
                {
                    return Err(laravel::abort(409));
                }
                context.replacement = None;
                let subject = context.subject::<M>()?.or_abort(404)?;
                ensure_approved(&definition)?;
                Pending::invoke(
                    &context,
                    handler.invoke(&user, ((*subject).clone(),), input),
                    project,
                )
                .await?;
                Ok(())
            }
        });
        let mut action = self.action.bind(method, is_registered);
        let resource = Arc::clone(resource);
        if let Some(required) = self.action.approval::<A, M>()? {
            super::reviewer::bind(&mut action, &self.action, &resource, &required);
            let owner = Arc::clone(&resource);
            let binding = ApprovalBinding::new(
                Arc::clone(&self.action),
                move |_| Ok(Arc::clone(&owner)),
                required,
            );
            action = action.with_approvals(binding);
        }
        action.record = Some(RecordBinding::new(
            Arc::clone(&self.action),
            move |_| Ok(Some(Arc::clone(&resource))),
            None,
        ));
        Ok(match receipts {
            Some(receipts) => action.with_receipts(receipts),
            None => action,
        })
    }
}

#[cfg(feature = "database")]
impl RecordBinding {
    #[expect(
        clippy::too_many_lines,
        reason = "the page write keeps its lock, approval and outcome handling together"
    )]
    pub(super) fn new<M: Model, A: ActionAccess>(
        definition: Arc<Action>,
        resolve: impl Fn(&Context) -> laravel::Result<Option<Arc<Resource<M, A>>>>
        + Clone
        + Send
        + Sync
        + 'static,
        authorized: Option<Prop<(Access, Option<Instance>)>>,
    ) -> Self {
        let source = resolve.clone();
        Self {
            identifier: Arc::new(move |context| {
                let resource = source(context);
                Box::pin(async move {
                    let Some(subject) = context.subject::<M>()? else {
                        return Ok(None);
                    };
                    let user = A::caller(context).await?.or_abort(401)?;
                    resource?.or_abort(404)?.read_identifier(&user, &subject)
                })
            }),
            wrap: Arc::new(move |method, validated| {
                let resolve = resolve.clone();
                let definition = Arc::clone(&definition);
                let authorized = authorized.clone();
                Method {
                    mode: method.mode,
                    validate_parent: method.validate_parent,
                    settle_pending: method.settle_pending,
                    function: Arc::new(move |context, arguments| {
                        let resource = resolve(&context);
                        let definition = Arc::clone(&definition);
                        let method = method.clone();
                        let authorized = authorized.clone();
                        Box::pin(async move {
                            let resource = resource?;
                            let user = A::caller(&context).await?.or_abort(401)?;
                            let subject = if definition.requires_record_lock {
                                context.subject::<M>()?.ok_or_else(missing_record)?
                            } else {
                                context.subject::<M>()?.or_abort(404)?
                            };
                            let key = M::META.key.get(&subject).clone();
                            let mount = if validated {
                                context.arguments()
                            } else {
                                &arguments
                            };
                            let identifier = mount
                                .get("readIdentifier")
                                .map(|value| value.as_str().unwrap_or_default().to_owned());
                            let records = super::ActionRecords {
                                resource: resource.as_deref(),
                                context: &context,
                                access: &user,
                            };
                            let parent = records.parent(&definition, None)?;
                            let approval = definition
                                .approval::<A, M>()?
                                .map(|required| required.for_parent(parent.clone()));
                            let approval_id = mount
                                .get("approvalId")
                                .and_then(Value::as_str)
                                .map(str::to_owned);
                            let data = if validated {
                                arguments.clone()
                            } else {
                                Map::new()
                            };
                            let mut completed = false;
                            let receipt = context.receipt.clone();
                            // A placement's mandatory policy refuses before the run starts.
                            let policy = authorized.map(|authorized| (authorized, context.clone()));
                            let connection = subject.__connection().name().map(str::to_owned);
                            let check_connection = |model: &M| {
                                if model.__connection().name() != connection.as_deref() {
                                    return Err(laravel::abort(404));
                                }
                                Ok(())
                            };
                            let run = async |model: M, owner: Option<VerifiedParent>| {
                                let fresh = match owner {
                                    Some(VerifiedParent(owner)) => {
                                        context.for_action_parent(owner).for_record(Some(model))
                                    }
                                    None => context.clone().with_fresh_record(model),
                                };
                                if !definition.is_authorized(&fresh).await? {
                                    return Err(laravel::abort(403));
                                }
                                let result = method.call(fresh, arguments).await;
                                // Feedback is a normal return. A halt or cancellation
                                // interrupts the lifecycle and rolls back the write.
                                match result {
                                    Err(error)
                                        if matches!(
                                            error.downcast_ref::<ActionStop>(),
                                            None | Some(ActionStop::Halt(_) | ActionStop::Cancel)
                                        ) =>
                                    {
                                        Err(error)
                                    }
                                    result => {
                                        completed = true;
                                        Ok(result)
                                    }
                                }
                            };
                            let result = match (approval, approval_id) {
                                (Some(required), Some(id)) => {
                                    let resource = resource.as_ref().or_abort(404)?;
                                    let review = required.review(resource.as_ref());
                                    let snapshot =
                                        Snapshot::single(key.to_string(), data.clone(), identifier);
                                    Box::pin(run_approved(
                                        &definition,
                                        &review,
                                        resource,
                                        &user,
                                        key,
                                        &id,
                                        snapshot,
                                        async move |model| {
                                            check_connection(model)?;
                                            if let Some((authorized, context)) = policy {
                                                let context =
                                                    context.with_fresh_record(model.clone());
                                                let (access, owner) =
                                                    authorized.resolve(&context).await?;
                                                access.authorize()?;
                                                return Ok((data, owner.map(VerifiedParent)));
                                            }
                                            Ok((data, None))
                                        },
                                        run,
                                        page_outcome,
                                    ))
                                    .await
                                }
                                (Some(required), None) => {
                                    let resource = resource.as_ref().or_abort(404)?;
                                    resource
                                        .with_bound_record(
                                            &user,
                                            key,
                                            &definition,
                                            parent,
                                            identifier.as_deref(),
                                            async |model, owner| {
                                                check_connection(&model)?;
                                                required
                                                    .direct_record(
                                                        &definition,
                                                        resource,
                                                        &user,
                                                        &model,
                                                        Some(&data),
                                                    )
                                                    .await?;
                                                approved(&definition, run(model, owner)).await
                                            },
                                        )
                                        .await
                                }
                                (None, _) => {
                                    records
                                        .with_record(
                                            key,
                                            &definition,
                                            parent,
                                            identifier.as_deref(),
                                            async |model, owner| {
                                                check_connection(&model)?;
                                                run(model, owner).await
                                            },
                                        )
                                        .await
                                }
                            };
                            match result {
                                Err(error) if completed => {
                                    laravel::report(error);
                                    Err(ActionStop::Unknown(crate::localization::get(
                                        "filament-actions::action.errors.unknown",
                                    ))
                                    .into())
                                }
                                Err(error)
                                    if (error.is::<StaleRecord>()
                                        || (receipt.is_some()
                                            && error.is::<ApprovalConflict>()))
                                        && !receipt
                                            .as_ref()
                                            .is_some_and(|state| lock(state).handler_started) =>
                                {
                                    Err(ActionStop::Failure(error.to_string()).into())
                                }
                                Err(error)
                                    if definition.requires_record_lock
                                        && error.is::<ModelNotFound>() =>
                                {
                                    Err(missing_record())
                                }
                                result => result?,
                            }
                        })
                    }),
                }
            }),
        }
    }
}

#[cfg(feature = "database")]
fn missing_record() -> laravel::Error {
    ActionStop::Failure(crate::localization::get(
        "filament-actions::action.errors.record_unavailable",
    ))
    .into()
}

// Like Laravel's policy methods, a UI handler must return a Send future for every user lifetime.
#[doc(hidden)]
pub trait UiHandler<'a, A: 'a, Record, Input, Data, R> {
    type Future: Future<Output = laravel::Result<R>> + Send;
    fn invoke(&self, user: &'a A, record: Record, input: Data) -> Self::Future;
}

macro_rules! ui_handler {
    ([$($model:ident $record:ident)?], [$($input:ident $value:ident)?], $parameter:pat_param, $data:ty) => {
        impl<'a, A: 'a, $($model,)? $($input,)? R, F, Fut>
            UiHandler<'a, A, ($($model,)?), ($($input,)?), $data, R> for F
        where
            F: Fn(&'a A, $($model,)? $($input,)?) -> Fut,
            Fut: Future<Output = laravel::Result<R>> + Send,
        {
            type Future = Fut;
            fn invoke(&self, user: &'a A, ($($record,)?): ($($model,)?), $parameter: $data) -> Fut {
                self(user, $($record,)? $($value,)?)
            }
        }
    };
}

ui_handler!([], [], _, IgnoredAny);
ui_handler!([], [I data], data, I);
#[cfg(feature = "database")]
ui_handler!([M model], [], _, IgnoredAny);
#[cfg(feature = "database")]
ui_handler!([M model], [I data], data, I);

#[cfg(feature = "database")]
pub(crate) type Placement<Owner> = Arc<dyn Fn(&Owner) -> laravel::Result<Action> + Send + Sync>;

/// A shared action compatible with a particular panel or resource.
pub trait RegisteredAction<Owner> {
    #[doc(hidden)]
    fn definition(&self) -> Arc<Action>;

    #[cfg(feature = "database")]
    #[doc(hidden)]
    fn placement(&self) -> Option<Placement<Owner>> {
        None
    }

    #[cfg(feature = "database")]
    #[doc(hidden)]
    fn register_write(&self, _: &mut Owner) {}
}

impl<F, Target, Input, R, Owner: HasActions<Target>> RegisteredAction<Owner>
    for ActionHandle<F, (Target, Input, R)>
where
    (Target, Input, R): Signature,
{
    fn definition(&self) -> Arc<Action> {
        #[cfg(feature = "database")]
        assert!(
            self.action.handler_kind.is_some()
                || (self.action.bulk_handler.is_some() && self.action.api.is_none()),
            "a selection-only action needs a bulk handler and cannot expose a record API"
        );
        #[cfg(feature = "database")]
        assert!(
            self.action.bulk_handler.is_none() || self.action.review_fields().is_none(),
            "reviewer-applied approvals can't use a bulk handler"
        );
        #[cfg(feature = "database")]
        assert!(
            !self.is_retryable() || self.action.result_guard.is_some(),
            "retryable actions require authorize_result_using()"
        );
        // Applying compares the locked record with the reviewed values instead.
        #[cfg(feature = "database")]
        assert!(
            self.action.review_fields().is_none() || !self.action.requires_read_identifier,
            "reviewer-applied approvals can't require a read identifier"
        );
        Arc::clone(&self.action)
    }
}

impl<F, Target, Input, R> ActionHandle<F, (Target, Input, R)>
where
    (Target, Input, R): Signature,
{
    pub(super) fn require(&self, owner: &impl HasActions<Target>) -> laravel::Result<()> {
        owner.actions().require(&self.action)
    }
}

#[cfg(feature = "database")]
type ReceiptResource<'a> = (&'a str, Box<dyn Fn() -> laravel::Result<()> + Send + Sync>);

pub trait HasActions<Target> {
    fn actions(&self) -> &Actions;

    #[cfg(feature = "database")]
    fn receipt_resource(&self) -> Option<ReceiptResource<'_>> {
        None
    }
}

impl<Target, Owner: HasActions<Target>> HasActions<Target> for Arc<Owner> {
    fn actions(&self) -> &Actions {
        self.as_ref().actions()
    }

    #[cfg(feature = "database")]
    fn receipt_resource(&self) -> Option<ReceiptResource<'_>> {
        self.as_ref().receipt_resource()
    }
}

impl<A, User, Tenant> HasActions<(A,)> for Panel<User, Tenant> {
    fn actions(&self) -> &Actions {
        &self.settings.shared_actions
    }
}

#[cfg(feature = "database")]
impl<A: 'static, M: Model> HasActions<(A,)> for Resource<M, A> {
    fn actions(&self) -> &Actions {
        &self.actions
    }

    fn receipt_resource(&self) -> Option<ReceiptResource<'_>> {
        let resource = self.tenant_resource().cloned();
        Some((
            &self.slug,
            Box::new(move || {
                if let Some(resource) = &resource {
                    resource.upgrade().or_abort(403)?.tenant_ownership()?;
                }
                Ok(())
            }),
        ))
    }
}

#[cfg(feature = "database")]
impl<A, M: Model> HasActions<(A, M)> for Resource<M, A> {
    fn actions(&self) -> &Actions {
        &self.actions
    }

    fn receipt_resource(&self) -> Option<ReceiptResource<'_>> {
        Some((&self.slug, Box::new(|| Ok(()))))
    }
}

pub trait UserActionSource<A>: HasActions<(A,)> {
    #[cfg(feature = "database")]
    fn bind_receipts(&self, _: Action, _: Guard<A, ()>, _: &Action) -> laravel::Result<Action> {
        Err(laravel::Error::msg(
            "safe retries require a registered resource action",
        ))
    }

    // The resource that scopes a recordless approval, absent on a panel.
    #[cfg(feature = "database")]
    fn approval_resource(&self) -> Option<Arc<dyn Owner<A>>> {
        None
    }

    fn registration(
        &self,
        action: Arc<Action>,
    ) -> impl Fn(&Actions) -> bool + Send + Sync + 'static;
}

impl<A, User, Tenant> UserActionSource<A> for Panel<User, Tenant> {
    fn registration(
        &self,
        action: Arc<Action>,
    ) -> impl Fn(&Actions) -> bool + Send + Sync + 'static {
        move |actions| actions.contains(&action)
    }
}

#[cfg(feature = "database")]
impl<A: Authenticatable, M: Model + Serialize> UserActionSource<A> for Arc<Resource<M, A>> {
    fn bind_receipts(
        &self,
        action: Action,
        guard: Guard<A, ()>,
        definition: &Action,
    ) -> laravel::Result<Action> {
        let receipts = BoundReceipts::new(
            Arc::clone(self),
            Target::Resource(guard),
            action.name().to_owned(),
            definition.approval::<A, ()>()?.map(Guarded::Recordless),
        );
        Ok(action.with_receipts(receipts))
    }

    fn approval_resource(&self) -> Option<Arc<dyn Owner<A>>> {
        Some(self.clone())
    }

    fn registration(
        &self,
        action: Arc<Action>,
    ) -> impl Fn(&Actions) -> bool + Send + Sync + 'static {
        let resource = Arc::clone(self);
        move |_| resource.actions.contains(&action)
    }
}

#[derive(Clone, Debug, Default)]
pub struct Actions(BTreeMap<String, Arc<Action>>);

impl Actions {
    #[cfg(feature = "database")]
    pub(crate) fn iter(&self) -> impl Iterator<Item = (&String, &Arc<Action>)> {
        self.0.iter()
    }

    pub(crate) fn new<Owner, const N: usize>(handles: [&dyn RegisteredAction<Owner>; N]) -> Self {
        let mut actions = BTreeMap::new();
        for handle in handles {
            let action = handle.definition();
            let name = action.name().to_owned();
            assert!(!name.trim().is_empty(), "an action needs a name");
            assert!(
                actions.insert(name.clone(), action).is_none(),
                "duplicate action [{name}]"
            );
        }
        Self(actions)
    }

    #[cfg(feature = "database")]
    pub(crate) fn definition(&self, name: &str) -> Option<&Arc<Action>> {
        self.0.get(name)
    }

    pub(super) fn contains(&self, action: &Arc<Action>) -> bool {
        self.0
            .get(action.name())
            .is_some_and(|registered| Arc::ptr_eq(registered, action))
    }

    pub(crate) fn require(&self, action: &Arc<Action>) -> laravel::Result<()> {
        if !self.contains(action) {
            let name = action.name();
            return Err(laravel::Error::msg(format!(
                "action [{name}] is not registered here"
            )));
        }
        Ok(())
    }

    pub(crate) fn get(&self, name: &str) -> laravel::Result<Action> {
        self.0
            .get(name)
            .map(Action::registered_placement)
            .ok_or_else(|| laravel::Error::msg(format!("unknown action [{name}]")))
    }
}
