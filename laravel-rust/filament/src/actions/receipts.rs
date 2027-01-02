use std::any::Any;
use std::fmt::{self, Write};
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, OnceLock};

use laravel::OrAbort;
use laravel::auth::{Ability, Access, Authenticatable};
use laravel::db::{self, Builder, Transaction, col, values};
use laravel::model::Model;
use laravel::rate_limit::{self, Limit};
use laravel::str::uuid;
use laravel::validation::InvalidInput;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};
use sha2::{Digest, Sha256};

use super::approval::{
    ApprovalRequest, Guarded, Snapshot, approved, direct_outcome, ensure_approved, run_approved,
    run_approved_recordless,
};
use super::files::FileAction;
use super::handle::{HasActions, Signature};
use super::parent_relationship::Parent;
use super::resource_action::ActionAccess;
use super::{Action, ActionFailed, ActionHandle, ActionRecords, Actions, StaleRecord};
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
    static PENDING: Option<Arc<Pending>>;
    static BULK: ();
}

type Scope = Box<dyn Fn() -> laravel::Result<Value> + Send + Sync>;

pub(crate) struct Pending {
    id: OnceLock<String>,
    request_id: Option<String>,
    freshness: Option<(Identity, Scope)>,
    accepted: AtomicBool,
    write_started: AtomicBool,
}

impl Pending {
    pub(super) fn checking_freshness(
        resource: &str,
        action: &str,
        target: &Value,
        approval: Option<&str>,
        scope: Scope,
    ) -> Arc<Self> {
        let identity = Identity {
            resource: Some(resource.to_owned()),
            action: action.to_owned(),
            target: target.clone(),
            approval: approval.map(str::to_owned),
        };
        Self::with_freshness(identity, scope)
    }

    fn with_freshness(identity: Identity, scope: Scope) -> Arc<Self> {
        Arc::new(Self {
            request_id: None,
            freshness: Some((identity, scope)),
            id: OnceLock::new(),
            accepted: AtomicBool::new(false),
            write_started: AtomicBool::new(false),
        })
    }

    pub(super) fn id(&self) -> &str {
        self.id.get_or_init(|| uuid().to_string())
    }

    pub(super) fn request_id(&self) -> &str {
        self.request_id.as_deref().unwrap_or_else(|| self.id())
    }

    pub(super) fn accepted(&self) -> bool {
        self.accepted.load(Ordering::Acquire)
    }

    pub(crate) fn start_write() {
        let _ = PENDING.try_with(|pending| {
            if let Some(pending) = pending {
                pending.write_started.store(true, Ordering::Release);
            }
        });
    }

    pub(super) fn write_started(&self) -> bool {
        self.write_started.load(Ordering::Acquire)
    }

    pub(super) async fn invoke<R: 'static>(
        context: &Context,
        handler: impl Future<Output = laravel::Result<R>>,
        project: impl Fn(&Context, &R),
    ) -> laravel::Result<()> {
        let pending = context.receipt.as_ref().and_then(|receipt| {
            let mut state = lock(receipt);
            state.handler_started = true;
            state.pending.clone()
        });
        let result = Self::run(pending.as_ref(), handler).await?;
        if pending.is_some_and(|pending| pending.freshness.is_none() && !pending.accepted()) {
            project(context, &result);
        }
        Ok(())
    }

    pub(super) async fn bulk<R: 'static>(
        handler: impl Future<Output = laravel::Result<R>>,
    ) -> laravel::Result<R> {
        BULK.scope((), Self::run(None, handler)).await
    }

    pub(super) async fn run<R: 'static>(
        pending: Option<&Arc<Self>>,
        handler: impl Future<Output = laravel::Result<R>>,
    ) -> laravel::Result<R> {
        let error = {
            let result = PENDING.scope(pending.cloned(), handler).await;
            let returned = result
                .as_ref()
                .ok()
                .and_then(|output| (output as &dyn Any).downcast_ref::<ActionReceipt>())
                .filter(|receipt| receipt.outcome == "accepted");
            let accepted = pending.filter(|pending| pending.accepted());
            match (accepted, returned) {
                (None, None) => return result,
                (Some(pending), Some(receipt))
                    if receipt.id == pending.id() && receipt.data.is_empty() =>
                {
                    return result;
                }
                _ => result.err().unwrap_or_else(|| {
                    laravel::Error::msg("return the receipt from Action::accept()")
                }),
            }
        };
        if let Some(pending) = pending.filter(|pending| pending.accepted()) {
            ActionReceipts::unknown(pending.id()).await?;
        }
        Err(error)
    }
}

impl fmt::Debug for Pending {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Pending")
            .field("id", &self.id)
            .finish_non_exhaustive()
    }
}

/// The caller's current view of a durable action attempt.
#[derive(Debug, Serialize, PartialEq)]
pub struct ActionReceipt {
    /// The worker ID inside the accepting handler; the request ID on result reads.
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
        PENDING
            .try_with(|pending| {
                pending
                    .as_ref()
                    .filter(|pending| pending.freshness.is_none() || pending.accepted())
                    .map(|pending| pending.id().to_owned())
            })
            .ok()
            .flatten()
    }

    pub(super) fn replay(&self) -> laravel::Result<()> {
        Err(match self.outcome.as_str() {
            "success" => return Ok(()),
            "accepted" => ActionStop::Accepted(self.id.clone()),
            "halt" => ActionStop::Halt(String::new()),
            "cancel" => ActionStop::Cancel,
            "failure" => ActionStop::Failure(crate::localization::get(
                "filament-actions::action.errors.failure",
            )),
            "partialSuccess" => ActionStop::PartialSuccess(crate::localization::get(
                "filament-actions::action.errors.partial_success",
            )),
            _ => ActionStop::Unknown(crate::localization::get(
                "filament-actions::action.errors.unknown",
            )),
        }
        .into())
    }
}

/// The original request behind accepted work, for a worker to check against current access.
///
/// Types are model table names. Keys are strings, whatever the column type.
#[derive(Debug, PartialEq)]
pub struct ActionReceiptIdentity {
    /// The requester model's table.
    pub requester_type: String,
    /// The requester's authentication identifier.
    pub requester_id: String,
    /// The panel ID, if the action ran in a panel.
    pub panel: Option<String>,
    /// The verified tenant model's table.
    pub tenant_type: Option<String>,
    /// The verified tenant's key.
    pub tenant_id: Option<String>,
    /// The resource slug, or `None` for a standalone file action.
    pub resource: Option<String>,
    pub(super) mount: Option<String>,
    /// The action name.
    pub action: String,
    /// The record key, or `None` for a recordless action.
    pub target: Option<String>,
}

pub(super) fn key_string(value: Value) -> Option<String> {
    match value {
        Value::Null => None,
        Value::String(key) => Some(key),
        key => Some(key.to_string()),
    }
}

pub(super) fn tenant_identity(
    tenant: Option<&str>,
) -> laravel::Result<(Option<String>, Option<String>)> {
    let Some(tenant) = tenant else {
        return Ok((None, None));
    };
    let (table, key): (String, Value) = serde_json::from_str(tenant)?;
    Ok((Some(table), key_string(key)))
}

#[derive(Deserialize)]
struct StoredIdentity {
    #[serde(flatten)]
    identity: Identity,
    scope: StoredScope,
}

#[derive(Deserialize)]
struct StoredScope {
    requester: (String, Value),
    panel: Option<String>,
    tenant: Option<String>,
    mount: Option<String>,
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
        let scope = request_scope(user, A::META.table)?;
        let key = request_key(&scope, &id)?;
        let mut stored = identity.clone();
        stored.insert("scope".to_owned(), scope);
        if !insert(
            &id,
            &key,
            &digest(identity)?,
            &serde_json::to_string(&stored)?,
            "accepted",
        )
        .await?
        {
            return Err(laravel::Error::msg("could not claim background action"));
        }
        Ok(id)
    }

    /// Returns the original requester, scope and target only while work is pending.
    ///
    /// # Errors
    /// Returns database and decoding errors.
    pub async fn accepted_identity(id: &str) -> laravel::Result<Option<ActionReceiptIdentity>> {
        let Some(stored) = table()
            .filter(col("id").eq(id) & col("outcome").eq("accepted"))
            .value::<String>("identity")
            .await?
        else {
            return Ok(None);
        };
        let StoredIdentity { identity, scope } = serde_json::from_str(&stored)?;
        let (tenant_type, tenant_id) = tenant_identity(scope.tenant.as_deref())?;
        Ok(Some(ActionReceiptIdentity {
            requester_type: scope.requester.0,
            requester_id: key_string(scope.requester.1).unwrap_or_default(),
            panel: scope.panel,
            tenant_type,
            tenant_id,
            resource: identity.resource,
            mount: scope.mount,
            action: identity.action,
            target: key_string(identity.target),
        }))
    }

    /// Publishes successful work once. Returns false unless the receipt is accepted.
    ///
    /// # Errors
    /// Returns database errors.
    pub async fn complete(id: &str) -> laravel::Result<bool> {
        Self::complete_with_data(id, &Data::new()).await
    }

    /// Publishes successful work with explicit result values.
    ///
    /// # Errors
    /// Returns database errors.
    pub async fn complete_with_data(id: &str, data: &Data) -> laravel::Result<bool> {
        Self::settle_accepted(id, "success", data).await
    }

    /// Publishes a known failure once.
    ///
    /// # Errors
    /// Returns database errors.
    pub async fn fail(id: &str) -> laravel::Result<bool> {
        Self::fail_with_data(id, &Data::new()).await
    }

    /// Publishes a known failure with explicit result values.
    ///
    /// # Errors
    /// Returns database errors.
    pub async fn fail_with_data(id: &str, data: &Data) -> laravel::Result<bool> {
        Self::settle_accepted(id, "failure", data).await
    }

    /// Publishes a partial result once.
    ///
    /// # Errors
    /// Returns database errors.
    pub async fn partial_success(id: &str) -> laravel::Result<bool> {
        Self::partial_success_with_data(id, &Data::new()).await
    }

    /// Publishes a partial result with explicit result values.
    ///
    /// # Errors
    /// Returns database errors.
    pub async fn partial_success_with_data(id: &str, data: &Data) -> laravel::Result<bool> {
        Self::settle_accepted(id, "partialSuccess", data).await
    }

    /// Marks accepted work uncertain until independently verified.
    ///
    /// # Errors
    /// Returns database errors.
    pub async fn unknown(id: &str) -> laravel::Result<bool> {
        Self::settle_accepted(id, "unknown", &Data::new()).await
    }

    #[doc(hidden)]
    pub async fn settle_accepted(id: &str, outcome: &str, data: &Data) -> laravel::Result<bool> {
        settle(id, "accepted", outcome, data, None).await
    }

    // The write also serializes competing deliveries on SQLite, where FOR UPDATE is a no-op.
    pub(super) async fn lock_accepted(id: &str) -> laravel::Result<bool> {
        Ok(table()
            .filter(col("id").eq(id) & col("outcome").eq("accepted"))
            .update(values! {updated_at: jiff::Timestamp::now()})
            .await?
            == 1)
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
    if outcome != "accepted"
        && (db::default_connection()?.in_transaction() || db::observe_transaction().is_some())
    {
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

pub(super) fn digest(value: impl Serialize) -> laravel::Result<String> {
    let mut value = serde_json::to_value(value)?;
    value.sort_all_objects();
    let mut digest = String::with_capacity(64);
    for byte in Sha256::digest(serde_json::to_vec(&value)?) {
        write!(digest, "{byte:02x}").expect("writing to a string");
    }
    Ok(digest)
}

fn request_scope<A: Authenticatable>(user: &A, requester_table: &str) -> laravel::Result<Value> {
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
    Ok(json!({"requester":[requester_table, requester], "panel":panel, "tenant":tenant}))
}

fn request_key(scope: &Value, request_id: &str) -> laravel::Result<String> {
    // A request ID used under one parent never reads a receipt from another.
    let parents = scope.get("parents");
    if let Some(mount) = scope.get("mount") {
        let identity = (
            &scope["requester"],
            &scope["panel"],
            &scope["tenant"],
            mount,
            request_id,
        );
        return match parents {
            Some(parents) => digest((identity, parents)),
            None => digest(identity),
        };
    }
    let identity = (
        &scope["requester"][0],
        &scope["requester"][1],
        &scope["panel"],
        &scope["tenant"],
        request_id,
    );
    match parents {
        Some(parents) => digest((identity, parents)),
        None => digest(identity),
    }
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
    resource: Option<String>,
    action: String,
    target: Value,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    approval: Option<String>,
}

pub(super) enum Claim {
    New(Arc<Pending>),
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
    request_scope: fn(&A, &str) -> laravel::Result<Value>,
    pub(super) deferred_scope: fn(&A) -> Scope,
    authorize: Box<Authorize<A, M>>,
}

impl<A: Model + Authenticatable, M: 'static> ResultGuard<A, M> {
    pub(super) fn new<Marker: 'static>(
        authorize: impl for<'a> Ability<A, ResultContext<'a, M>, Marker> + 'static,
    ) -> Self {
        Self {
            requester_table: A::META.table,
            request_scope,
            deferred_scope: |user| {
                let user = user.clone();
                Box::new(move || request_scope(&user, A::META.table))
            },
            authorize: Box::new(move |user, context| {
                Box::pin(authorize.check(Some(user), context))
            }),
        }
    }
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
    /// Accepts background work once inside a registered resource handler.
    /// Dispatch the worker with the returned ID and return this receipt.
    ///
    /// # Errors
    /// Returns an error outside a guarded handler, after acceptance or on database failure.
    pub async fn accept() -> laravel::Result<ActionReceipt> {
        let pending = PENDING
            .try_with(Clone::clone)
            .ok()
            .flatten()
            .filter(|pending| !pending.accepted())
            .ok_or_else(|| {
                laravel::Error::msg(if BULK.try_with(|()| ()).is_ok() {
                    "bulk actions can't accept background work"
                } else {
                    "call accept once inside a registered handler with result authorization"
                })
            })?;
        let id = pending.id();
        let accepted = if let Some((identity, scope)) = &pending.freshness {
            let scope = scope()?;
            let key = request_key(&scope, id)?;
            let mut stored = serde_json::to_value(identity)?;
            stored["scope"] = scope;
            let identity = serde_json::to_string(&stored)?;
            insert(id, &key, &digest(&identity)?, &identity, "accepted").await?
        } else {
            table()
                .filter(col("id").eq(id) & col("outcome").eq("unknown") & col("data").is_null())
                .update(values! {outcome: "accepted", updated_at: jiff::Timestamp::now()})
                .await?
                == 1
        };
        if !accepted {
            return Err(laravel::Error::msg(
                "the action receipt was already claimed or resolved",
            ));
        }
        pending.accepted.store(true, Ordering::Release);
        Ok(ActionReceipt {
            id: id.to_owned(),
            outcome: "accepted".to_owned(),
            data: Data::new(),
        })
    }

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
    pub(super) fn pending_receipt<T>(
        &self,
        owner: &impl HasActions<T>,
        access: &S::User,
        target: impl Serialize,
        approval: Option<&str>,
    ) -> laravel::Result<Option<Arc<Pending>>>
    where
        S::User: 'static,
        S::Record: 'static,
    {
        let pending = if !self.is_retryable()
            && self.action.result_guard.is_some()
            && let Some((resource, verify)) = owner.receipt_resource()
        {
            let scope = (self.guard()?.deferred_scope)(access);
            Some(Pending::checking_freshness(
                resource,
                self.action.name(),
                &serde_json::to_value(target)?,
                approval,
                Box::new(move || {
                    verify()?;
                    scope()
                }),
            ))
        } else {
            None
        };
        Ok(pending)
    }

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
            Some(Arc::new(ResultGuard::<S::User, S::Record>::new(authorize)));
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
        let pending = match request.claim(key, input).await? {
            Claim::Replay(receipt) => return Ok(receipt),
            Claim::New(pending) => pending,
        };
        let mut started = false;
        let result = Pending::run(Some(&pending), Box::pin(run(&mut started))).await;
        // Nothing ran when the approval or the record check refused the attempt.
        if !started
            && let Err(error) = &result
            && (error.is::<StaleRecord>() || self.action.approval.is_some())
        {
            settle(pending.id(), "unknown", "failure", &Data::new(), None).await?;
        }
        let result = result?;
        if pending.accepted() {
            return request.read(None).await;
        }
        let data = self
            .action
            .projection::<S::Output>()
            .map_or_else(Data::new, |project| project(&result));
        settle(pending.id(), "unknown", "success", &data, None).await?;
        request.read(None).await
    }
}

#[derive(Clone)]
pub(super) enum Target<A, M> {
    Record(Guard<A, M>),
    Resource(Guard<A, ()>),
}

impl<A, M: Model> Target<A, M> {
    pub(super) fn scope(&self, resource: &Resource<M, A>, user: &A) -> laravel::Result<Value> {
        let mut scope = self.request_scope(resource, user)?;
        // A request ID used under one parent never reads a receipt from another.
        if resource.parent.is_some() {
            scope["parents"] = serde_json::to_value(resource.parent_route_keys())?;
        }
        Ok(scope)
    }

    fn request_scope(&self, resource: &Resource<M, A>, user: &A) -> laravel::Result<Value> {
        match self {
            Self::Resource(guard) => {
                // A recordless action never reaches the scoped model lookup that checks ownership.
                resource.tenant_ownership()?;
                (guard.request_scope)(user, guard.requester_table)
            }
            Self::Record(guard) => (guard.request_scope)(user, guard.requester_table),
        }
    }
}

enum Row<M> {
    Present(Arc<M>),
    Missing(String),
}

pub(super) struct Attempt<'a, A, M: Model> {
    resource: &'a Resource<M, A>,
    user: &'a A,
    guard: Target<A, M>,
    action: &'a str,
    request_id: &'a str,
    request_key: String,
    scope: Value,
    parent: Option<Parent<M>>,
    row: Option<Row<M>>,
    identifier: Option<&'a str>,
    pub(super) api: bool,
    approval: Option<Guarded<A, M>>,
    approval_id: Option<&'a str>,
    approved_input: Option<Data>,
}

/// The JSON Schema pattern of a request ID that [`valid_id`] accepts, which also can't be `.`
/// or `..`.
pub(crate) const REQUEST_ID_PATTERN: &str = "^[A-Za-z0-9._:-]{1,255}$";

pub(super) fn valid_id(request_id: &str) -> bool {
    !matches!(request_id, "." | "..")
        && (1..=255).contains(&request_id.len())
        && request_id
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || b"._:-".contains(&byte))
}

impl<'a, A: Sync + 'static, M: Model + Serialize> Attempt<'a, A, M> {
    /// Claims a retryable create action's receipt for a page or dialog submission, or reads it
    /// when `data` is absent.
    pub(super) async fn create(
        context: &Context,
        identity: &Arc<()>,
        definition: &Action,
        request_id: &str,
        data: Option<Value>,
    ) -> laravel::Result<Claim>
    where
        A: Authenticatable,
    {
        let user = context.request().user::<A>().await?.or_abort(401)?;
        let resource = context.resource_by_identity::<M, A>(identity)?;
        let attempt = Attempt::new(
            &resource,
            &user,
            Target::Resource(definition.guard()?),
            definition.name(),
            request_id,
        )?;
        let parent = resource
            .action_parent()
            .map(|relationship| relationship.bind(context, None))
            .transpose()?;
        if let Some(parent) = &parent {
            (parent.resolve)(&user, false).await?;
        }
        let attempt = attempt.with_parent(parent)?;
        match data {
            Some(data) => attempt.claim(None, data).await,
            None => Ok(Claim::Replay(attempt.read(None).await?)),
        }
    }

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
        let scope = guard.scope(resource, user)?;
        Ok(Self {
            resource,
            user,
            guard,
            action,
            request_id,
            request_key: request_key(&scope, request_id)?,
            scope,
            parent: None,
            row: None,
            identifier: None,
            api: false,
            approval: None,
            approval_id: None,
            approved_input: None,
        })
    }

    pub(super) fn with_parent(mut self, parent: Option<Parent<M>>) -> laravel::Result<Self> {
        if let Some(parent) = parent {
            self.request_key = digest((&self.request_key, &parent.identity))?;
            self.scope["parent"] = Value::String(parent.identity.clone());
            self.parent = Some(parent);
        }
        Ok(self)
    }

    fn with_row(mut self, context: &Context) -> laravel::Result<Self> {
        if let Some(request) = &context.record_action {
            if !matches!(self.guard, Target::Record(_)) {
                return Err(laravel::abort(404));
            }
            // A link key routes to a verified child, but only the child's key identifies
            // the receipt. Without the link there is no model key to recover by.
            let link = context.entry_scope.table_uses_link_keys;
            self.row = Some(match context.subject::<M>()? {
                Some(row) if link || M::META.key.get(&row).to_string() == request.key => {
                    Row::Present(row)
                }
                None if !link && request.result_for.is_some() => Row::Missing(request.key.clone()),
                _ => return Err(laravel::abort(404)),
            });
        }
        Ok(self)
    }

    pub(super) fn with_identifier(mut self, identifier: Option<&'a str>) -> Self {
        self.identifier = identifier;
        self
    }

    // The API checks the approved input here and compares the mapped input under the lock.
    pub(super) fn with_approval(
        mut self,
        approval: Option<Guarded<A, M>>,
        id: Option<&'a str>,
        approved_input: Option<Data>,
    ) -> Self {
        self.approval = approval;
        self.approval_id = id;
        self.approved_input = approved_input;
        self
    }

    async fn authorize(&self, target: &Value, data: Option<&Value>) -> laravel::Result<Option<M>> {
        self.resource.authorize_view_any(self.user).await?;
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
        if let Some(Row::Missing(requested)) = &self.row
            && key.to_string() != *requested
        {
            return Err(laravel::abort(404));
        }
        let record = self
            .resource
            .scoped(self.user, Some(&key))?
            .use_write_connection()
            .find(key)
            .await?;
        match (&self.row, &record) {
            (None, _) | (Some(Row::Missing(_)), None) => {}
            (Some(Row::Present(row)), Some(current))
                if M::META.key.get(current) == M::META.key.get(row)
                    && current.__connection().name() == row.__connection().name() => {}
            _ => return Err(laravel::abort(404)),
        }
        if let Some(record) = &record {
            if let Some(parent) = &self.parent {
                (parent.resolve)(self.user, false)
                    .await?
                    .check(record)
                    .await?;
            }
            self.resource.authorize_view(self.user, record).await?;
        }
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
        self.claim_with_mapping(key, data, async |_| Ok(None)).await
    }

    pub(super) async fn claim_with_mapping(
        &self,
        key: Option<M::Key>,
        data: Value,
        map: impl AsyncFnOnce(Option<M>) -> laravel::Result<Option<Data>>,
    ) -> laravel::Result<Claim> {
        let mut identity = Identity {
            resource: Some(self.resource.slug.clone()),
            action: self.action.to_owned(),
            target: serde_json::to_value(&key)?,
            approval: None,
        };
        let record = self.authorize(&identity.target, Some(&data)).await?;
        if let (Some(required), Some(id)) = (&self.approval, self.approval_id) {
            let input = match &self.approved_input {
                Some(input) => input.clone(),
                None => data.as_object().cloned().or_abort(422)?,
            };
            let snapshot = match &key {
                Some(key) => {
                    Snapshot::single(key.to_string(), input, self.identifier.map(str::to_owned))
                }
                None => Snapshot::recordless(input),
            };
            let check = required.check(
                self.resource,
                self.user,
                id,
                record.as_ref(),
                Some(&snapshot),
            );
            Box::pin(check).await?;
            identity.approval = Some(id.to_owned());
        } else if self.approval_id.is_some() {
            return Err(laravel::abort(409));
        } else if self.approval.is_some() {
            // API input isn't handler data until the authorized mapper has run.
            let input = if self.api {
                None
            } else {
                Some(data.as_object().or_abort(422)?)
            };
            self.check_direct(&identity.target, record.as_ref(), input)
                .await?;
        }
        let present = record.is_some();
        let mapped = map(record).await?;
        let mut stored = serde_json::to_value(&identity)?;
        stored["scope"] = self.scope.clone();
        let stored = serde_json::to_string(&stored)?;
        let request_id = self.request_id.to_owned();
        let fingerprint = if let Some(mapped) = mapped {
            digest((&identity, self.api, data, self.identifier, mapped))?
        } else {
            digest((&identity, self.api, data, self.identifier))?
        };
        if present || identity.target.is_null() {
            // A new attempt needs an unused round. A repeated request ID reads its stored result.
            if let (Some(required), Some(id)) = (&self.approval, &identity.approval)
                && table()
                    .filter(col("request_key").eq(&self.request_key))
                    .count()
                    .await?
                    == 0
            {
                required.available(self.resource, id).await?;
            }
            let id = uuid().to_string();
            if insert(&id, &self.request_key, &fingerprint, &stored, "unknown").await? {
                return Ok(Claim::New(Arc::new(Pending {
                    id: OnceLock::from(id),
                    request_id: Some(request_id),
                    freshness: None,
                    accepted: AtomicBool::new(false),
                    write_started: AtomicBool::new(false),
                })));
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

    async fn check_direct(
        &self,
        target: &Value,
        record: Option<&M>,
        input: Option<&Data>,
    ) -> laravel::Result<()> {
        match &self.approval {
            Some(Guarded::Record(required)) => {
                let Some(record) = record else {
                    // A permitted result for a deleted record has a key but no record or data.
                    let key = key_string(target.clone()).or_abort(404)?;
                    return required
                        .require_direct(self.user, None, Some(&key), input)
                        .await;
                };
                let action = self
                    .resource
                    .actions
                    .definition(self.action)
                    .or_abort(404)?;
                required
                    .direct_record(action, self.resource, self.user, record, input)
                    .await
            }
            Some(Guarded::Recordless(required)) => {
                required.require_direct(self.user, None, None, input).await
            }
            None => Ok(()),
        }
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
        if identity.action != self.action || identity.resource.as_ref() != Some(&self.resource.slug)
        {
            return Err(laravel::abort(404));
        }
        let record = self.authorize(&identity.target, None).await?;
        if let (Some(required), Some(id)) = (&self.approval, identity.approval.as_deref()) {
            Box::pin(required.check(self.resource, self.user, id, record.as_ref(), None)).await?;
        } else if fingerprint.is_none() && self.approval.is_some() {
            self.check_direct(&identity.target, record.as_ref(), None)
                .await?;
        }
        let mut data = Data::new();
        if identity.target.is_null() {
            data = serde_json::from_str(stored.data.as_deref().unwrap_or("{}"))?;
        } else if let (Some(record), Some(saved)) = (record, stored.data) {
            let key = M::META.key.get(&record).clone();
            data = serde_json::from_str(&saved)?;
            if !data.is_empty() {
                let mut lookup = self
                    .resource
                    .find(self.user, key)
                    .use_write_connection()
                    .only(data.keys().map(String::as_str));
                if self.api {
                    lookup = lookup.for_api();
                }
                let visible = lookup.await?;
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
    pub(super) fn request<'a>(
        &'a self,
        resource: &'a Resource<M, A>,
        user: &'a A,
        request_id: &'a str,
    ) -> laravel::Result<Attempt<'a, A, M>> {
        self.require(resource)?;
        Ok(Attempt::new(
            resource,
            user,
            Target::Record(self.guard()?),
            self.action.name(),
            request_id,
        )?
        .with_approval(self.action.approval()?.map(Guarded::Record), None, None))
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

    pub(super) fn bind_receipts(
        &self,
        resource: &Arc<Resource<M, A>>,
    ) -> laravel::Result<Option<BoundReceipts>> {
        let Ok(guard) = self.guard() else {
            return Ok(None);
        };
        Ok(Some(BoundReceipts::new(
            Arc::clone(resource),
            Target::Record(guard),
            self.action.name().to_owned(),
            self.action.approval()?.map(Guarded::Record),
        )))
    }

    // A different read identifier would never match the round, so bind the original.
    async fn approved_identifier(
        &self,
        resource: &Resource<M, A>,
        approval: &ApprovalRequest<'_, A, M>,
    ) -> laravel::Result<Option<String>> {
        let required = self.required()?;
        let rounds = required.review(resource).rounds()?;
        Ok(rounds.snapshot(&approval.id).await?.read_identifier)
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
        self.execute_checked_record(
            request,
            key,
            input,
            false,
            async |_| Ok(None),
            async |_, model| run(model).await,
        )
        .await
    }

    pub(super) async fn execute_checked_record(
        &self,
        request: Attempt<'_, A, M>,
        key: M::Key,
        input: Value,
        lock: bool,
        verify: impl AsyncFnOnce(&M) -> laravel::Result<Option<A>>,
        run: impl AsyncFnOnce(&A, M) -> laravel::Result<R>,
    ) -> laravel::Result<ActionReceipt>
    where
        R: 'static,
    {
        let Attempt {
            resource,
            user,
            identifier,
            approval_id,
            ..
        } = request;
        let approval = request
            .approval
            .clone()
            .and_then(Guarded::record)
            .zip(approval_id);
        self.execute(request, Some(key.clone()), input.clone(), async |started| {
            let handler = async |model, refreshed: Option<A>| {
                ensure_approved(&self.action)?;
                *started = true;
                run(refreshed.as_ref().unwrap_or(user), model).await
            };
            let Some((required, id)) = approval else {
                let mut action = Arc::clone(&self.action);
                if lock {
                    Arc::make_mut(&mut action).requires_record_lock = true;
                }
                let run =
                    resource.with_action_record(user, key, &action, identifier, async |model| {
                        let refreshed = verify(&model).await?;
                        if let Some(required) = self.action.approval::<A, M>()? {
                            required
                                .direct_record(
                                    &self.action,
                                    resource,
                                    refreshed.as_ref().unwrap_or(user),
                                    &model,
                                    Some(input.as_object().or_abort(422)?),
                                )
                                .await?;
                            return approved(&self.action, handler(model, refreshed)).await;
                        }
                        handler(model, refreshed).await
                    });
                return Box::pin(run).await;
            };
            let input = input.as_object().cloned().or_abort(422)?;
            let review = required.review(resource);
            let snapshot = Snapshot::single(
                key.to_string(),
                input.clone(),
                identifier.map(str::to_owned),
            );
            Box::pin(run_approved(
                &self.action,
                &review,
                resource,
                user,
                key,
                id,
                snapshot,
                async |model: &M| {
                    let refreshed = verify(model).await?;
                    if let Some(current) = &refreshed {
                        if review.participant(current)? != review.participant(user)? {
                            return Err(laravel::abort(403));
                        }
                        review
                            .authorize_request(
                                current,
                                Some(model),
                                Some(&M::META.key.get(model).to_string()),
                                &input,
                            )
                            .await?;
                    }
                    Ok((input, refreshed))
                },
                handler,
                direct_outcome,
            ))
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

    /// Claims a request before running the handler with an approved request.
    ///
    /// # Errors
    /// Returns the same errors as [`Self::attempt`] and `run_with_approval()`.
    pub async fn attempt_with_approval(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        key: M::Key,
        input: I,
        request_id: &str,
        approval: &ApprovalRequest<'_, A, M>,
    ) -> laravel::Result<ActionReceipt> {
        let identifier = self.approved_identifier(resource, approval).await?;
        let request = self
            .request(resource, user, request_id)?
            .with_identifier(identifier.as_deref())
            .with_approval(
                Some(Guarded::Record(self.required()?)),
                Some(&approval.id),
                None,
            );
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

    /// Claims a request before running the handler with an approved request.
    ///
    /// # Errors
    /// Returns the same errors as [`Self::attempt`] and `run_with_approval()`.
    pub async fn attempt_with_approval(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        key: M::Key,
        request_id: &str,
        approval: &ApprovalRequest<'_, A, M>,
    ) -> laravel::Result<ActionReceipt> {
        let identifier = self.approved_identifier(resource, approval).await?;
        let request = self
            .request(resource, user, request_id)?
            .with_identifier(identifier.as_deref())
            .with_approval(
                Some(Guarded::Record(self.required()?)),
                Some(&approval.id),
                None,
            );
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
        Ok(Attempt::new(
            resource,
            user,
            Target::Resource(self.guard()?),
            self.action.name(),
            request_id,
        )?
        .with_approval(
            self.action.approval::<A, ()>()?.map(Guarded::Recordless),
            None,
            None,
        ))
    }

    fn approved_request<'a, M: Model + Serialize>(
        &'a self,
        resource: &'a Resource<M, A>,
        user: &'a A,
        request_id: &'a str,
        approval: &'a ApprovalRequest<'_, A>,
    ) -> laravel::Result<Attempt<'a, A, M>> {
        let required = self.action.required_approval::<A, ()>()?;
        Ok(self.request(resource, user, request_id)?.with_approval(
            Some(Guarded::Recordless(required)),
            Some(&approval.id),
            None,
        ))
    }

    // The claim committed first, so the approved write starts outside a transaction.
    async fn run_approved_on<M: Model, T: 'static>(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        approval: &ApprovalRequest<'_, A>,
        snapshot: Snapshot,
        run: impl Future<Output = laravel::Result<T>>,
    ) -> laravel::Result<T> {
        let required = self.action.required_approval::<A, ()>()?;
        let review = required.recordless(Some(resource));
        let run = run_approved_recordless(
            &self.action,
            &review,
            user,
            &approval.id,
            snapshot,
            run,
            direct_outcome,
        );
        Box::pin(run).await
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
        let data = serde_json::to_value(&input)?;
        self.execute(request, None, data.clone(), async |started| {
            if let Some(required) = self.action.approval::<A, ()>()? {
                required
                    .require_direct(user, None, None, Some(data.as_object().or_abort(422)?))
                    .await?;
            }
            *started = true;
            (self.handler)(user, input).await
        })
        .await
    }

    /// Claims a resource action with input before running it with an approved request.
    ///
    /// # Errors
    /// Returns the same errors as [`Self::attempt`] and `run_with_approval()`.
    pub async fn attempt_with_approval<M: Model + Serialize>(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        input: I,
        request_id: &str,
        approval: &ApprovalRequest<'_, A>,
    ) -> laravel::Result<ActionReceipt> {
        let data = serde_json::to_value(&input)?;
        let snapshot = Snapshot::recordless(data.as_object().cloned().or_abort(422)?);
        let request = self.approved_request(resource, user, request_id, approval)?;
        self.execute(request, None, data, async |started| {
            let run = async {
                ensure_approved(&self.action)?;
                *started = true;
                (self.handler)(user, input).await
            };
            self.run_approved_on(resource, user, approval, snapshot, run)
                .await
        })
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
            if let Some(required) = self.action.approval::<A, ()>()? {
                required
                    .require_direct(user, None, None, Some(&Data::new()))
                    .await?;
            }
            *started = true;
            (self.handler)(user).await
        })
        .await
    }

    /// Claims a resource action without input before running it with an approved request.
    ///
    /// # Errors
    /// Returns the same errors as [`Self::attempt`] and `run_with_approval()`.
    pub async fn attempt_with_approval<M: Model + Serialize>(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        request_id: &str,
        approval: &ApprovalRequest<'_, A>,
    ) -> laravel::Result<ActionReceipt> {
        let snapshot = Snapshot::recordless(Data::new());
        let request = self.approved_request(resource, user, request_id, approval)?;
        self.execute(request, None, Value::Object(Data::new()), async |started| {
            let run = async {
                ensure_approved(&self.action)?;
                *started = true;
                (self.handler)(user).await
            };
            self.run_approved_on(resource, user, approval, snapshot, run)
                .await
        })
        .await
    }
}

type Begin = Arc<dyn for<'a> Fn(&'a Context, &'a Data, bool) -> BoxFuture<'a, Claim> + Send + Sync>;

#[derive(Clone)]
pub(super) struct BoundReceipts {
    pub(super) begin: Begin,
    pub(super) result: Method,
    pub(super) record_resource: Option<Arc<str>>,
    approval: bool,
}

impl BoundReceipts {
    async fn authorize_file<M: Model, A: ActionAccess>(
        context: &Context,
        resource: Option<&Resource<M, A>>,
    ) -> laravel::Result<()> {
        let access = A::caller(context).await?.or_abort(401)?;
        ActionRecords {
            resource,
            access: &access,
            context,
        }
        .ownership()?;
        if let Some(resource) = resource {
            resource.authorize_view_any(&access).await?;
        }
        Ok(())
    }

    pub(super) fn file<User: Authenticatable + Model, M: Model, A: ActionAccess>(
        resolve: impl Fn(&Context) -> laravel::Result<Option<Arc<Resource<M, A>>>>
        + Send
        + Sync
        + 'static,
        file: FileAction,
    ) -> Self {
        let resolve = Arc::new(resolve);
        let reader = Arc::clone(&resolve);
        let mounted = file.clone();
        let result = Method::new(move |context, arguments: Data| {
            let resource = reader(&context);
            let file = mounted.clone();
            async move {
                let resource = resource?;
                let user = context.request().user::<User>().await?.or_abort(401)?;
                Self::authorize_file(&context, resource.as_deref()).await?;
                let id = arguments
                    .get("requestId")
                    .and_then(Value::as_str)
                    .or_abort(422)?;
                let mut scope = request_scope(&user, User::META.table)?;
                scope["mount"] = file.mount(&context)?.into();
                let stored = table()
                    .filter(col("request_key").eq(request_key(&scope, id)?))
                    .first::<Stored>()
                    .await?
                    .or_abort(404)?;
                let identity: Identity = serde_json::from_str(&stored.identity)?;
                if identity.action != file.name
                    || identity.resource != file.resource
                    || !identity.target.is_null()
                {
                    return Err(laravel::abort(404));
                }
                Ok(ActionReceipt {
                    id: id.to_owned(),
                    outcome: stored.outcome,
                    data: serde_json::from_str(stored.data.as_deref().unwrap_or("{}"))?,
                })
            }
        });
        let begin: Begin = Arc::new(move |context, _, _| {
            let resource = resolve(context);
            let file = file.clone();
            Box::pin(async move {
                let resource = resource?;
                let user = context.request().user::<User>().await?.or_abort(401)?;
                Self::authorize_file(context, resource.as_deref()).await?;
                let mount = file.mount(context)?;
                Ok(Claim::New(Pending::with_freshness(
                    Identity {
                        resource: file.resource,
                        action: file.name,
                        target: Value::Null,
                        approval: None,
                    },
                    Box::new(move || {
                        let mut scope = request_scope(&user, User::META.table)?;
                        scope["mount"] = mount.clone().into();
                        Ok(scope)
                    }),
                )))
            })
        });
        Self {
            begin,
            result,
            record_resource: None,
            approval: false,
        }
    }

    /// A retryable create dialog's receipts. Its form claims the receipt before saving, so the
    /// dialog only reads results.
    pub(super) fn for_create<A: Authenticatable, M: Model + Serialize>(
        identity: Arc<()>,
        definition: Arc<Action>,
    ) -> Self {
        let result = Method::new(move |context, arguments: Data| {
            let identity = Arc::clone(&identity);
            let definition = Arc::clone(&definition);
            async move {
                let id = arguments
                    .get("requestId")
                    .and_then(Value::as_str)
                    .or_abort(422)?;
                // tenantquery:allow create: Read the scoped action receipt without saving.
                match Attempt::<A, M>::create(&context, &identity, &definition, id, None).await? {
                    Claim::Replay(receipt) => Ok(receipt),
                    Claim::New(_) => unreachable!("reading a receipt never claims one"),
                }
            }
        });
        Self {
            begin: Arc::new(|_, _, _| {
                Box::pin(async { Err(laravel::Error::msg("a create form claims its own receipt")) })
            }),
            result,
            record_resource: None,
            approval: false,
        }
    }

    // The claim must commit before the record lock or any lifecycle transaction starts.
    pub(super) fn wrap(
        method: &mut Method,
        receipts: Option<Self>,
        retryable: bool,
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
                if !retryable && context.arguments().contains_key("requestId") {
                    return Err(laravel::abort(409));
                }
                let Some(receipts) = receipts else {
                    return execute(context, arguments).await;
                };
                let receipt = Arc::default();
                context.receipt = Some(Arc::clone(&receipt));
                let empty = Data::new();
                let input = if validated { &arguments } else { &empty };
                let pending = match (receipts.begin)(&context, input, retryable).await? {
                    Claim::New(pending) => pending,
                    Claim::Replay(receipt) => {
                        receipt.replay()?;
                        return Ok(Value::Null.into());
                    }
                };
                lock(&receipt).pending = Some(Arc::clone(&pending));
                let result = execute(context, arguments).await;
                if pending.accepted() {
                    if let Err(error) = &result
                        && matches!(
                            error.downcast_ref::<ActionStop>(),
                            Some(ActionStop::Accepted(_))
                        )
                    {
                        return result;
                    }
                    ActionReceipts::unknown(pending.id()).await?;
                    return result.map_err(uncertain);
                }
                if !retryable {
                    return result;
                }
                let started = lock(&receipt).handler_started;
                let outcome = match &result {
                    Ok(_) => "success",
                    // Nothing ran when the input or the approval refused the attempt.
                    Err(error)
                        if !started
                            && (error.is::<InvalidInput>()
                                || (receipts.approval && !error.is::<ActionStop>())) =>
                    {
                        "failure"
                    }
                    Err(error) => match error.downcast_ref::<ActionStop>() {
                        Some(ActionStop::Halt(_) | ActionStop::Cancel) if started => {
                            return result.map_err(uncertain);
                        }
                        Some(stop) => stop.feedback().0,
                        None => return result.map_err(uncertain),
                    },
                };
                let data = std::mem::take(&mut lock(&receipt).data);
                if outcome != "unknown"
                    && !settle(pending.id(), "unknown", outcome, &data, None)
                        .await
                        .map_err(reported_unknown)?
                {
                    return Err(ActionStop::Unknown(crate::localization::get(
                        "filament-actions::action.errors.unknown",
                    ))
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
        approval: Option<Guarded<A, M>>,
    ) -> Self {
        let approval_required = approval.is_some();
        let record_resource =
            matches!(guard, Target::Record(_)).then(|| Arc::from(resource.slug.as_str()));
        let binding = Arc::new((resource, guard, name, approval));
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
                    .with_row(&context)?
                    .with_approval(binding.3.clone(), None, None)
                    .read(None)
                    .await
            }
        });
        let begin: Begin = Arc::new(move |context, data, retryable| {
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
                let approval = context
                    .arguments()
                    .get("approvalId")
                    .and_then(Value::as_str);
                if !retryable {
                    let owner = Arc::clone(&binding);
                    return Ok(Claim::New(Pending::checking_freshness(
                        &binding.0.slug,
                        &binding.2,
                        &serde_json::to_value(key)?,
                        approval,
                        Box::new(move || owner.1.scope(&owner.0, &user)),
                    )));
                }
                let id = context
                    .arguments()
                    .get("requestId")
                    .and_then(Value::as_str)
                    .or_abort(422)?;
                Attempt::new(&binding.0, &user, binding.1.clone(), &binding.2, id)?
                    .with_row(context)?
                    .with_identifier(
                        context
                            .arguments()
                            .get("readIdentifier")
                            .map(|value| value.as_str().unwrap_or_default()),
                    )
                    .with_approval(binding.3.clone(), approval, None)
                    .claim(key, Value::Object(data.clone()))
                    .await
            })
        });
        Self {
            begin,
            result,
            record_resource,
            approval: approval_required,
        }
    }
}

impl fmt::Debug for BoundReceipts {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("BoundReceipts")
            .finish_non_exhaustive()
    }
}

pub(super) fn uncertain(error: laravel::Error) -> laravel::Error {
    // In debug mode, an unexpected error fails the request and leaves the receipt unknown, even
    // where production would settle a rolled-back write as a failure.
    if ActionFailed::surfaces(&error) {
        return error;
    }
    reported_unknown(error)
}

/// Reports `error` and leaves the outcome unknown, even in debug mode, such as when settling the
/// receipt fails after the write committed.
fn reported_unknown(error: laravel::Error) -> laravel::Error {
    laravel::report(error);
    ActionStop::Unknown(crate::localization::get(
        "filament-actions::action.errors.unknown",
    ))
    .into()
}
