use std::fmt::{self, Write};
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Ability, Access, Authenticatable};
use laravel::db::{self, Builder, Transaction, col, values};
use laravel::model::Model;
use laravel::rate_limit::{self, Limit};
use laravel::str::uuid;
use laravel::validation::InvalidInput;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};
use sha2::{Digest, Sha256};

use super::handle::Signature;
use super::{Action, ActionHandle, Actions, StaleRecord};
use crate::Context;
use crate::context::ActionStop;
use crate::forms::BoxFuture;
use crate::panel::CurrentPanel;
use crate::panel::tenancy::Verified;
use crate::props::Prop;
use crate::resources::Resource;
use crate::schemas::Method;
use crate::tree::lock;

type Data = Map<String, Value>;

tokio::task_local! {
    pub(super) static RECEIPT_ID: Option<String>;
}

/// The caller's current view of a durable action attempt.
#[derive(Debug, Serialize, PartialEq)]
pub struct ActionReceipt {
    /// The caller-supplied request ID, never the provider key.
    pub id: String,
    /// `unknown` includes work that may still be running.
    pub outcome: String,
    /// Explicitly published values still readable by the caller.
    pub data: Data,
}

impl ActionReceipt {
    /// Returns the globally unique provider key inside a claimed handler.
    #[must_use]
    pub fn receipt_id() -> Option<String> {
        RECEIPT_ID.try_with(Clone::clone).ok().flatten()
    }

    pub(super) fn replay(&self) -> laravel::Result<()> {
        Err(match self.outcome.as_str() {
            "success" => return Ok(()),
            "halt" => ActionStop::Halt,
            "cancel" => ActionStop::Cancel,
            "failure" => ActionStop::Failure("The action did not complete.".to_owned()),
            "partialSuccess" => {
                ActionStop::PartialSuccess("The action completed in part.".to_owned())
            }
            _ => ActionStop::Unknown("Check the result before continuing.".to_owned()),
        }
        .into())
    }
}

/// Server-side maintenance of the permanent action receipt table.
#[derive(Debug)]
pub struct ActionReceipts;

impl ActionReceipts {
    /// Creates the optional table in an application migration.
    ///
    /// # Errors
    /// Returns migration errors.
    pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
        transaction
            .schema()
            .create("filament_action_receipts", |table| {
                table.string("id").primary();
                table.string("request_key").unique();
                table.string("fingerprint");
                table.long_text("identity");
                table.string("outcome");
                table.long_text("data").nullable();
                table.text("evidence").nullable();
                table.timestamp("created_at").use_current();
                table.timestamp("updated_at").nullable();
            })
            .await
    }

    /// Resolves an unknown receipt once, after independent verification.
    ///
    /// # Errors
    /// Returns an error for missing evidence, an invalid outcome or a database failure.
    pub async fn resolve(id: &str, outcome: &str, evidence: &str) -> laravel::Result<bool> {
        Self::resolve_with_data(id, outcome, evidence, &Data::new()).await
    }

    /// Resolves an unknown receipt with explicitly verified result values.
    ///
    /// # Errors
    /// Returns the same errors as [`Self::resolve`].
    pub async fn resolve_with_data(
        id: &str,
        outcome: &str,
        evidence: &str,
        data: &Data,
    ) -> laravel::Result<bool> {
        if evidence.trim().is_empty()
            || !matches!(outcome, "success" | "failure" | "partialSuccess")
        {
            return Err(laravel::Error::msg(
                "resolution requires evidence and a final outcome",
            ));
        }
        settle(id, "unknown", outcome, data, Some(evidence)).await
    }

    #[doc(hidden)]
    pub async fn accept<A: Authenticatable + Model>(
        user: &A,
        identity: &Data,
    ) -> laravel::Result<String> {
        let id = uuid().to_string();
        let key = request_key(user, A::META.table, &id)?;
        if !insert(
            &id,
            &key,
            &digest(identity)?,
            &serde_json::to_string(identity)?,
            "accepted",
        )
        .await?
        {
            return Err(laravel::Error::msg("could not claim background action"));
        }
        Ok(id)
    }

    #[doc(hidden)]
    pub async fn accepted_identity(id: &str) -> laravel::Result<Option<Data>> {
        let identity = table()
            .filter(col("id").eq(id) & col("outcome").eq("accepted"))
            .value::<String>("identity")
            .await?;
        Ok(identity.as_deref().map(serde_json::from_str).transpose()?)
    }

    #[doc(hidden)]
    pub async fn settle_accepted(id: &str, outcome: &str, data: &Data) -> laravel::Result<bool> {
        settle(id, "accepted", outcome, data, None).await
    }
}

#[expect(
    clippy::disallowed_methods,
    reason = "global ledger keyed by verified scope or server-issued receipt ID"
)]
fn table() -> Builder {
    db::table("filament_action_receipts").use_write_connection()
}

async fn insert(
    id: &str,
    request_key: &str,
    fingerprint: &str,
    identity: &str,
    outcome: &str,
) -> laravel::Result<bool> {
    if db::default_connection()?.in_transaction() || db::observe_transaction().is_some() {
        return Err(laravel::Error::msg(
            "claim the action before starting a transaction",
        ));
    }
    Ok(table().insert_or_ignore(values! {
        id: id, request_key: request_key, fingerprint: fingerprint, identity: identity, outcome: outcome,
    }).await? == 1)
}

pub(super) async fn settle(
    id: &str,
    expected: &str,
    outcome: &str,
    data: &Data,
    evidence: Option<&str>,
) -> laravel::Result<bool> {
    if !matches!(
        outcome,
        "success" | "failure" | "partialSuccess" | "halt" | "cancel" | "unknown"
    ) {
        return Err(laravel::Error::msg("invalid action outcome"));
    }
    Ok(table()
        .filter(col("id").eq(id) & col("outcome").eq(expected))
        .update(values! {
            outcome: outcome, data: serde_json::to_string(data)?, evidence: evidence,
            updated_at: jiff::Timestamp::now(),
        })
        .await?
        == 1)
}

fn digest(value: impl Serialize) -> laravel::Result<String> {
    let mut value = serde_json::to_value(value)?;
    value.sort_all_objects();
    let mut digest = String::with_capacity(64);
    for byte in Sha256::digest(serde_json::to_vec(&value)?) {
        write!(digest, "{byte:02x}").expect("writing to a string");
    }
    Ok(digest)
}

fn request_key<A: Authenticatable>(
    user: &A,
    requester_table: &str,
    request_id: &str,
) -> laravel::Result<String> {
    let verified = Verified::current();
    let current = CurrentPanel::id();
    let panel = current
        .as_deref()
        .or_else(|| verified.as_ref().map(|tenant| tenant.panel.id.as_str()));
    let tenant = verified.as_ref().map(|tenant| &tenant.identity);
    let requester = serde_json::to_value(user.auth_id())?;
    if requester.is_null() || requester.as_str().is_some_and(|id| id.trim().is_empty()) {
        return Err(laravel::abort(401));
    }
    digest((requester_table, requester, panel, tenant, request_id))
}

#[derive(db::FromRow)]
struct Stored {
    fingerprint: String,
    identity: String,
    outcome: String,
    data: Option<String>,
}

#[derive(Serialize, Deserialize)]
struct Identity {
    resource: String,
    action: String,
    target: Value,
}

pub(super) enum Claim {
    New(String),
    Replay(ActionReceipt),
}

/// Verified target and attempt input for a side-effect-free result policy.
#[derive(Debug)]
pub struct ResultContext<'a, M> {
    /// The scoped record, absent when the original target is no longer available.
    pub record: Option<&'a M>,
    /// The original key, even when the record has disappeared.
    pub key: &'a Value,
    /// The caller's request ID.
    pub request_id: &'a str,
    /// Original `meta.input` for the API, mapped input elsewhere, absent on reads.
    pub data: Option<&'a Value>,
}

type Authorize<A, M> =
    dyn for<'a> Fn(&'a A, ResultContext<'a, M>) -> BoxFuture<'a, Access> + Send + Sync;

pub struct ResultGuard<A, M> {
    requester_table: &'static str,
    request_key: fn(&A, &str, &str) -> laravel::Result<String>,
    authorize: Box<Authorize<A, M>>,
}

impl<A, M> fmt::Debug for ResultGuard<A, M> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ResultGuard")
            .field("requester_table", &self.requester_table)
            .finish_non_exhaustive()
    }
}

pub(super) type Guard<A, M> = Arc<ResultGuard<A, M>>;
type Projection<R> = Arc<dyn Fn(&R) -> Data + Send + Sync>;

impl Action {
    pub(super) fn guard<A: 'static, M: 'static>(&self) -> laravel::Result<Guard<A, M>> {
        self.result_guard
            .clone()
            .and_then(|guard| guard.downcast().ok())
            .ok_or_else(|| laravel::Error::msg("receipts require explicit result authorization"))
    }

    pub(super) fn projection<R: 'static>(&self) -> Option<Projection<R>> {
        self.result_projection
            .as_ref()?
            .downcast_ref::<Projection<R>>()
            .cloned()
    }
}

impl<F, S: Signature> ActionHandle<F, S> {
    /// Checks current permissions and approvals before every attempt and result read.
    #[must_use]
    pub fn authorize_result_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<S::User, ResultContext<'a, S::Record>, Marker> + 'static,
    ) -> Self
    where
        S::User: Model + Authenticatable,
        S::Record: 'static,
    {
        Arc::make_mut(&mut self.action).result_guard =
            Some(Arc::new(ResultGuard::<S::User, S::Record> {
                requester_table: S::User::META.table,
                request_key,
                authorize: Box::new(move |user, context| {
                    Box::pin(authorize.check(Some(user), context))
                }),
            }));
        self
    }

    /// Selects the only values that may be stored from a handler's native return value.
    #[must_use]
    pub fn result_data_using(
        mut self,
        project: impl Fn(&S::Output) -> Data + Send + Sync + 'static,
    ) -> Self
    where
        S::Output: 'static,
    {
        let project: Projection<S::Output> = Arc::new(project);
        Arc::make_mut(&mut self.action).result_projection = Some(Arc::new(project));
        self
    }

    /// Whether the action opted in to retryable attempts.
    #[must_use]
    pub fn is_retryable(&self) -> bool {
        self.action.retryable
    }

    pub(super) fn guard(&self) -> laravel::Result<Guard<S::User, S::Record>>
    where
        S::User: 'static,
        S::Record: 'static,
    {
        self.action.guard()
    }

    pub(super) fn ui_projection(
        &self,
    ) -> impl Fn(&Context, &S::Output) + Clone + Send + Sync + use<F, S>
    where
        S::Output: 'static,
    {
        let project = self.action.projection::<S::Output>();
        move |context, result| {
            if let Some(project) = &project
                && let Some(state) = &context.receipt
            {
                let data = project(result);
                lock(state).data = data;
            }
        }
    }

    async fn execute<A: Authenticatable, M: Model + Serialize>(
        &self,
        request: Attempt<'_, A, M>,
        key: Option<M::Key>,
        input: Value,
        run: impl AsyncFnOnce(&mut bool) -> laravel::Result<S::Output>,
    ) -> laravel::Result<ActionReceipt>
    where
        S::Output: 'static,
    {
        if !self.is_retryable() {
            return Err(laravel::Error::msg("attempt requires retryable(true)"));
        }
        let id = match request.claim(key, input).await? {
            Claim::Replay(receipt) => return Ok(receipt),
            Claim::New(id) => id,
        };
        let mut started = false;
        let result = RECEIPT_ID.scope(Some(id.clone()), run(&mut started)).await;
        if !started
            && let Err(error) = &result
            && error.is::<StaleRecord>()
        {
            settle(&id, "unknown", "failure", &Data::new(), None).await?;
        }
        let result = result?;
        let data = self
            .action
            .projection::<S::Output>()
            .map_or_else(Data::new, |project| project(&result));
        settle(&id, "unknown", "success", &data, None).await?;
        request.read(None).await
    }
}

#[derive(Clone)]
pub(super) enum Target<A, M> {
    Record(Guard<A, M>),
    Resource(Guard<A, ()>),
}

pub(super) struct Attempt<'a, A, M: Model> {
    resource: &'a Resource<M, A>,
    user: &'a A,
    guard: Target<A, M>,
    action: &'a str,
    request_id: &'a str,
    request_key: String,
    identifier: Option<&'a str>,
    pub(super) api: bool,
}

pub(super) fn valid_id(request_id: &str) -> bool {
    !matches!(request_id, "." | "..")
        && (1..=255).contains(&request_id.len())
        && request_id
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || b"._:-".contains(&byte))
}

impl<'a, A: Sync, M: Model + Serialize> Attempt<'a, A, M> {
    pub(super) fn new(
        resource: &'a Resource<M, A>,
        user: &'a A,
        guard: Target<A, M>,
        action: &'a str,
        request_id: &'a str,
    ) -> laravel::Result<Self> {
        if !valid_id(request_id) {
            return Err(laravel::abort(422));
        }
        // A recordless action never reaches the scoped model lookup that checks ownership.
        let request_key = match &guard {
            Target::Resource(guard) => {
                resource.tenant_ownership()?;
                (guard.request_key)(user, guard.requester_table, request_id)?
            }
            Target::Record(guard) => (guard.request_key)(user, guard.requester_table, request_id)?,
        };
        Ok(Self {
            resource,
            user,
            guard,
            action,
            request_id,
            request_key,
            identifier: None,
            api: false,
        })
    }

    pub(super) fn with_identifier(mut self, identifier: Option<&'a str>) -> Self {
        self.identifier = identifier;
        self
    }

    async fn authorize(&self, target: &Value, data: Option<&Value>) -> laravel::Result<Option<M>> {
        let guard = match &self.guard {
            Target::Resource(guard) if target.is_null() => {
                (guard.authorize)(
                    self.user,
                    ResultContext {
                        record: None,
                        key: target,
                        request_id: self.request_id,
                        data,
                    },
                )
                .await?
                .authorize()?;
                return Ok(None);
            }
            Target::Record(guard) if !target.is_null() => guard,
            _ => return Err(laravel::abort(404)),
        };
        let key = serde_json::from_value::<M::Key>(target.clone())?;
        let record = self
            .resource
            .scoped(self.user, Some(&key))?
            .use_write_connection()
            .find(key)
            .await?;
        (guard.authorize)(
            self.user,
            ResultContext {
                record: record.as_ref(),
                key: target,
                request_id: self.request_id,
                data,
            },
        )
        .await?
        .authorize()?;
        Ok(record)
    }

    pub(super) async fn claim(&self, key: Option<M::Key>, data: Value) -> laravel::Result<Claim> {
        let identity = Identity {
            resource: self.resource.slug.clone(),
            action: self.action.to_owned(),
            target: serde_json::to_value(key)?,
        };
        let present = self
            .authorize(&identity.target, Some(&data))
            .await?
            .is_some();
        let fingerprint = digest((&identity, self.api, data, self.identifier))?;
        if present || identity.target.is_null() {
            let id = uuid().to_string();
            if insert(
                &id,
                &self.request_key,
                &fingerprint,
                &serde_json::to_string(&identity)?,
                "unknown",
            )
            .await?
            {
                return Ok(Claim::New(id));
            }
        }
        let receipt = self.read(Some(&fingerprint)).await?;
        if !present
            && !identity.target.is_null()
            && matches!(receipt.outcome.as_str(), "unknown" | "accepted")
        {
            return Err(laravel::abort(404));
        }
        Ok(Claim::Replay(receipt))
    }

    pub(super) async fn read(&self, fingerprint: Option<&str>) -> laravel::Result<ActionReceipt> {
        let stored = table()
            .filter(col("request_key").eq(&self.request_key))
            .first::<Stored>()
            .await?
            .or_abort(404)?;
        if fingerprint.is_some_and(|value| value != stored.fingerprint) {
            return Err(laravel::abort(409));
        }
        let identity: Identity = serde_json::from_str(&stored.identity)?;
        if identity.action != self.action || identity.resource != self.resource.slug {
            return Err(laravel::abort(404));
        }
        let record = self.authorize(&identity.target, None).await?;
        let mut data = Data::new();
        if identity.target.is_null() {
            data = serde_json::from_str(stored.data.as_deref().unwrap_or("{}"))?;
        } else if let (Some(record), Some(saved)) = (record, stored.data) {
            let key = M::META.key.get(&record).clone();
            data = serde_json::from_str(&saved)?;
            if !data.is_empty() {
                let visible = self
                    .resource
                    .find(self.user, key)
                    .use_write_connection()
                    .only(data.keys().map(String::as_str))
                    .await?;
                data.retain(|name, _| {
                    visible
                        .as_ref()
                        .is_some_and(|record| record.attributes.contains_key(name))
                });
            }
        }
        Ok(ActionReceipt {
            id: self.request_id.to_owned(),
            outcome: stored.outcome,
            data,
        })
    }
}

impl<F, A: Authenticatable, M: Model + Serialize, Input, R> ActionHandle<F, ((A, M), Input, R)> {
    fn request<'a>(
        &'a self,
        resource: &'a Resource<M, A>,
        user: &'a A,
        request_id: &'a str,
    ) -> laravel::Result<Attempt<'a, A, M>> {
        self.require(resource)?;
        Attempt::new(
            resource,
            user,
            Target::Record(self.guard()?),
            self.action.name(),
            request_id,
        )
    }

    /// Reads the original result without running the handler or UI hooks.
    ///
    /// # Errors
    /// Returns registration, authorization, lookup or database errors.
    pub async fn result(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        request_id: &str,
    ) -> laravel::Result<ActionReceipt> {
        self.request(resource, user, request_id)?.read(None).await
    }

    pub(super) fn bind_receipts(&self, resource: &Arc<Resource<M, A>>) -> Option<BoundReceipts> {
        let guard = self.guard().ok()?;
        Some(BoundReceipts::new(
            Arc::clone(resource),
            Target::Record(guard),
            self.action.name().to_owned(),
        ))
    }

    async fn execute_record(
        &self,
        request: Attempt<'_, A, M>,
        key: M::Key,
        input: Value,
        run: impl AsyncFnOnce(M) -> laravel::Result<R>,
    ) -> laravel::Result<ActionReceipt>
    where
        R: 'static,
    {
        let Attempt {
            resource,
            user,
            identifier,
            ..
        } = request;
        self.execute(request, Some(key.clone()), input, async |started| {
            resource
                .with_action_record(
                    user,
                    key,
                    self.action.requires_read_identifier,
                    identifier,
                    async |model| {
                        *started = true;
                        run(model).await
                    },
                )
                .await
        })
        .await
    }
}

impl<F, A: Authenticatable, M: Model + Serialize, I: Serialize, R: 'static>
    ActionHandle<F, ((A, M), (I,), R)>
where
    F: AsyncFn(&A, M, I) -> laravel::Result<R>,
{
    /// Claims a request before running the registered handler with mapped application input.
    ///
    /// # Errors
    /// Returns registration, authorization, input mismatch, database or handler errors.
    pub async fn attempt(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        key: M::Key,
        input: I,
        request_id: &str,
    ) -> laravel::Result<ActionReceipt> {
        let request = self.request(resource, user, request_id)?;
        self.execute_record(request, key, serde_json::to_value(&input)?, async |model| {
            (self.handler)(user, model, input).await
        })
        .await
    }

    /// Checks freshness only when this attempt wins the claim.
    ///
    /// # Errors
    /// Returns the same errors as [`Self::attempt`], including stale reads.
    pub async fn attempt_with_read_identifier(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        key: M::Key,
        input: I,
        request_id: &str,
        identifier: &str,
    ) -> laravel::Result<ActionReceipt> {
        let request = self
            .request(resource, user, request_id)?
            .with_identifier(Some(identifier));
        self.execute_record(request, key, serde_json::to_value(&input)?, async |model| {
            (self.handler)(user, model, input).await
        })
        .await
    }
}

impl<F, A: Authenticatable, M: Model + Serialize, R: 'static> ActionHandle<F, ((A, M), (), R)>
where
    F: AsyncFn(&A, M) -> laravel::Result<R>,
{
    /// Claims a request before running a registered handler without input.
    ///
    /// # Errors
    /// Returns registration, authorization, target mismatch, database or handler errors.
    pub async fn attempt(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        key: M::Key,
        request_id: &str,
    ) -> laravel::Result<ActionReceipt> {
        let request = self.request(resource, user, request_id)?;
        self.execute_record(request, key, Value::Object(Data::new()), async |model| {
            (self.handler)(user, model).await
        })
        .await
    }

    /// Checks freshness only when this attempt wins the claim.
    ///
    /// # Errors
    /// Returns the same errors as [`Self::attempt`], including stale reads.
    pub async fn attempt_with_read_identifier(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        key: M::Key,
        request_id: &str,
        identifier: &str,
    ) -> laravel::Result<ActionReceipt> {
        let request = self
            .request(resource, user, request_id)?
            .with_identifier(Some(identifier));
        self.execute_record(request, key, Value::Object(Data::new()), async |model| {
            (self.handler)(user, model).await
        })
        .await
    }
}

impl<F, A: Authenticatable, Input, R> ActionHandle<F, ((A,), Input, R)> {
    fn request<'a, M: Model + Serialize>(
        &'a self,
        resource: &'a Resource<M, A>,
        user: &'a A,
        request_id: &'a str,
    ) -> laravel::Result<Attempt<'a, A, M>> {
        self.require(resource)?;
        Attempt::new(
            resource,
            user,
            Target::Resource(self.guard()?),
            self.action.name(),
            request_id,
        )
    }

    /// Reads the original result of a resource action without a target record.
    ///
    /// # Errors
    /// Returns registration, authorization, lookup or database errors.
    pub async fn result<M: Model + Serialize>(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        request_id: &str,
    ) -> laravel::Result<ActionReceipt> {
        self.request(resource, user, request_id)?.read(None).await
    }
}

impl<F, A: Authenticatable, I: Serialize, R: 'static> ActionHandle<F, ((A,), (I,), R)>
where
    F: AsyncFn(&A, I) -> laravel::Result<R>,
{
    /// Claims a resource action with input but no target record.
    ///
    /// # Errors
    /// Returns registration, authorization, input mismatch, database or handler errors.
    pub async fn attempt<M: Model + Serialize>(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        input: I,
        request_id: &str,
    ) -> laravel::Result<ActionReceipt> {
        let request = self.request(resource, user, request_id)?;
        self.execute(
            request,
            None,
            serde_json::to_value(&input)?,
            async |started| {
                *started = true;
                (self.handler)(user, input).await
            },
        )
        .await
    }
}

impl<F, A: Authenticatable, R: 'static> ActionHandle<F, ((A,), (), R)>
where
    F: AsyncFn(&A) -> laravel::Result<R>,
{
    /// Claims a resource action without input or a target record.
    ///
    /// # Errors
    /// Returns registration, authorization, database or handler errors.
    pub async fn attempt<M: Model + Serialize>(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        request_id: &str,
    ) -> laravel::Result<ActionReceipt> {
        let request = self.request(resource, user, request_id)?;
        self.execute(request, None, Value::Object(Data::new()), async |started| {
            *started = true;
            (self.handler)(user).await
        })
        .await
    }
}

type Begin = Arc<dyn for<'a> Fn(&'a Context, &'a Data) -> BoxFuture<'a, Claim> + Send + Sync>;

#[derive(Clone)]
pub(super) struct BoundReceipts {
    pub(super) begin: Begin,
    pub(super) result: Method,
}

impl BoundReceipts {
    // The claim must commit before the record lock or any lifecycle transaction starts.
    pub(super) fn wrap(
        method: &mut Method,
        receipts: Option<Self>,
        validated: bool,
        registered: Arc<dyn Fn(&Actions) -> bool + Send + Sync>,
        limit: Option<(Prop<String>, Limit)>,
    ) {
        let execute = Arc::clone(&method.function);
        method.function = Arc::new(move |mut context, arguments| {
            let execute = Arc::clone(&execute);
            let receipts = receipts.clone();
            let registered = registered(&context.panel.shared_actions);
            let limit = limit.clone();
            Box::pin(async move {
                if !registered {
                    return Err(laravel::abort(404));
                }
                if !validated {
                    context = context.with_arguments(arguments.clone());
                }
                if let Some((key, limit)) = limit {
                    rate_limit::attempt(&key.resolve(&context).await?, limit).await??;
                }
                let Some(receipts) = receipts else {
                    if context.arguments().contains_key("requestId") {
                        return Err(laravel::abort(409));
                    }
                    return execute(context, arguments).await;
                };
                let receipt = Arc::default();
                context.receipt = Some(Arc::clone(&receipt));
                let empty = Data::new();
                let input = if validated { &arguments } else { &empty };
                let id = match (receipts.begin)(&context, input).await? {
                    Claim::New(id) => id,
                    Claim::Replay(receipt) => {
                        receipt.replay()?;
                        return Ok(Value::Null.into());
                    }
                };
                let result = RECEIPT_ID
                    .scope(Some(id.clone()), execute(context, arguments))
                    .await;
                let started = lock(&receipt).handler_started;
                let outcome = match &result {
                    Ok(_) => "success",
                    Err(error) if !started && error.is::<InvalidInput>() => "failure",
                    Err(error) => match error.downcast_ref::<ActionStop>() {
                        Some(ActionStop::Halt | ActionStop::Cancel) if started => {
                            return result.map_err(uncertain);
                        }
                        Some(stop) => stop.feedback().0,
                        None => return result.map_err(uncertain),
                    },
                };
                let data = std::mem::take(&mut lock(&receipt).data);
                if outcome != "unknown"
                    && !settle(&id, "unknown", outcome, &data, None)
                        .await
                        .map_err(uncertain)?
                {
                    return Err(ActionStop::Unknown(
                        "Check the result before continuing.".to_owned(),
                    )
                    .into());
                }
                result
            })
        });
    }

    pub(super) fn new<A: Authenticatable, M: Model + Serialize>(
        resource: Arc<Resource<M, A>>,
        guard: Target<A, M>,
        name: String,
    ) -> Self {
        let binding = Arc::new((resource, guard, name));
        let reader = Arc::clone(&binding);
        let result = Method::new(move |context, arguments: Data| {
            let binding = Arc::clone(&reader);
            async move {
                let user = context.request().user::<A>().await?.or_abort(401)?;
                let id = arguments
                    .get("requestId")
                    .and_then(Value::as_str)
                    .or_abort(422)?;
                Attempt::new(&binding.0, &user, binding.1.clone(), &binding.2, id)?
                    .read(None)
                    .await
            }
        });
        let begin: Begin = Arc::new(move |context, data| {
            let binding = Arc::clone(&binding);
            Box::pin(async move {
                let user = context.request().user::<A>().await?.or_abort(401)?;
                let key = if matches!(binding.1, Target::Record(_)) {
                    let subject = context.subject::<M>()?.or_abort(404)?;
                    let key = M::META.key.get(&subject).clone();
                    let state = context.receipt.as_ref().or_abort(500)?;
                    lock(state).target = Some(serde_json::to_value(&key)?);
                    Some(key)
                } else {
                    None
                };
                let id = context
                    .arguments()
                    .get("requestId")
                    .and_then(Value::as_str)
                    .or_abort(422)?;
                Attempt::new(&binding.0, &user, binding.1.clone(), &binding.2, id)?
                    .with_identifier(
                        context
                            .arguments()
                            .get("readIdentifier")
                            .map(|value| value.as_str().unwrap_or_default()),
                    )
                    .claim(key, Value::Object(data.clone()))
                    .await
            })
        });
        Self { begin, result }
    }
}

impl fmt::Debug for BoundReceipts {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("BoundReceipts")
            .finish_non_exhaustive()
    }
}

fn uncertain(error: laravel::Error) -> laravel::Error {
    laravel::report(error);
    ActionStop::Unknown("Check the result before continuing.".to_owned()).into()
}
