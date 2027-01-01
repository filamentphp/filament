use std::any::{Any, type_name};
use std::cell::Cell;
use std::collections::BTreeSet;
use std::fmt;
use std::future::IntoFuture;
use std::ptr;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Ability, Access, Authenticatable};
use laravel::db::{self, Builder, Transaction, col, values};
use laravel::model::Model;
use laravel::str::{Uuid, uuid};
use laravel::time::Timestamp;
use laravel::validation::InvalidInput;
use serde::de::{DeserializeOwned, IgnoredAny};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};

use super::handle::{HasActions, UiHandler};
use super::parent_relationship::Parent;
use super::receipts::Pending;
use super::receipts::digest;
use super::reviewer::{self, Apply};
use super::{
    Action, ActionFailed, ActionHandle, ActionReceipt, ActionReceipts, Actions, BulkResult,
    BulkStatus,
};
use crate::collaboration::audience::logical_database;
use crate::context::ActionStop;
use crate::forms::{BoxFuture, CallbackFuture};
use crate::history::{Actor, Change};
use crate::models;
use crate::notifications::Notification;
use crate::panel::CurrentPanel;
use crate::panel::tenancy::Verified;
use crate::props::Prop;
use crate::resources::{RecordCheck, RecordSelection, Resource};
use crate::schemas::{Method, MethodResponse};
use crate::subject::Instance;
use crate::{Context, Panel};

type Data = Map<String, Value>;
type Authorize<A, M> =
    dyn for<'a> Fn(&'a A, ApprovalContext<'a, M>) -> BoxFuture<'a, Access> + Send + Sync;
type Condition<A, M> = dyn Fn(&A, ApprovalContext<'_, M>) -> bool + Send + Sync;
type CheckParent<A, M> = dyn for<'a> Fn(&'a A, &'a M, bool) -> BoxFuture<'a, ()> + Send + Sync;
type Serializer<I> = dyn Fn(&I) -> laravel::Result<Data> + Send + Sync;
// The stored participant identity, and the actor record history attributes the user's writes to.
type Participant<A> = fn(&A) -> laravel::Result<(String, Option<Actor>)>;

const REQUEST_APPROVAL: &str = "filament-actions::approval.errors.required";
const UNAVAILABLE: &str = "filament-actions::approval.errors.unavailable";
const SELF_REVIEW: &str = "filament-actions::approval.errors.self_review";

// Only these conflicts carry a public reason for refusing an API action.
#[derive(Debug)]
pub(super) struct ApprovalConflict(&'static str);

impl fmt::Display for ApprovalConflict {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str(&crate::localization::get(self.0))
    }
}

impl std::error::Error for ApprovalConflict {}

pub(super) fn conflict(message: &'static str) -> laravel::Error {
    laravel::Error::new(409, ApprovalConflict(message))
}

tokio::task_local! {
    // The registered action whose approval was checked inside the current write.
    static APPROVED: Approved;
}

// One checked approval lets one handler start. The first guard takes it.
struct Approved {
    action: usize,
    used: Cell<bool>,
}

pub(super) fn approved<F: Future>(action: &Action, run: F) -> impl Future<Output = F::Output> {
    let approved = Approved {
        action: ptr::from_ref(action).addr(),
        used: Cell::new(false),
    };
    APPROVED.scope(approved, run)
}

tokio::task_local! {
    // The agent whose delegated task makes the requests on the requester's behalf.
    static AGENT: &'static str;
}

pub(super) fn on_behalf_of<F: IntoFuture>(
    agent: &'static str,
    run: F,
) -> impl Future<Output = F::Output> {
    AGENT.scope(agent, run.into_future())
}

/// The rules for requesting and deciding a review before an action runs.
pub struct Approval<A, M = ()> {
    name: Option<String>,
    action: Option<Arc<str>>,
    parent: Option<(String, Arc<CheckParent<A, M>>)>,
    shared_panels: BTreeSet<String>,
    authorize_request: Option<Arc<Authorize<A, M>>>,
    authorize_decision: Option<Arc<Authorize<A, M>>>,
    authorize_view: Option<Arc<Authorize<A, M>>>,
    authorize_direct_run: Option<Arc<Authorize<A, M>>>,
    required_when: Option<Arc<Condition<A, M>>>,
    applied_by_reviewer: bool,
    published: Option<fn(&M) -> laravel::Result<Value>>,
    reviewable_inputs: Vec<String>,
}

impl<A, M> Approval<A, M> {
    /// Starts an approval for a shared action.
    #[must_use]
    pub fn new() -> Self {
        Self {
            name: None,
            action: None,
            parent: None,
            shared_panels: BTreeSet::new(),
            authorize_request: None,
            authorize_decision: None,
            authorize_view: None,
            authorize_direct_run: None,
            required_when: None,
            applied_by_reviewer: false,
            published: None,
            reviewable_inputs: Vec::new(),
        }
    }

    /// Starts a standalone review with a unique name.
    #[must_use]
    pub fn named(name: impl Into<String>) -> Self {
        Self {
            name: Some(name.into()),
            ..Self::new()
        }
    }

    /// Shares reviews with panels that declare the same set of panel IDs.
    /// Requesters still revise and run their requests in the originating panel.
    #[must_use]
    pub fn shared_across_panels(
        mut self,
        panels: impl IntoIterator<Item = impl Into<String>>,
    ) -> Self {
        self.shared_panels = panels.into_iter().map(Into::into).collect();
        self
    }

    /// Keeps requests in the panel that made them.
    #[must_use]
    pub fn without_shared_panels(mut self) -> Self {
        self.shared_panels.clear();
        self
    }

    /// Checks who may request a review of each target. Without it, nobody can.
    #[must_use]
    pub fn authorize_request_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, ApprovalContext<'a, M>, Marker> + 'static,
    ) -> Self
    where
        A: Sync,
        M: Sync,
    {
        self.authorize_request = Some(Arc::new(move |user, context| {
            Box::pin(authorize.check(Some(user), context))
        }));
        self
    }

    /// Checks who may decide on each target. Without it, nobody can.
    #[must_use]
    pub fn authorize_decision_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, ApprovalContext<'a, M>, Marker> + 'static,
    ) -> Self
    where
        A: Sync,
        M: Sync,
    {
        self.authorize_decision = Some(Arc::new(move |user, context| {
            Box::pin(authorize.check(Some(user), context))
        }));
        self
    }

    /// Lets additional viewers read requests without granting decision rights.
    #[must_use]
    pub fn authorize_view_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, ApprovalContext<'a, M>, Marker> + 'static,
    ) -> Self
    where
        A: Sync,
        M: Sync,
    {
        self.authorize_view = Some(Arc::new(move |user, context| {
            Box::pin(authorize.check(Some(user), context))
        }));
        self
    }

    /// Removes the rule granting additional viewers access to requests.
    #[must_use]
    pub fn without_authorize_view_using(mut self) -> Self {
        self.authorize_view = None;
        self
    }

    /// Allows a run without a request. Supplied approvals are always checked.
    /// The context has empty `data` because result lookups have no submitted input.
    #[must_use]
    pub fn authorize_direct_run_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, ApprovalContext<'a, M>, Marker> + 'static,
    ) -> Self
    where
        A: Sync,
        M: Sync,
    {
        self.authorize_direct_run = Some(Arc::new(move |user, context| {
            Box::pin(authorize.check(Some(user), context))
        }));
        self
    }

    /// Requires approval even for users previously allowed to run directly.
    #[must_use]
    pub fn without_authorize_direct_run_using(mut self) -> Self {
        self.authorize_direct_run = None;
        self
    }

    /// Requires review of submitted input even when the caller may otherwise run directly.
    #[must_use]
    pub fn required_when(
        mut self,
        condition: impl Fn(&A, ApprovalContext<'_, M>) -> bool + Send + Sync + 'static,
    ) -> Self {
        self.required_when = Some(Arc::new(condition));
        self
    }

    /// Removes the input condition without changing direct-run permission.
    #[must_use]
    pub fn without_required_when(mut self) -> Self {
        self.required_when = None;
        self
    }

    /// Lets a reviewer edit and apply a single record's changes in one decision.
    #[must_use]
    pub fn applied_by_reviewer(mut self, enabled: bool) -> Self {
        self.applied_by_reviewer = enabled;
        self
    }

    /// Shows reviewers these inputs when they don't match a resource attribute.
    #[must_use]
    pub fn reviewable_inputs(
        mut self,
        inputs: impl IntoIterator<Item = impl Into<String>>,
    ) -> Self {
        self.reviewable_inputs = inputs.into_iter().map(Into::into).collect();
        self
    }
}

impl<A: Authenticatable + Model, M: Send + Sync + 'static> Approval<A, M> {
    /// Records a standalone request for the subject `key` and the proposed input.
    pub fn request<'a>(
        &'a self,
        user: &'a A,
        key: impl fmt::Display,
        input: impl Serialize,
    ) -> RequestApproval<'a, 'static, A, M> {
        let target = key.to_string();
        let input = to_object(&input);
        RequestApproval::new(move |previous, identifier| {
            Box::pin(async move {
                let review = self.review(participant::<A>, None, None);
                let snapshot = Snapshot::single(target, input?, identifier);
                let id = review.request(user, snapshot, previous.as_deref()).await?;
                Ok(review.find(id))
            })
        })
    }

    /// Looks up a request by its ID for a later decision.
    #[must_use]
    pub fn find(&self, id: impl Into<String>) -> ApprovalRequest<'static, A, M> {
        self.review(participant::<A>, None, None).find(id.into())
    }
}

impl<A, M> Approval<A, M> {
    fn review<'r>(
        &self,
        participant: Participant<A>,
        owner: Option<&'r dyn Owner<A>>,
        records: Option<&'r dyn Records<A, M>>,
    ) -> Review<'r, A, M> {
        Review {
            approval: self.clone(),
            participant,
            owner,
            records,
            recovery: false,
            prepare_before_read_check: false,
        }
    }
}

impl<A, M> Default for Approval<A, M> {
    fn default() -> Self {
        Self::new()
    }
}

impl<A, M> Clone for Approval<A, M> {
    fn clone(&self) -> Self {
        Self {
            name: self.name.clone(),
            action: self.action.clone(),
            parent: self.parent.clone(),
            shared_panels: self.shared_panels.clone(),
            authorize_request: self.authorize_request.clone(),
            authorize_decision: self.authorize_decision.clone(),
            authorize_view: self.authorize_view.clone(),
            authorize_direct_run: self.authorize_direct_run.clone(),
            required_when: self.required_when.clone(),
            applied_by_reviewer: self.applied_by_reviewer,
            published: self.published,
            reviewable_inputs: self.reviewable_inputs.clone(),
        }
    }
}

impl<A, M> fmt::Debug for Approval<A, M> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Approval")
            .field("name", &self.name)
            .field("action", &self.action)
            .field("shared_panels", &self.shared_panels)
            .field("reviewable_inputs", &self.reviewable_inputs)
            .finish_non_exhaustive()
    }
}

/// The target and input an approval callback checks.
#[derive(Debug)]
pub struct ApprovalContext<'a, M = ()> {
    /// The scoped record, absent for a standalone review.
    pub record: Option<&'a M>,
    /// The target's key as a string.
    pub key: Option<&'a str>,
    /// The proposed input. For reviewer-applied requests, this is empty when checking
    /// visibility and contains only the changed fields when requesting approval.
    pub data: &'a Map<String, Value>,
}

/// Creates the optional approval table in an application migration.
#[derive(Debug)]
pub struct ApprovalRounds;

impl ApprovalRounds {
    /// Creates the table that stores every approval round.
    ///
    /// # Errors
    /// Returns migration errors.
    pub async fn migrate(transaction: &mut Transaction<'_>) -> laravel::Result<()> {
        transaction
            .schema()
            .create("filament_approval_rounds", |table| {
                table.string("id").primary();
                table.char("scope");
                table.string("origin").nullable();
                table.string("target").nullable();
                table.string("previous_id").nullable();
                table.text("requester");
                table.text("agent").nullable();
                table.long_text("snapshot");
                table.long_text("reviewed").nullable();
                table.timestamp("requested_at");
                table.timestamp("superseded_at").nullable();
                table.text("reviewer").nullable();
                table.string("decision").nullable();
                table.timestamp("decided_at").nullable();
                table.text("explanation").nullable();
                table.string("outcome").nullable();
                table.index(["scope", "target", "requested_at"]);
            })
            .await
    }
}

/// Where a request stands.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum ApprovalStatus {
    /// Nobody has decided it yet.
    Pending,
    /// A reviewer approved it.
    Approved,
    /// A reviewer rejected it.
    Rejected,
    /// A reviewer asked for a revised request.
    ChangesRequested,
}

/// A request's status and the reviewer's decision.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct ApprovalDecision {
    /// Where the request stands.
    pub status: ApprovalStatus,
    /// The requester's authentication ID when they made the request.
    pub requester_id: String,
    /// The reviewer's authentication ID when they decided, or `None` while pending.
    pub reviewer_id: Option<String>,
    /// The reviewer's explanation, if any.
    pub explanation: Option<String>,
    /// When the reviewer decided, or `None` while pending.
    pub decided_at: Option<Timestamp>,
    /// Whether a later round replaced this one. It keeps its decision but can't authorize a run.
    pub superseded: bool,
}

/// A recorded round that a reviewer decides and the requester runs.
pub struct ApprovalRequest<'a, A, M = ()> {
    /// The server-issued ID to keep for a later decision or run.
    pub id: String,
    // Only a timeline run rechecks the registered action's UI guards under the record lock.
    pub(super) timeline: Option<&'a Context>,
    approval: Approval<A, M>,
    participant: Participant<A>,
    owner: Option<&'a dyn Owner<A>>,
    records: Option<&'a dyn Records<A, M>>,
}

impl<'a, A: Sync, M: Send + Sync + 'static> ApprovalRequest<'a, A, M> {
    /// Approves the request as `reviewer`. Only the first decision counts.
    pub fn approve<'b>(&'b self, reviewer: &'b A) -> DecideApproval<'b> {
        self.decide(reviewer, "approved")
    }

    /// Rejects the request as `reviewer`.
    pub fn reject<'b>(&'b self, reviewer: &'b A) -> DecideApproval<'b> {
        self.decide(reviewer, "rejected")
    }

    /// Asks the requester for a revised request.
    pub fn request_changes<'b>(&'b self, reviewer: &'b A) -> DecideApproval<'b> {
        self.decide(reviewer, "changesRequested")
    }

    /// Returns the input `reviewer` may see.
    ///
    /// # Errors
    /// Returns decision authorization, lookup and database errors.
    pub async fn input(&self, reviewer: &A) -> laravel::Result<Map<String, Value>> {
        self.review().input(reviewer, &self.id).await
    }

    /// Returns the request's status and decision to an authorized viewer.
    ///
    /// # Errors
    /// Returns the same errors as [`Self::input`].
    pub async fn decision(&self, user: &A) -> laravel::Result<ApprovalDecision> {
        self.review().decision(user, &self.id).await
    }

    fn decide<'b>(&'b self, reviewer: &'b A, decision: &'static str) -> DecideApproval<'b> {
        DecideApproval {
            execute: Box::new(move |explanation| {
                Box::pin(async move {
                    self.review()
                        .decide(reviewer, &self.id, decision, explanation.as_deref(), None)
                        .await
                })
            }),
            explanation: None,
        }
    }

    fn review(&self) -> Review<'a, A, M> {
        self.approval
            .review(self.participant, self.owner, self.records)
    }
}

impl<A, M> fmt::Debug for ApprovalRequest<'_, A, M> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ApprovalRequest")
            .field("id", &self.id)
            .finish_non_exhaustive()
    }
}

/// A pending decision. Await it to record the decision.
#[must_use = "the decision is recorded only when awaited"]
pub struct DecideApproval<'a> {
    execute: Box<dyn FnOnce(Option<String>) -> BoxFuture<'a, ()> + Send + 'a>,
    explanation: Option<String>,
}

impl DecideApproval<'_> {
    /// Stores an explanation with the decision.
    pub fn explanation(mut self, explanation: impl Into<String>) -> Self {
        self.explanation = Some(explanation.into());
        self
    }
}

impl fmt::Debug for DecideApproval<'_> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("DecideApproval")
            .field("explanation", &self.explanation)
            .finish_non_exhaustive()
    }
}

impl<'a> IntoFuture for DecideApproval<'a> {
    type Output = laravel::Result<()>;
    type IntoFuture = BoxFuture<'a, ()>;

    fn into_future(self) -> Self::IntoFuture {
        (self.execute)(self.explanation)
    }
}

type Execute<'a, 'r, A, M> = Box<
    dyn FnOnce(Option<String>, Option<String>) -> BoxFuture<'a, ApprovalRequest<'r, A, M>>
        + Send
        + 'a,
>;

/// A pending request for approval. Await it to record a new round.
#[must_use = "the request is recorded only when awaited"]
pub struct RequestApproval<'a, 'r, A, M, const BULK: bool = false> {
    execute: Execute<'a, 'r, A, M>,
    previous: Option<String>,
    read_identifier: Option<String>,
}

impl<'a, 'r, A, M, const BULK: bool> RequestApproval<'a, 'r, A, M, BULK> {
    fn new(
        execute: impl FnOnce(Option<String>, Option<String>) -> BoxFuture<'a, ApprovalRequest<'r, A, M>>
        + Send
        + 'a,
    ) -> Self {
        Self {
            execute: Box::new(execute),
            previous: None,
            read_identifier: None,
        }
    }

    /// Starts a new round that supersedes the original requester's earlier one.
    pub fn previous(mut self, previous: &ApprovalRequest<'_, A, M>) -> Self {
        self.previous = Some(previous.id.clone());
        self
    }
}

impl<A, M> RequestApproval<'_, '_, A, M> {
    /// Binds the request to the record's current read identifier.
    pub fn read_identifier(mut self, identifier: impl Into<String>) -> Self {
        self.read_identifier = Some(identifier.into());
        self
    }
}

impl<A, M, const BULK: bool> fmt::Debug for RequestApproval<'_, '_, A, M, BULK> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("RequestApproval")
            .field("previous", &self.previous)
            .finish_non_exhaustive()
    }
}

impl<'a, 'r, A, M, const BULK: bool> IntoFuture for RequestApproval<'a, 'r, A, M, BULK> {
    type Output = laravel::Result<ApprovalRequest<'r, A, M>>;
    type IntoFuture = BoxFuture<'a, ApprovalRequest<'r, A, M>>;

    fn into_future(self) -> Self::IntoFuture {
        (self.execute)(self.previous, self.read_identifier)
    }
}

#[derive(Debug)]
pub(crate) struct ApprovalConfig {
    rules: Instance,
    registration: Arc<str>,
    pub(crate) direct: bool,
    pub(crate) conditional: bool,
    pub(super) shared_panels: BTreeSet<String>,
    fields: Option<reviewer::Fields>,
}

// The registered approval of an action.
pub(super) struct Required<A, M> {
    approval: Approval<A, M>,
    participant: Participant<A>,
    pub(super) participant_name: super::approvals::ParticipantName,
    serialize: Option<Instance>,
    // Runs the approved snapshot from a timeline, with the registered definition.
    runner: Option<Instance>,
}

impl<A: 'static, M: Model> Required<A, M> {
    pub(super) fn for_parent(self: Arc<Self>, parent: Option<Parent<M>>) -> Arc<Self> {
        if let Some(parent) = parent {
            let mut approval = self.approval.clone();
            approval.parent = Some((
                parent.identity,
                Arc::new(move |access, model, lock| {
                    let membership = (parent.resolve)(access, lock);
                    Box::pin(async move { membership.await?.check(model).await })
                }),
            ));
            return Arc::new(Self {
                approval,
                participant: self.participant,
                participant_name: self.participant_name,
                serialize: self.serialize.clone(),
                runner: self.runner.clone(),
            });
        }
        self
    }

    pub(super) async fn direct_record(
        &self,
        action: &Action,
        resource: &Resource<M, A>,
        user: &A,
        model: &M,
        data: Option<&Data>,
    ) -> laravel::Result<()> {
        self.require_direct(
            user,
            Some(model),
            Some(&M::META.key.get(model).to_string()),
            data,
        )
        .await?;
        resource.authorize_view_any(user).await?;
        resource.authorize_view(user, model).await?;
        if let Some(fields) = action.review_fields() {
            let published = self.approval.published.or_abort(409)?(model)?;
            reviewer::select(
                fields,
                resource.review_values(user, model, &published).await?,
            )?;
        }
        action.check_review_fields(data)
    }

    pub(super) fn apply(&self) -> Option<&Apply<A, M>> {
        Some(&**self.runner.as_ref()?.downcast_ref::<Box<Apply<A, M>>>()?)
    }

    pub(super) fn runner(&self) -> Option<&Runner<A, M>> {
        let runner = self.runner.as_ref()?;
        Some(&**runner.downcast_ref::<Box<Runner<A, M>>>()?)
    }
}

pub(super) fn erase_runner<A: 'static, M: Model>(runner: Box<Runner<A, M>>) -> Instance {
    Arc::new(runner)
}

// Runs a registered record action with an approved request and the snapshot's input.
pub(super) type Runner<A, M> = dyn for<'a> Fn(
        &'a Arc<Action>,
        &'a Resource<M, A>,
        &'a A,
        &'a str,
        Data,
        &'a ApprovalRequest<'a, A, M>,
    ) -> BoxFuture<'a, ()>
    + Send
    + Sync;

impl<A, M> Required<A, M> {
    pub(super) fn reviewer_applies(&self) -> bool {
        self.approval.applied_by_reviewer
    }

    pub(super) fn has_direct_rule(&self) -> bool {
        self.approval.authorize_direct_run.is_some()
    }

    pub(super) fn has_input_condition(&self) -> bool {
        self.approval.required_when.is_some()
    }

    pub(super) async fn direct(
        &self,
        user: &A,
        record: Option<&M>,
        key: Option<&str>,
    ) -> laravel::Result<bool> {
        let Some(callback) = &self.approval.authorize_direct_run else {
            return Ok(false);
        };
        Ok(callback(
            user,
            ApprovalContext {
                record,
                key,
                data: &Data::new(),
            },
        )
        .await?
        .allowed())
    }

    pub(super) async fn can_submit_directly(
        &self,
        user: &A,
        record: Option<&M>,
        key: Option<&str>,
        data: Option<&Data>,
    ) -> laravel::Result<bool> {
        if !self.direct(user, record, key).await? {
            return Ok(false);
        }
        // Receipt lookups have no submission, distinct from a submission without fields.
        Ok(!data.is_some_and(|data| self.requires_review(user, record, key, data)))
    }

    pub(super) fn requires_review(
        &self,
        user: &A,
        record: Option<&M>,
        key: Option<&str>,
        data: &Data,
    ) -> bool {
        self.approval
            .required_when
            .as_ref()
            .is_some_and(|condition| condition(user, ApprovalContext { record, key, data }))
    }

    pub(super) async fn require_direct(
        &self,
        user: &A,
        record: Option<&M>,
        key: Option<&str>,
        data: Option<&Data>,
    ) -> laravel::Result<()> {
        if self.can_submit_directly(user, record, key, data).await? {
            Ok(())
        } else {
            Err(request_approval_first())
        }
    }

    pub(super) fn review<'r, R: Owner<A> + Records<A, M>>(
        &self,
        resource: &'r R,
    ) -> Review<'r, A, M> {
        self.approval
            .review(self.participant, Some(resource), Some(resource))
    }

    // A recordless action has no target to resolve, only the resource it's registered on.
    pub(super) fn recordless<'r>(&self, owner: Option<&'r dyn Owner<A>>) -> Review<'r, A, M> {
        self.approval.review(self.participant, owner, None)
    }

    // Converts the handler's input to the values the round stores.
    pub(super) fn input<I: 'static>(&self, input: &I) -> laravel::Result<Data> {
        match self
            .serialize
            .as_ref()
            .and_then(|serialize| serialize.downcast_ref::<Box<Serializer<I>>>())
        {
            Some(serialize) => serialize(input),
            None => Ok(Data::new()),
        }
    }
}

impl Action {
    pub(super) fn review_fields(&self) -> Option<&[String]> {
        Some(&self.approval.as_ref()?.fields.as_ref()?.names)
    }

    pub(super) fn check_review_fields(&self, data: Option<&Data>) -> laravel::Result<()> {
        if let Some((fields, data)) = self.review_fields().zip(data)
            && data.keys().any(|name| !fields.contains(name))
        {
            return Err(laravel::abort(422));
        }
        Ok(())
    }

    pub(super) fn required_approval<A: 'static, M: 'static>(
        &self,
    ) -> laravel::Result<Arc<Required<A, M>>> {
        self.approval::<A, M>()?.ok_or_else(|| laravel::abort(409))
    }

    pub(super) fn approval<A: 'static, M: 'static>(
        &self,
    ) -> laravel::Result<Option<Arc<Required<A, M>>>> {
        self.approval
            .clone()
            .map(|approval| {
                approval
                    .rules
                    .clone()
                    .downcast()
                    .map_err(|_| laravel::Error::msg("the approval does not match this action"))
            })
            .transpose()
    }
}

/// Returns `409` unless this action's approval was checked inside the current write and no
/// handler has started with it yet. A handler that runs the same action again needs another.
pub(super) fn ensure_approved(action: &Action) -> laravel::Result<()> {
    let current = ptr::from_ref(action).addr();
    let take = |approved: &Approved| approved.action == current && !approved.used.replace(true);
    if action.approval.is_none() || APPROVED.try_with(take) == Ok(true) {
        Ok(())
    } else {
        Err(request_approval_first())
    }
}

pub(super) fn request_approval_first() -> laravel::Error {
    conflict(REQUEST_APPROVAL)
}

impl<F, A: Authenticatable + Model, M: Model + Serialize, I, R: Send + 'static>
    ActionHandle<F, ((A, M), (I,), R)>
where
    F: for<'u> UiHandler<'u, A, (M,), (I,), I, R> + Send + Sync + 'static,
    I: Serialize + DeserializeOwned + Send + 'static,
{
    /// Requires an approved request before each run, unless direct execution is authorized.
    ///
    /// # Panics
    /// Panics for a named approval or a reviewer-applied action without a fixed field schema.
    #[must_use]
    pub fn requires_approval(mut self, mut approval: Approval<A, M>) -> Self {
        let serialize: Box<Serializer<I>> = Box::new(to_object);
        let handler = Arc::clone(&self.handler);
        if approval.applied_by_reviewer {
            approval.published = Some(reviewer::published::<M>);
            let apply: Box<Apply<A, M>> = Box::new(move |user, model, data| {
                let handler = Arc::clone(&handler);
                Box::pin(async move {
                    let input: I = serde_json::from_value(Value::Object(data))?;
                    handler
                        .invoke(user, (model,), input)
                        .await
                        .map(|result| direct_outcome(&result))
                })
            });
            set_approval(
                &mut self.action,
                approval,
                Some(Arc::new(serialize)),
                Some(Arc::new(apply)),
            );
            return self;
        }
        let runner: Box<Runner<A, M>> =
            Box::new(move |action, resource, user, key, data, approval| {
                let handle = Self::from_parts(Arc::clone(action), Arc::clone(&handler));
                Box::pin(async move {
                    let key = parse_key::<M>(key)?;
                    let input: I = serde_json::from_value(Value::Object(data.clone()))?;
                    let run = async |model| handle.handler.invoke(user, (model,), input).await;
                    let run = handle.run_approved_record(resource, user, key, data, approval, run);
                    Box::pin(run).await.map(drop)
                })
            });
        self.with_approval(approval, Some(Arc::new(serialize)), runner)
    }
}

impl<F, A: Authenticatable + Model, M: Model + Serialize, R: Send + 'static>
    ActionHandle<F, ((A, M), (), R)>
where
    F: for<'u> UiHandler<'u, A, (M,), (), IgnoredAny, R> + Send + Sync + 'static,
{
    /// Requires an approved request before each run. The reviewer's decision doesn't run it.
    ///
    /// # Panics
    /// Panics when the approval has a name from `Approval::named()`.
    #[must_use]
    pub fn requires_approval(self, approval: Approval<A, M>) -> Self {
        let handler = Arc::clone(&self.handler);
        let runner: Box<Runner<A, M>> =
            Box::new(move |action, resource, user, key, data, approval| {
                let handle = Self::from_parts(Arc::clone(action), Arc::clone(&handler));
                Box::pin(async move {
                    let key = parse_key::<M>(key)?;
                    let run = async |model| handle.handler.invoke(user, (model,), IgnoredAny).await;
                    let run = handle.run_approved_record(resource, user, key, data, approval, run);
                    Box::pin(run).await.map(drop)
                })
            });
        self.with_approval(approval, None, runner)
    }
}

impl<F, A: Authenticatable + Model, M: Model, Input, R> ActionHandle<F, ((A, M), Input, R)> {
    /// Removes the approval requirement.
    #[must_use]
    pub fn without_approval(mut self) -> Self {
        Arc::make_mut(&mut self.action).approval = None;
        self
    }

    fn with_approval(
        mut self,
        approval: Approval<A, M>,
        serialize: Option<Instance>,
        runner: Box<Runner<A, M>>,
    ) -> Self {
        set_approval(
            &mut self.action,
            approval,
            serialize,
            Some(erase_runner(runner)),
        );
        self
    }
}

impl<F, A: Authenticatable, M: Model, Input, R> ActionHandle<F, ((A, M), Input, R)> {
    /// Looks up a request for this registered action by its ID.
    ///
    /// # Errors
    /// Returns an error when the action isn't registered here or doesn't require approval.
    pub fn find_approval<'a>(
        &self,
        resource: &'a Resource<M, A>,
        id: impl Into<String>,
    ) -> laravel::Result<ApprovalRequest<'a, A, M>> {
        find_on_record(&self.action, resource, id.into(), None)
    }

    pub(super) fn required(&self) -> laravel::Result<Arc<Required<A, M>>> {
        self.action.required_approval()
    }
}

pub(super) fn set_approval<A: Authenticatable + Model, M: 'static>(
    action: &mut Arc<Action>,
    mut approval: Approval<A, M>,
    serialize: Option<Instance>,
    runner: Option<Instance>,
) {
    assert!(
        approval.name.is_none(),
        "An action's approval uses the action's name, so remove the name from `Approval::named()`."
    );
    let registration = Arc::from(action.name());
    approval.action = Some(Arc::clone(&registration));
    let fields = approval.applied_by_reviewer.then(|| {
        assert!(
            serialize.is_some() && runner.is_some(),
            "reviewer-applied approvals require a record and input"
        );
        reviewer::fields(action)
    });
    let direct = approval.authorize_direct_run.is_some();
    let conditional = approval.required_when.is_some();
    let shared_panels = approval.shared_panels.clone();
    let rules = Arc::new(Required {
        approval,
        participant: participant::<A>,
        participant_name: |context, identity| {
            Box::pin(super::approvals::participant_name::<A>(context, identity))
        },
        serialize,
        runner,
    });
    Arc::make_mut(action).approval = Some(Arc::new(ApprovalConfig {
        rules,
        registration,
        direct,
        conditional,
        shared_panels,
        fields,
    }));
}

// Keeps the timeline runner in step with hooks set after the approval.
pub(super) fn replace_runner<A: Authenticatable + Model, M: Model>(
    action: &mut Arc<Action>,
    runner: Box<Runner<A, M>>,
) {
    let Ok(Some(required)) = action.approval::<A, M>() else {
        return;
    };
    set_approval(
        action,
        required.approval.clone(),
        required.serialize.clone(),
        Some(erase_runner(runner)),
    );
}

// A target key from a round, as the resource's scoped query reads it.
pub(super) fn parse_key<M: Model>(key: &str) -> laravel::Result<M::Key> {
    serde_json::from_str::<M::Key>(key)
        .or_else(|_| serde_json::from_value(Value::String(key.to_owned())))
        .map_err(|_| laravel::abort(404))
}

pub(super) fn find_on_record<'r, A: Authenticatable, M: Model>(
    action: &Arc<Action>,
    resource: &'r Resource<M, A>,
    id: String,
    parent_key: Option<&str>,
) -> laravel::Result<ApprovalRequest<'r, A, M>> {
    resource.actions.require(action)?;
    let required = action
        .approval::<A, M>()?
        .ok_or_else(|| laravel::Error::msg("this action does not require approval"))?;
    let parent = action.direct_parent(resource, parent_key)?;
    Ok(required.for_parent(parent).review(resource).find(id))
}

pub(super) fn request_on_record<'a, 'r: 'a, A: Authenticatable, M: Model>(
    action: &'a Arc<Action>,
    resource: &'r Resource<M, A>,
    user: &'a A,
    key: M::Key,
    input: laravel::Result<Data>,
    parent_key: Option<&str>,
) -> RequestApproval<'a, 'r, A, M> {
    let registered = resource
        .actions
        .require(action)
        .and_then(|()| action.required_approval::<A, M>());
    let parent = action.direct_parent(resource, parent_key);
    let explicit = parent_key.is_some();
    RequestApproval::new(move |previous, identifier| {
        Box::pin(resource.with_explicit_parent(explicit, async move {
            let review = registered?.for_parent(parent?).review(resource);
            let id = request_record(
                action,
                &review,
                resource,
                user,
                key,
                input?,
                previous.as_deref(),
                identifier.as_deref(),
            )
            .await?;
            Ok(review.find(id))
        }))
    })
}

// `authorize` checks the locked record before the run starts, so its refusal leaves the round unused.
#[expect(
    clippy::too_many_arguments,
    reason = "the approved write binds the action, round, target and handler phases"
)]
pub(super) async fn run_on_record<A: Authenticatable, M: Model, T: 'static>(
    action: &Arc<Action>,
    resource: &Resource<M, A>,
    user: &A,
    key: M::Key,
    input: Data,
    approval: &ApprovalRequest<'_, A, M>,
    parent: Option<Parent<M>>,
    authorize: impl AsyncFnOnce(&M) -> laravel::Result<()>,
    run: impl AsyncFnOnce(M) -> laravel::Result<T>,
) -> laravel::Result<T> {
    resource.actions.require(action)?;
    let required = action
        .required_approval::<A, M>()?
        .for_parent(parent.clone());
    let review = required.review(resource);
    // A different read identifier would never match the round, so check freshness against the original.
    let identifier = review
        .rounds()?
        .snapshot(&approval.id)
        .await?
        .read_identifier;
    let snapshot = Snapshot::single(key.to_string(), input.clone(), identifier);
    run_approved(
        action,
        &review,
        resource,
        user,
        key,
        &approval.id,
        snapshot,
        async move |model: &M| {
            if let Some(parent) = parent {
                let owner = (parent.resolve)(user, true).await?.owner;
                let context = approval
                    .timeline
                    .cloned()
                    .unwrap_or_else(Context::current)
                    .for_action_parent(owner)
                    .for_record(Some(model.clone()));
                let allowed = if approval.timeline.is_some() {
                    action.allows_review(&context, model).await?
                } else {
                    action.is_authorized(&context).await?
                };
                if !allowed {
                    return Err(laravel::abort(403));
                }
            } else if let Some(context) = approval.timeline
                && !action.allows_review(context, model).await?
            {
                return Err(laravel::abort(403));
            }
            authorize(model).await?;
            Ok((input, ()))
        },
        async |model, ()| run(model).await,
        direct_outcome,
    )
    .await
}

impl<F, A: Authenticatable, M: Model, Input, R: 'static> ActionHandle<F, ((A, M), Input, R)> {
    async fn run_approved_record(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        key: M::Key,
        input: Data,
        approval: &ApprovalRequest<'_, A, M>,
        handler: impl AsyncFnOnce(M) -> laravel::Result<R>,
    ) -> laravel::Result<R> {
        let mut pending = None;
        let run = async |model: M| {
            ensure_approved(&self.action)?;
            pending = self.pending_receipt::<(A, M)>(
                resource,
                user,
                M::META.key.get(&model),
                Some(&approval.id),
            )?;
            Pending::run(pending.as_ref(), handler(model)).await
        };
        let authorize = async |_: &M| Ok(());
        let run = run_on_record(
            &self.action,
            resource,
            user,
            key,
            input,
            approval,
            None,
            authorize,
            run,
        );
        let result = Box::pin(run).await;
        // Laravel can report a failed deferred queue push after the record transaction commits.
        if result.is_err()
            && let Some(pending) = pending.filter(|pending| pending.accepted())
        {
            ActionReceipts::unknown(pending.id()).await?;
        }
        result
    }

    fn request_bulk<'a, 'r: 'a>(
        &'a self,
        resource: &'r Resource<M, A>,
        user: &'a A,
        selection: &'a RecordSelection<M, A>,
        input: laravel::Result<Data>,
    ) -> RequestApproval<'a, 'r, A, M, true>
    where
        M: Serialize,
    {
        let registered = self
            .require(resource)
            .and_then(|()| self.action.check_bulk_limit(selection.targets.len()))
            .and_then(|()| self.required());
        RequestApproval::new(move |previous, _| {
            Box::pin(async move {
                let review = registered?.review(resource);
                selection.verify(resource, user, None).await?;
                // Request and decision checks run for each record, so an empty selection has none.
                if selection.targets.is_empty() {
                    return Err(laravel::abort(422));
                }
                let id = review
                    .request(
                        user,
                        Snapshot::bulk(selection, input?)?,
                        previous.as_deref(),
                    )
                    .await?;
                Ok(review.find(id))
            })
        })
    }
}

impl<F, A: Authenticatable, M: Model + Serialize, I: Serialize, R: 'static>
    ActionHandle<F, ((A, M), (I,), R)>
where
    F: AsyncFn(&A, M, I) -> laravel::Result<R>,
{
    /// Requests a review of running the handler on this record with this input.
    pub fn request_approval<'a, 'r: 'a>(
        &'a self,
        resource: &'r Resource<M, A>,
        user: &'a A,
        key: M::Key,
        input: I,
    ) -> RequestApproval<'a, 'r, A, M> {
        request_on_record(&self.action, resource, user, key, to_object(&input), None)
    }

    /// Runs the handler once with an approved request for exactly this record and input.
    ///
    /// # Errors
    /// Returns `409` unless the original requester's current round is approved and unused,
    /// and the same registration, authorization, lookup and handler errors as `run()`.
    pub async fn run_with_approval(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        key: M::Key,
        input: I,
        approval: &ApprovalRequest<'_, A, M>,
    ) -> laravel::Result<R> {
        let data = to_object(&input)?;
        let run = async |model| (self.handler)(user, model, input).await;
        Box::pin(self.run_approved_record(resource, user, key, data, approval, run)).await
    }
}

impl<F, A: Authenticatable, M: Model + Serialize, R: 'static> ActionHandle<F, ((A, M), (), R)>
where
    F: AsyncFn(&A, M) -> laravel::Result<R>,
{
    /// Requests a review of running the handler on this record.
    pub fn request_approval<'a, 'r: 'a>(
        &'a self,
        resource: &'r Resource<M, A>,
        user: &'a A,
        key: M::Key,
    ) -> RequestApproval<'a, 'r, A, M> {
        request_on_record(&self.action, resource, user, key, Ok(Data::new()), None)
    }

    /// Runs the handler once with an approved request for exactly this record.
    ///
    /// # Errors
    /// Returns the same errors as the version with input.
    pub async fn run_with_approval(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        key: M::Key,
        approval: &ApprovalRequest<'_, A, M>,
    ) -> laravel::Result<R> {
        let run = async |model| (self.handler)(user, model).await;
        Box::pin(self.run_approved_record(resource, user, key, Data::new(), approval, run)).await
    }
}

impl<F, A: Authenticatable, M: Model + Serialize, I: Serialize, R: 'static>
    ActionHandle<F, ((A, M), (I,), R)>
{
    /// Requests one review for running the handler on exactly these selected records.
    pub fn request_bulk_approval<'a, 'r: 'a>(
        &'a self,
        resource: &'r Resource<M, A>,
        user: &'a A,
        selection: &'a RecordSelection<M, A>,
        input: I,
    ) -> RequestApproval<'a, 'r, A, M, true> {
        self.request_bulk(resource, user, selection, to_object(&input))
    }
}

impl<F, A: Authenticatable, M: Model + Serialize, R: 'static> ActionHandle<F, ((A, M), (), R)> {
    /// Requests one review for running the handler on exactly these selected records.
    pub fn request_bulk_approval<'a, 'r: 'a>(
        &'a self,
        resource: &'r Resource<M, A>,
        user: &'a A,
        selection: &'a RecordSelection<M, A>,
    ) -> RequestApproval<'a, 'r, A, M, true> {
        self.request_bulk(resource, user, selection, Ok(Data::new()))
    }
}

/// Where a recordless action is registered: a panel or a resource.
pub trait ApprovalOwner<A>: HasActions<(A,)> {
    #[doc(hidden)]
    fn approval_owner(&self) -> Option<&dyn Owner<A>>;
}

impl<A, User, Tenant> ApprovalOwner<A> for Panel<User, Tenant> {
    fn approval_owner(&self) -> Option<&dyn Owner<A>> {
        None
    }
}

impl<A: Sync + 'static, M: Model> ApprovalOwner<A> for Resource<M, A> {
    fn approval_owner(&self) -> Option<&dyn Owner<A>> {
        Some(self)
    }
}

impl<A, O: ApprovalOwner<A>> ApprovalOwner<A> for Arc<O> {
    fn approval_owner(&self) -> Option<&dyn Owner<A>> {
        self.as_ref().approval_owner()
    }
}

impl<F, A: Authenticatable + Model, R> ActionHandle<F, ((A,), (), R)> {
    /// Requires an approved request before each run. The reviewer's decision doesn't run it.
    ///
    /// # Panics
    /// Panics when the approval has a name from `Approval::named()`.
    #[must_use]
    pub fn requires_approval(mut self, approval: Approval<A>) -> Self {
        set_approval(&mut self.action, approval, None, None);
        self
    }
}

impl<F, A: Authenticatable + Model, I: Serialize + 'static, R> ActionHandle<F, ((A,), (I,), R)> {
    /// Requires an approved request before each run. The reviewer's decision doesn't run it.
    ///
    /// # Panics
    /// Panics when the approval has a name from `Approval::named()`.
    #[must_use]
    pub fn requires_approval(mut self, approval: Approval<A>) -> Self {
        let serialize: Box<Serializer<I>> = Box::new(to_object);
        set_approval(&mut self.action, approval, Some(Arc::new(serialize)), None);
        self
    }
}

impl<F, A: Authenticatable, Input, R> ActionHandle<F, ((A,), Input, R)> {
    /// Removes the approval requirement.
    #[must_use]
    pub fn without_approval(mut self) -> Self {
        Arc::make_mut(&mut self.action).approval = None;
        self
    }

    /// Looks up a request for this registered action by its ID.
    ///
    /// # Errors
    /// Returns an error when the action isn't registered here or doesn't require approval.
    pub fn find_approval<'o, O: ApprovalOwner<A>>(
        &self,
        owner: &'o O,
        id: impl Into<String>,
    ) -> laravel::Result<ApprovalRequest<'o, A>> {
        self.require(owner)?;
        let required = self
            .action
            .approval::<A, ()>()?
            .ok_or_else(|| laravel::Error::msg("this action does not require approval"))?;
        Ok(required.recordless(owner.approval_owner()).find(id.into()))
    }

    fn request_recordless<'a, 'r: 'a, O: ApprovalOwner<A>>(
        &'a self,
        owner: &'r O,
        user: &'a A,
        input: laravel::Result<Data>,
    ) -> RequestApproval<'a, 'r, A, ()> {
        let registered = self
            .require(owner)
            .and_then(|()| self.action.required_approval::<A, ()>());
        let owner = owner.approval_owner();
        RequestApproval::new(move |previous, _| {
            Box::pin(async move {
                let review = registered?.recordless(owner);
                let id = review
                    .request(user, Snapshot::recordless(input?), previous.as_deref())
                    .await?;
                Ok(review.find(id))
            })
        })
    }

    async fn run_recordless<O: ApprovalOwner<A>, T: 'static>(
        &self,
        owner: &O,
        user: &A,
        input: Data,
        approval: &ApprovalRequest<'_, A>,
        run: impl Future<Output = laravel::Result<T>>,
    ) -> laravel::Result<T> {
        self.require(owner)?;
        let required = self.action.required_approval::<A, ()>()?;
        let review = required.recordless(owner.approval_owner());
        let snapshot = Snapshot::recordless(input);
        run_approved_recordless(
            &self.action,
            &review,
            user,
            &approval.id,
            snapshot,
            run,
            direct_outcome,
        )
        .await
    }
}

impl<F, A: Authenticatable, R: 'static> ActionHandle<F, ((A,), (), R)>
where
    F: AsyncFn(&A) -> laravel::Result<R>,
{
    /// Requests a review of running the handler.
    pub fn request_approval<'a, 'r: 'a, O: ApprovalOwner<A>>(
        &'a self,
        owner: &'r O,
        user: &'a A,
    ) -> RequestApproval<'a, 'r, A, ()> {
        self.request_recordless(owner, user, Ok(Data::new()))
    }

    /// Runs the handler once with an approved request.
    ///
    /// # Errors
    /// Returns `409` unless the original requester's current round is approved and unused,
    /// and the same registration and handler errors as `run()`.
    pub async fn run_with_approval<O: ApprovalOwner<A>>(
        &self,
        owner: &O,
        user: &A,
        approval: &ApprovalRequest<'_, A>,
    ) -> laravel::Result<R> {
        let pending = self.pending_receipt(owner, user, (), Some(&approval.id))?;
        let run = async {
            ensure_approved(&self.action)?;
            Pending::run(pending.as_ref(), (self.handler)(user)).await
        };
        Box::pin(self.run_recordless(owner, user, Data::new(), approval, run)).await
    }
}

impl<F, A: Authenticatable, I: Serialize, R: 'static> ActionHandle<F, ((A,), (I,), R)>
where
    F: AsyncFn(&A, I) -> laravel::Result<R>,
{
    /// Requests a review of running the handler with this input.
    pub fn request_approval<'a, 'r: 'a, O: ApprovalOwner<A>>(
        &'a self,
        owner: &'r O,
        user: &'a A,
        input: I,
    ) -> RequestApproval<'a, 'r, A, ()> {
        self.request_recordless(owner, user, to_object(&input))
    }

    /// Runs the handler once with an approved request for exactly this input.
    ///
    /// # Errors
    /// Returns the same errors as the version without input.
    pub async fn run_with_approval<O: ApprovalOwner<A>>(
        &self,
        owner: &O,
        user: &A,
        input: I,
        approval: &ApprovalRequest<'_, A>,
    ) -> laravel::Result<R> {
        let data = to_object(&input)?;
        let pending = self.pending_receipt(owner, user, (), Some(&approval.id))?;
        let run = async {
            ensure_approved(&self.action)?;
            Pending::run(pending.as_ref(), (self.handler)(user, input)).await
        };
        Box::pin(self.run_recordless(owner, user, data, approval, run)).await
    }
}

// The approval an attempt checks: its record's, or a recordless action's on the resource.
pub(super) enum Guarded<A, M> {
    Record(Arc<Required<A, M>>),
    Recordless(Arc<Required<A, ()>>),
}

impl<A, M> Clone for Guarded<A, M> {
    fn clone(&self) -> Self {
        match self {
            Self::Record(required) => Self::Record(Arc::clone(required)),
            Self::Recordless(required) => Self::Recordless(Arc::clone(required)),
        }
    }
}

impl<A: Sync, M: Model> Guarded<A, M> {
    pub(super) fn record(self) -> Option<Arc<Required<A, M>>> {
        match self {
            Self::Record(required) => Some(required),
            Self::Recordless(_) => None,
        }
    }

    // Refuses a round that an earlier attempt already used.
    pub(super) async fn available(
        &self,
        resource: &Resource<M, A>,
        id: &str,
    ) -> laravel::Result<()> {
        let rounds = match self {
            Self::Record(required) => required.review(resource).rounds()?,
            Self::Recordless(required) => required.recordless(Some(resource)).rounds()?,
        };
        rounds.available(id).await
    }

    // Rechecks the round and the request permission, with the stored input when there's no new one.
    pub(super) async fn check(
        &self,
        resource: &Resource<M, A>,
        user: &A,
        id: &str,
        record: Option<&M>,
        snapshot: Option<&Snapshot>,
    ) -> laravel::Result<()> {
        match self {
            Self::Record(required) => {
                check_round(&required.review(resource), user, id, record, snapshot).await
            }
            Self::Recordless(required) => {
                let review = required.recordless(Some(resource));
                check_round(&review, user, id, None, snapshot).await
            }
        }
    }
}

async fn check_round<A: Sync, M: Send + Sync>(
    review: &Review<'_, A, M>,
    user: &A,
    id: &str,
    record: Option<&M>,
    snapshot: Option<&Snapshot>,
) -> laravel::Result<()> {
    if review.approval.applied_by_reviewer {
        return Err(conflict(
            "filament-actions::approval.errors.action_conflict",
        ));
    }
    let rounds = review.rounds()?;
    let target = rounds
        .check(&review.participant(user)?, id, snapshot, false)
        .await?;
    if let (Some(records), Some(record)) = (review.records, record)
        && Some(records.target(record)?) != target
    {
        return Err(laravel::abort(404));
    }
    let stored = match snapshot {
        Some(snapshot) => snapshot.clone(),
        None => rounds.snapshot(id).await?,
    };
    review
        .authorize_request(user, record, stored.target(), &stored.input)
        .await
}

#[expect(
    clippy::too_many_arguments,
    reason = "the request binds one target, its input and its freshness"
)]
async fn request_record<A: Sync, M: Model>(
    action: &Action,
    review: &Review<'_, A, M>,
    resource: &Resource<M, A>,
    user: &A,
    key: M::Key,
    input: Data,
    previous: Option<&str>,
    identifier: Option<&str>,
) -> laravel::Result<String> {
    let mut snapshot = Snapshot::single(key.to_string(), input, identifier.map(str::to_owned));
    if let Some(fields) = action
        .approval
        .as_ref()
        .and_then(|config| config.fields.as_ref())
    {
        if identifier.is_some() {
            return Err(laravel::abort(422));
        }
        let record = resource
            .resolve(
                user,
                snapshot.target().or_abort(404)?,
                review.approval.parent.is_some(),
            )
            .await?;
        if let Some((_, check)) = &review.approval.parent {
            check(user, &record, false).await?;
        }
        snapshot.capture_changes(fields, review.values(user, &record).await?)?;
        review
            .authorize_request(user, Some(&record), snapshot.target(), &snapshot.input)
            .await?;
        return review
            .rounds()?
            .request(
                &review.participant(user)?,
                &snapshot,
                Some(&resource.target(&record)?),
                previous,
            )
            .await;
    }
    if !action.requires_read_identifier && identifier.is_none() {
        return review.request(user, snapshot, previous).await;
    }
    resource
        .action_transaction(user, key, RecordCheck::LOCK_ONLY, None, async |model| {
            if let Some((_, check)) = &review.approval.parent {
                check(user, &model, true).await?;
            }
            resource.check_read_identifier(user, &model, identifier)?;
            review.request(user, snapshot, previous).await
        })
        .await
}

/// Checks the round outside the write, reserves it and checks it again under the record lock.
#[expect(
    clippy::too_many_arguments,
    reason = "the approved write binds the action, round, target and handler phases"
)]
pub(super) async fn run_approved<A: Sync, M: Model, T, R: 'static>(
    action: &Action,
    review: &Review<'_, A, M>,
    resource: &Resource<M, A>,
    user: &A,
    key: M::Key,
    id: &str,
    mut snapshot: Snapshot,
    prepare: impl AsyncFnOnce(&M) -> laravel::Result<(Data, T)>,
    run: impl AsyncFnOnce(M, T) -> laravel::Result<R>,
    outcome: impl Fn(&R) -> &'static str,
) -> laravel::Result<R> {
    if review.approval.applied_by_reviewer {
        return Err(conflict(
            "filament-actions::approval.errors.action_conflict",
        ));
    }
    let rounds = review.rounds()?;
    let requester = review.participant(user)?;
    // The round keeps the record version the requester saw, so callers don't have to repeat it.
    if snapshot.read_identifier.is_none() {
        snapshot.read_identifier = rounds.snapshot(id).await?.read_identifier;
    }
    rounds.check(&requester, id, Some(&snapshot), false).await?;
    if db::default_connection()?.in_transaction() || db::observe_transaction().is_some() {
        return Err(laravel::Error::msg(
            "start approved actions outside a transaction",
        ));
    }

    // An external effect can survive a rollback. Reserve the round before the write starts.
    rounds.reserve(&requester, id).await?;
    let identifier = snapshot.read_identifier.clone();
    let deferred = (review.prepare_before_read_check || review.approval.parent.is_some())
        && (action.requires_read_identifier || identifier.is_some());
    let mut started = false;
    let result = resource
        .action_transaction(
            user,
            key,
            if deferred {
                RecordCheck::LOCK_ONLY
            } else {
                RecordCheck {
                    required: action.requires_read_identifier,
                    identifier: identifier.as_deref(),
                    lock: true,
                }
            },
            None,
            async |model| {
                if !db::default_connection()?.in_transaction() {
                    return Err(laravel::Error::msg(
                        "approved actions must write on the default database connection",
                    ));
                }
                if let Some((_, check)) = &review.approval.parent {
                    check(user, &model, true).await?;
                }
                resource.authorize_view(user, &model).await?;
                let (input, value) = prepare(&model).await?;
                if deferred {
                    resource.check_read_identifier(user, &model, identifier.as_deref())?;
                }
                let current = Snapshot { input, ..snapshot };
                let target = rounds.check(&requester, id, Some(&current), true).await?;
                if Some(resource.target(&model)?) != target {
                    return Err(laravel::abort(404));
                }
                review
                    .authorize_request(
                        user,
                        Some(&model),
                        current.target.as_deref(),
                        &current.input,
                    )
                    .await?;
                started = true;
                let run = approved(action, run(model, value));
                review.attribute(user, id, async || run.await).await?
            },
        )
        .await;
    finish(&rounds, id, started, result, outcome).await
}

/// Runs a recordless action once in a write that checks the round again under its lock.
pub(super) async fn run_approved_recordless<A: Sync, R: 'static>(
    action: &Action,
    review: &Review<'_, A, ()>,
    user: &A,
    id: &str,
    snapshot: Snapshot,
    run: impl Future<Output = laravel::Result<R>>,
    outcome: impl Fn(&R) -> &'static str,
) -> laravel::Result<R> {
    let rounds = review.rounds()?;
    let requester = review.participant(user)?;
    rounds.check(&requester, id, Some(&snapshot), false).await?;
    if db::default_connection()?.in_transaction() || db::observe_transaction().is_some() {
        return Err(laravel::Error::msg(
            "start approved actions outside a transaction",
        ));
    }

    // An external effect can survive a rollback. Reserve the round before the write starts.
    rounds.reserve(&requester, id).await?;
    let mut started = false;
    let result = db::transaction(async |_| {
        rounds.check(&requester, id, Some(&snapshot), true).await?;
        review
            .authorize_request(user, None, None, &snapshot.input)
            .await?;
        started = true;
        let run = approved(action, run);
        review.attribute(user, id, async || run.await).await?
    })
    .await;
    finish(&rounds, id, started, result, outcome).await
}

// Records the outcome, or releases the round when the handler never started.
async fn finish<R>(
    rounds: &Rounds,
    id: &str,
    started: bool,
    result: laravel::Result<R>,
    outcome: impl Fn(&R) -> &'static str,
) -> laravel::Result<R> {
    let finished = match &result {
        Ok(result) => Some(outcome(result)),
        Err(error) if started => match settled(error) {
            Some(outcome) => Some(outcome),
            None => return result,
        },
        Err(_) => None,
    };
    rounds.finish(id, finished).await?;
    result
}

// A known failure or refusal after the handler started. Anything else may have had an external effect.
pub(super) fn settled(error: &laravel::Error) -> Option<&'static str> {
    if let Some(stop) = error.downcast_ref::<ActionStop>() {
        return Some(stop.feedback().0);
    }
    (error.is::<ActionFailed>() || error.is::<InvalidInput>() || error.status().is_client_error())
        .then_some("failure")
}

impl<M: Model, A: Authenticatable> RecordSelection<M, A> {
    pub(super) async fn approved(
        &self,
        review: &Review<'_, A, M>,
        user: &A,
        id: &str,
        input: Data,
    ) -> laravel::Result<(String, Snapshot)> {
        let rounds = review.rounds()?;
        let requester = review.participant(user)?;
        let snapshot = Snapshot::bulk(self, input)?;
        rounds.check(&requester, id, Some(&snapshot), false).await?;
        if db::default_connection()?.in_transaction() || db::observe_transaction().is_some() {
            return Err(laravel::Error::msg(
                "start approved actions outside a transaction",
            ));
        }
        // An external effect can survive a rollback. Reserve the round before the first record runs.
        rounds.reserve(&requester, id).await?;
        Ok((requester, snapshot))
    }
}

/// Checks one record of an approved bulk action inside its locked transaction.
pub(super) async fn check_approved_target<A: Sync, M: Model>(
    review: &Review<'_, A, M>,
    user: &A,
    model: &M,
    (requester, snapshot, id): (&str, &Snapshot, &str),
) -> laravel::Result<()> {
    if !db::default_connection()?.in_transaction() {
        return Err(laravel::Error::msg(
            "approved actions must write on the default database connection",
        ));
    }
    let key = M::META.key.get(model).to_string();
    if Some(database::<M>(&models::connection(model)?)?) != snapshot.database {
        return Err(laravel::abort(404));
    }
    review
        .authorize_request(user, Some(model), Some(&key), &snapshot.input)
        .await?;
    review
        .rounds()?
        .check(requester, id, Some(snapshot), true)
        .await?;
    Ok(())
}

pub(super) async fn finish_bulk<A, M>(
    review: &Review<'_, A, M>,
    id: &str,
    attempted: bool,
    results: &[BulkResult],
) -> laravel::Result<()> {
    let has = |status| results.iter().any(|result| result.status == status);
    let outcome = if !attempted {
        None
    } else if has(BulkStatus::Unknown) {
        Some("unknown")
    } else if results
        .iter()
        .all(|result| result.status == BulkStatus::Completed)
    {
        Some("success")
    } else if has(BulkStatus::Completed) {
        Some("partialSuccess")
    } else {
        Some("failure")
    };
    review.rounds()?.finish(id, outcome).await
}

// The resource an action is registered on.
pub trait Owner<A>: Send + Sync {
    #[doc(hidden)]
    fn slug(&self) -> &str;

    #[doc(hidden)]
    fn model(&self) -> &'static str;

    #[doc(hidden)]
    fn registered_actions(&self) -> &Actions;

    // The declared resource attributes, and those the user may read.
    #[doc(hidden)]
    fn inputs<'a>(&'a self, user: &'a A) -> BoxFuture<'a, (BTreeSet<String>, BTreeSet<String>)>;
}

// Resolves targets through the resource's scoped query and its view check.
pub(super) trait Records<A, M>: Send + Sync {
    fn values<'a>(&'a self, user: &'a A, record: &'a M, published: Value) -> BoxFuture<'a, Data>;

    fn denied<'a>(&'a self, user: &'a A, record: &'a M) -> BoxFuture<'a, BTreeSet<&'static str>>;

    fn database(&self, record: &M) -> laravel::Result<String>;

    /// `checked` when the caller checks the record's membership of an action parent next.
    fn resolve<'a>(&'a self, user: &'a A, key: &'a str, checked: bool) -> BoxFuture<'a, M>;

    // The record's shared identity, which a single-record round stores as its target.
    fn target(&self, record: &M) -> laravel::Result<String>;
}

impl<M: Model, A: Sync> Owner<A> for Resource<M, A> {
    fn slug(&self) -> &str {
        &self.slug
    }

    fn model(&self) -> &'static str {
        type_name::<M>()
    }

    fn registered_actions(&self) -> &Actions {
        &self.actions
    }

    fn inputs<'a>(&'a self, user: &'a A) -> BoxFuture<'a, (BTreeSet<String>, BTreeSet<String>)> {
        Box::pin(async move {
            let (declared, mut readable) = self.attribute_access(user)?;
            if !self.can_view_any(user).await? {
                readable.clear();
            }
            Ok((declared, readable))
        })
    }
}

impl<M: Model, A: Sync> Records<A, M> for Resource<M, A> {
    fn denied<'a>(&'a self, user: &'a A, record: &'a M) -> BoxFuture<'a, BTreeSet<&'static str>> {
        Box::pin(self.denied_attributes(user, record))
    }

    fn database(&self, record: &M) -> laravel::Result<String> {
        database::<M>(&models::connection(record)?)
    }

    fn values<'a>(&'a self, user: &'a A, record: &'a M, published: Value) -> BoxFuture<'a, Data> {
        Box::pin(async move {
            self.authorize_view_any(user).await?;
            self.authorize_view(user, record).await?;
            self.review_values(user, record, &published).await
        })
    }

    fn target(&self, record: &M) -> laravel::Result<String> {
        crate::history::subject(record)
    }

    fn resolve<'a>(&'a self, user: &'a A, key: &'a str, checked: bool) -> BoxFuture<'a, M> {
        Box::pin(self.with_explicit_parent(checked, async move {
            self.authorize_view_any(user).await?;
            let key = parse_key::<M>(key)?;
            let model = self
                .scoped(user, Some(&key))?
                .use_write_connection()
                .find_or_fail(key)
                .await?;
            self.authorize_view(user, &model).await?;
            Ok(model)
        }))
    }
}

pub(super) struct Review<'r, A, M> {
    approval: Approval<A, M>,
    participant: Participant<A>,
    owner: Option<&'r dyn Owner<A>>,
    records: Option<&'r dyn Records<A, M>>,
    pub(super) recovery: bool,
    pub(super) prepare_before_read_check: bool,
}

impl<'r, A, M> Review<'r, A, M> {
    pub(super) fn find(&self, id: String) -> ApprovalRequest<'r, A, M> {
        ApprovalRequest {
            id,
            timeline: None,
            approval: self.approval.clone(),
            participant: self.participant,
            owner: self.owner,
            records: self.records,
        }
    }

    pub(super) fn rounds(&self) -> laravel::Result<Rounds> {
        let name = match (&self.approval.action, &self.approval.name) {
            (Some(action), _) if self.recovery => {
                format!("recovery:{}:{action}", self.approval.applied_by_reviewer)
            }
            (Some(action), _) if self.approval.applied_by_reviewer => format!("edit:{action}"),
            (Some(action), _)
                if self
                    .owner
                    .and_then(|owner| owner.registered_actions().definition(action))
                    .is_some_and(|action| action.bulk_handler.is_some()) =>
            {
                format!("bulk:{action}")
            }
            (Some(action), _) => format!("action:{action}"),
            (None, Some(name)) if !name.trim().is_empty() => format!("review:{name}"),
            _ => return Err(laravel::Error::msg("a standalone approval needs a name")),
        };
        let verified = Verified::current();
        let current = CurrentPanel::settings();
        if current.as_ref().is_some_and(|panel| panel.has_tenancy()) != verified.is_some()
            || matches!((&current, &verified), (Some(panel), Some(tenant)) if !Arc::ptr_eq(panel, &tenant.panel))
        {
            return Err(laravel::abort(403));
        }
        if let (Some(active), Some(action)) = (&current, &self.approval.action) {
            // A retained request or timeline must use this panel's actual registration, not
            // a resource or approval with the same names but different authorization rules.
            let actions = match self.owner {
                Some(owner) => {
                    if !active.resources.iter().any(|entry| {
                        entry.slug == owner.slug() && ptr::addr_eq(entry.definition.as_ref(), owner)
                    }) {
                        return Err(laravel::abort(404));
                    }
                    owner.registered_actions()
                }
                None => &active.shared_actions,
            };
            let registered = actions
                .definition(action)
                .and_then(|action| action.approval.as_ref());
            if !registered.is_some_and(|rules| Arc::ptr_eq(&rules.registration, action)) {
                return Err(laravel::abort(404));
            }
        }
        let tenant = verified
            .as_ref()
            .map(|tenant| (tenant.approval_identity)(&tenant.model))
            .transpose()?;
        let panel = current.as_ref().map(|panel| panel.id.clone());
        let panels = &self.approval.shared_panels;
        let resource = self.owner.map(|owner| (owner.slug(), owner.model()));
        let name = match &self.approval.parent {
            Some((identity, _)) => serde_json::to_string(&(name, identity))?,
            None => name,
        };
        let binding = (type_name::<A>(), resource, self.records.is_some(), name);
        let scope = if panel.as_ref().is_some_and(|id| panels.contains(id)) {
            digest((panels, tenant, binding))?
        } else {
            digest((&panel, tenant, binding))?
        };
        Ok(Rounds { scope, panel })
    }
}

impl<A: Sync, M: Send + Sync> Review<'_, A, M> {
    pub(super) async fn values(&self, user: &A, record: &M) -> laravel::Result<Data> {
        let publish = self.approval.published.or_abort(409)?;
        self.records
            .or_abort(409)?
            .values(user, record, publish(record)?)
            .await
    }

    pub(super) fn participant(&self, user: &A) -> laravel::Result<String> {
        Ok((self.participant)(user)?.0)
    }

    // Record history groups an approved run's writes under its round, performed by this user.
    pub(super) async fn attribute<R>(
        &self,
        user: &A,
        id: &str,
        run: impl AsyncFnOnce() -> R,
    ) -> laravel::Result<R> {
        let (_, performer) = (self.participant)(user)?;
        Ok(Change::approval(performer, id, run).await)
    }

    pub(super) async fn authorize_request(
        &self,
        user: &A,
        record: Option<&M>,
        key: Option<&str>,
        data: &Data,
    ) -> laravel::Result<()> {
        authorize(
            self.approval.authorize_request.as_ref(),
            user,
            record,
            key,
            data,
        )
        .await
    }

    async fn request(
        &self,
        user: &A,
        snapshot: Snapshot,
        previous: Option<&str>,
    ) -> laravel::Result<String> {
        if self.approval.applied_by_reviewer {
            return Err(laravel::abort(409));
        }
        let records = self.records(user, &snapshot).await?;
        for (key, record) in &records {
            self.authorize_request(user, record.as_ref(), key.as_deref(), &snapshot.input)
                .await?;
        }
        let target = self.target(&snapshot, &records)?;
        let requester = self.participant(user)?;
        self.rounds()?
            .request(&requester, &snapshot, target.as_deref(), previous)
            .await
    }

    fn target(
        &self,
        snapshot: &Snapshot,
        records: &[(Option<String>, Option<M>)],
    ) -> laravel::Result<Option<String>> {
        // A bulk round has no single record to show it on.
        match (&snapshot.targets, records.first(), self.records) {
            (Some(_), _, _) => Ok(None),
            (None, Some((_, Some(record))), Some(resource)) => resource.target(record).map(Some),
            (None, _, _) => Ok(snapshot.target.clone()),
        }
    }

    // The requester's newest request for this record that hasn't been replaced or used.
    async fn open_request(&self, user: &A, record: &M) -> laravel::Result<Option<String>> {
        let Some(records) = self.records else {
            return Ok(None);
        };
        let target = records.target(record)?;
        self.rounds()?
            .open_for(&self.participant(user)?, &target)
            .await
    }

    pub(super) async fn decide(
        &self,
        user: &A,
        id: &str,
        decision: &str,
        explanation: Option<&str>,
        locked: Option<M>,
    ) -> laravel::Result<()> {
        let rounds = self.rounds()?;
        let reviewer = self.participant(user)?;
        let row = rounds.row(id, locked.is_some()).await?.or_abort(404)?;
        // A request needs someone other than the requester to decide it, even when they could do both.
        if row.requester == reviewer {
            return Access::deny(crate::localization::get(SELF_REVIEW)).authorize();
        }
        if self.approval.applied_by_reviewer && decision == "approved" {
            return Err(laravel::abort(409));
        }
        let (snapshot, records) = if let Some(record) = locked {
            let snapshot: Snapshot = serde_json::from_str(&row.snapshot)?;
            let records = vec![(snapshot.target.clone(), Some(record))];
            if self.target(&snapshot, &records)? != row.target {
                return Err(laravel::abort(404));
            }
            (snapshot, records)
        } else {
            self.resolve_round(user, &row).await?
        };
        self.authorize_decision(user, &snapshot, &records).await?;
        rounds
            .decide(&reviewer, id, decision, explanation, None)
            .await
    }

    async fn resolve_round(
        &self,
        user: &A,
        row: &Row,
    ) -> laravel::Result<(Snapshot, Vec<(Option<String>, Option<M>)>)> {
        let snapshot: Snapshot = serde_json::from_str(&row.snapshot)?;
        let records = self.records(user, &snapshot).await?;
        // The same key can resolve to a different record in another panel's database.
        if self.target(&snapshot, &records)? != row.target {
            return Err(laravel::abort(404));
        }
        Ok((snapshot, records))
    }

    async fn read(
        &self,
        user: &A,
        id: &str,
    ) -> laravel::Result<(Row, Snapshot, Vec<(Option<String>, Option<M>)>)> {
        let rounds = self.rounds()?;
        let row = rounds.row(id, false).await?.or_abort(404)?;
        let (snapshot, records) = self.resolve_round(user, &row).await?;
        if row.requester != self.participant(user)? || row.origin != rounds.panel {
            self.authorize_view(user, &snapshot, &records).await?;
        }
        Ok((row, snapshot, records))
    }

    async fn decision(&self, user: &A, id: &str) -> laravel::Result<ApprovalDecision> {
        let (row, ..) = self.read(user, id).await?;
        let status = match row.decision.as_deref() {
            None => ApprovalStatus::Pending,
            Some("approved") => ApprovalStatus::Approved,
            Some("rejected") => ApprovalStatus::Rejected,
            Some("changesRequested") => ApprovalStatus::ChangesRequested,
            Some(decision) => {
                return Err(laravel::Error::msg(format!(
                    "unknown approval decision [{decision}]"
                )));
            }
        };
        Ok(ApprovalDecision {
            status,
            requester_id: participant_id(&row.requester)?,
            reviewer_id: row.reviewer.as_deref().map(participant_id).transpose()?,
            explanation: row.explanation,
            decided_at: row.decided_at,
            superseded: row.superseded_at.is_some(),
        })
    }

    pub(super) async fn input(&self, user: &A, id: &str) -> laravel::Result<Data> {
        let (_, snapshot, records) = self.read(user, id).await?;
        if self.approval.applied_by_reviewer {
            let record = records
                .first()
                .and_then(|(_, record)| record.as_ref())
                .or_abort(404)?;
            let readable = self.values(user, record).await?;
            return Ok(snapshot
                .input
                .into_iter()
                .filter(|(name, _)| readable.contains_key(name))
                .collect());
        }
        self.visible_input(user, snapshot, &records).await
    }

    // The input this user may see for records they're already allowed to read the request for.
    pub(super) async fn visible_input(
        &self,
        user: &A,
        snapshot: Snapshot,
        records: &[(Option<String>, Option<M>)],
    ) -> laravel::Result<Data> {
        let listed = |name: &str| {
            self.approval
                .reviewable_inputs
                .iter()
                .any(|input| input == name)
        };
        let Some(resource) = self.owner.filter(|_| !records.is_empty()) else {
            return Ok(snapshot
                .input
                .into_iter()
                .filter(|(name, _)| listed(name))
                .collect());
        };

        // Resource fields follow the reviewer's read access. Other inputs are hidden unless listed.
        let (declared, mut readable) = resource.inputs(user).await?;
        for (_, record) in records {
            let (Some(resource), Some(record)) = (self.records, record) else {
                readable.clear();
                break;
            };
            for denied in resource.denied(user, record).await? {
                readable.remove(denied);
            }
        }
        Ok(snapshot
            .input
            .into_iter()
            .filter(|(name, _)| {
                if declared.contains(name) {
                    readable.contains(name)
                } else {
                    listed(name)
                }
            })
            .collect())
    }

    // Whether the user may decide a request for a record they've already been allowed to view.
    pub(super) async fn can_decide(
        &self,
        user: &A,
        snapshot: &Snapshot,
        records: &[(Option<String>, Option<M>)],
    ) -> laravel::Result<bool> {
        allowed(
            self.authorize_decision(user, snapshot, records).await,
            &[401, 403, 404],
        )
    }

    /// The snapshot and records a pending round targets and whether the user may decide it, or
    /// `None` when they're the requester or may neither decide nor view it.
    pub(super) async fn reviewable(
        &self,
        user: &A,
        row: &Row,
    ) -> laravel::Result<Option<(Snapshot, Vec<(Option<String>, Option<M>)>, bool)>> {
        if row.requester == self.participant(user)? {
            return Ok(None);
        }
        let (snapshot, records) = match self.resolve_round(user, row).await {
            Ok(round) => round,
            Err(error) if error.status().is_client_error() => return Ok(None),
            Err(error) => return Err(error),
        };
        if self.can_decide(user, &snapshot, &records).await? {
            return Ok(Some((snapshot, records, true)));
        }
        if self.approval.authorize_view.is_none() {
            return Ok(None);
        }
        for (key, record) in &records {
            let view = authorize(
                self.approval.authorize_view.as_ref(),
                user,
                record.as_ref(),
                key.as_deref(),
                &snapshot.input,
            );
            if !allowed(view.await, &[401, 403, 404])? {
                return Ok(None);
            }
        }
        Ok(Some((snapshot, records, false)))
    }

    pub(super) async fn can_request(
        &self,
        user: &A,
        record: Option<&M>,
        snapshot: &Snapshot,
    ) -> laravel::Result<bool> {
        let request = self.authorize_request(user, record, snapshot.target(), &snapshot.input);
        allowed(request.await, &[401, 403])
    }

    pub(super) async fn authorize_view(
        &self,
        user: &A,
        snapshot: &Snapshot,
        records: &[(Option<String>, Option<M>)],
    ) -> laravel::Result<()> {
        if self.approval.authorize_view.is_none() {
            return self.authorize_decision(user, snapshot, records).await;
        }
        if !self.can_decide(user, snapshot, records).await? {
            for (key, record) in records {
                authorize(
                    self.approval.authorize_view.as_ref(),
                    user,
                    record.as_ref(),
                    key.as_deref(),
                    &snapshot.input,
                )
                .await?;
            }
        }
        Ok(())
    }

    pub(super) async fn authorize_decision(
        &self,
        user: &A,
        snapshot: &Snapshot,
        records: &[(Option<String>, Option<M>)],
    ) -> laravel::Result<()> {
        for (key, record) in records {
            authorize(
                self.approval.authorize_decision.as_ref(),
                user,
                record.as_ref(),
                key.as_deref(),
                &snapshot.input,
            )
            .await?;
        }
        Ok(())
    }

    async fn records(
        &self,
        user: &A,
        snapshot: &Snapshot,
    ) -> laravel::Result<Vec<(Option<String>, Option<M>)>> {
        let keys = match &snapshot.targets {
            Some(targets) => targets.iter().map(|(key, _)| Some(key.clone())).collect(),
            None => vec![snapshot.target.clone()],
        };
        let mut records = Vec::with_capacity(keys.len());
        for key in keys {
            let record = match (self.records, &key) {
                (Some(records), Some(key)) => {
                    let record = records
                        .resolve(user, key, self.approval.parent.is_some())
                        .await?;
                    if let Some((_, check)) = &self.approval.parent {
                        check(user, &record, false).await?;
                    }
                    if snapshot.targets.is_some()
                        && Some(records.database(&record)?) != snapshot.database
                    {
                        return Err(laravel::abort(404));
                    }
                    Some(record)
                }
                _ => None,
            };
            records.push((key, record));
        }
        Ok(records)
    }
}

// Whether a check passed. A refusal with one of these statuses is a `false`, not an error.
pub(super) fn allowed<T>(result: laravel::Result<T>, refusals: &[u16]) -> laravel::Result<bool> {
    match result {
        Ok(_) => Ok(true),
        Err(error) if refusals.contains(&error.status().as_u16()) => Ok(false),
        Err(error) => Err(error),
    }
}

// The guard's user table and the user's ID.
fn participant<A: Authenticatable + Model>(user: &A) -> laravel::Result<(String, Option<Actor>)> {
    let id = serde_json::to_value(user.auth_id())?;
    if id.is_null() || id.as_str().is_some_and(|id| id.trim().is_empty()) {
        return Err(laravel::abort(401));
    }
    Ok((encode(&(A::META.table, id))?, Actor::try_user(user)))
}

pub(super) fn participant_id(identity: &str) -> laravel::Result<String> {
    let (_, id): (IgnoredAny, Value) = serde_json::from_str(identity)?;
    match id {
        Value::String(id) => Ok(id),
        Value::Number(id) => Ok(id.to_string()),
        _ => Err(laravel::Error::msg("invalid approval participant ID")),
    }
}

async fn authorize<A, M>(
    callback: Option<&Arc<Authorize<A, M>>>,
    user: &A,
    record: Option<&M>,
    key: Option<&str>,
    data: &Data,
) -> laravel::Result<()> {
    let Some(callback) = callback else {
        return Access::from(false).authorize();
    };
    callback(user, ApprovalContext { record, key, data })
        .await?
        .authorize()
}

#[derive(Clone, Serialize, Deserialize)]
pub(super) struct Snapshot {
    target: Option<String>,
    targets: Option<Vec<(String, Option<String>)>>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    database: Option<String>,
    pub(super) input: Data,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub(super) original: Option<Data>,
    #[serde(rename = "readIdentifier")]
    pub(super) read_identifier: Option<String>,
    #[serde(rename = "recoveryOf", skip_serializing_if = "Option::is_none")]
    pub(super) recovery_of: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub(super) fingerprint: Option<String>,
}

impl Snapshot {
    pub(super) fn recordless(input: Data) -> Self {
        Self {
            target: None,
            targets: None,
            database: None,
            input,
            original: None,
            read_identifier: None,
            recovery_of: None,
            fingerprint: None,
        }
    }

    pub(super) fn target(&self) -> Option<&str> {
        self.target.as_deref()
    }

    /// Whether the round targets a selection of records.
    pub(super) fn is_selection(&self) -> bool {
        self.targets.is_some()
    }

    pub(super) fn single(target: String, input: Data, read_identifier: Option<String>) -> Self {
        Self {
            target: Some(target),
            read_identifier,
            ..Self::recordless(input)
        }
    }

    fn bulk<M: Model, A: Authenticatable>(
        selection: &RecordSelection<M, A>,
        input: Data,
    ) -> laravel::Result<Self> {
        let connection = selection
            .connection
            .as_deref()
            .or(M::META.connection)
            .map_or_else(db::default_connection, db::connection)?;
        Ok(Self {
            target: None,
            database: Some(database::<M>(&connection)?),
            targets: Some(
                selection
                    .targets
                    .iter()
                    .map(|(key, (_, identifier))| (key.clone(), identifier.clone()))
                    .collect(),
            ),
            ..Self::recordless(input)
        })
    }
}

fn database<M: Model>(connection: &db::Connection) -> laravel::Result<String> {
    digest((
        connection.name(),
        logical_database(connection)?,
        M::META.table,
    ))
}

#[derive(db::FromRow)]
struct Round {
    origin: Option<String>,
    target: Option<String>,
    requester: String,
    snapshot: String,
    decision: Option<String>,
    superseded_at: Option<jiff::Timestamp>,
    outcome: Option<String>,
}

// A round as a timeline shows it.
#[derive(db::FromRow)]
pub(super) struct Row {
    pub(super) id: String,
    pub(super) origin: Option<String>,
    pub(super) requester: String,
    agent: Option<String>,
    pub(super) snapshot: String,
    pub(super) target: Option<String>,
    pub(super) decision: Option<String>,
    pub(super) reviewer: Option<String>,
    pub(super) reviewed: Option<String>,
    pub(super) decided_at: Option<jiff::Timestamp>,
    pub(super) explanation: Option<String>,
    pub(super) requested_at: jiff::Timestamp,
    pub(super) superseded_at: Option<jiff::Timestamp>,
    pub(super) outcome: Option<String>,
}

impl Row {
    /// Whether an agent made the request on the requester's behalf.
    pub(super) fn is_agent_request(&self) -> bool {
        self.agent.is_some()
    }
}

pub(super) struct Rounds {
    scope: String,
    pub(super) panel: Option<String>,
}

impl Rounds {
    #[expect(
        clippy::disallowed_methods,
        reason = "every round is scoped by panel, verified tenant and review definition"
    )]
    fn table() -> Builder {
        db::table("filament_approval_rounds").use_write_connection()
    }

    fn rounds(&self) -> Builder {
        Self::table().filter(col("scope").eq(&self.scope))
    }

    fn originating_rounds(&self) -> Builder {
        self.rounds().filter(match &self.panel {
            Some(panel) => col("origin").eq(panel),
            None => col("origin").is_null(),
        })
    }

    async fn get(&self, id: &str, lock: bool) -> laravel::Result<Round> {
        let mut query = self.rounds().filter(col("id").eq(id));
        if lock {
            query = query.lock_for_update();
        }
        query.first::<Round>().await?.or_abort(404)
    }

    /// The newest rounds for one record, before the given position.
    pub(super) async fn for_target(
        &self,
        target: &str,
        limit: u64,
        before: Option<&(jiff::Timestamp, String)>,
    ) -> laravel::Result<Vec<Row>> {
        let mut query = self.rounds().filter(col("target").eq(target));
        if let Some((at, id)) = before {
            query = query.filter(
                col("requested_at").lt(*at) | (col("requested_at").eq(*at) & col("id").lt(id)),
            );
        }
        query
            .order_by(col("requested_at").desc())
            .order_by(col("id").desc())
            .limit(limit)
            .get::<Row>()
            .await
    }

    /// Undecided rounds that no later round replaced, newest first.
    pub(super) async fn pending(&self) -> laravel::Result<Vec<Row>> {
        self.rounds()
            .filter(col("decision").is_null() & col("superseded_at").is_null())
            .order_by(col("requested_at").desc())
            .order_by(col("id").desc())
            .get::<Row>()
            .await
    }

    // The requester's newest request for the record that hasn't been replaced or used.
    pub(super) async fn open_for(
        &self,
        requester: &str,
        target: &str,
    ) -> laravel::Result<Option<String>> {
        self.originating_rounds()
            .filter(
                col("target").eq(target)
                    & col("requester").eq(requester)
                    & col("superseded_at").is_null()
                    & col("outcome").is_null(),
            )
            .order_by(col("requested_at").desc())
            .order_by(col("id").desc())
            .value::<String>("id")
            .await
    }

    pub(super) async fn row(&self, id: &str, lock: bool) -> laravel::Result<Option<Row>> {
        let mut query = self.rounds().filter(col("id").eq(id));
        if lock {
            query = query.lock_for_update();
        }
        query.first::<Row>().await
    }

    pub(super) async fn snapshot(&self, id: &str) -> laravel::Result<Snapshot> {
        Ok(serde_json::from_str(&self.get(id, false).await?.snapshot)?)
    }

    pub(super) async fn request(
        &self,
        requester: &str,
        snapshot: &Snapshot,
        target: Option<&str>,
        previous: Option<&str>,
    ) -> laravel::Result<String> {
        let id = uuid().to_string();
        let data = encode(snapshot)?;
        // A delegated task marks the requests it makes on the requester's behalf.
        let agent = AGENT.try_with(|agent| *agent).ok();
        db::transaction(async |_| {
            if let Some(previous) = previous {
                if target.is_none() {
                    let prior = self.snapshot(previous).await?;
                    let keys = |snapshot: &Snapshot| {
                        snapshot.targets.as_ref().map(|targets| {
                            targets
                                .iter()
                                .map(|(key, _)| key.clone())
                                .collect::<BTreeSet<_>>()
                        })
                    };
                    if prior.database != snapshot.database || keys(&prior) != keys(snapshot) {
                        return Err(laravel::abort(409));
                    }
                }
                // A revision replaces a request for the same record, or one that has none.
                let same_target = match target {
                    Some(target) => col("target").eq(target),
                    None => col("target").is_null(),
                };
                let changed = self
                    .originating_rounds()
                    .filter(
                        col("id").eq(previous)
                            & col("requester").eq(requester)
                            & same_target
                            & col("superseded_at").is_null()
                            & col("outcome").is_null(),
                    )
                    .update(values! { superseded_at: jiff::Timestamp::now() })
                    .await?;
                if changed != 1 {
                    return Err(laravel::abort_with(
                        409,
                        crate::localization::get("filament-actions::approval.errors.cannot_revise"),
                    ));
                }
            }
            Self::table()
                .insert(values! {
                    id: &id, scope: &self.scope, origin: self.panel.as_deref(), target: target, previous_id: previous,
                    requester: requester, agent: agent, snapshot: &data, requested_at: jiff::Timestamp::now(),
                })
                .await?;
            Ok(())
        })
        .await?;
        Ok(id)
    }

    pub(super) async fn decide(
        &self,
        reviewer: &str,
        id: &str,
        decision: &str,
        explanation: Option<&str>,
        final_input: Option<&Data>,
    ) -> laravel::Result<()> {
        let outcome = final_input.map(|_| "unknown");
        let final_input = final_input.map(encode).transpose()?;
        let changed = self
            .rounds()
            .filter(col("id").eq(id) & col("superseded_at").is_null() & col("decision").is_null())
            .update(values! {
                reviewer: reviewer, decision: decision, explanation: explanation,
                reviewed: final_input, outcome: outcome,
                decided_at: jiff::Timestamp::now(),
            })
            .await?;
        if changed != 1 {
            return Err(laravel::abort_with(
                409,
                crate::localization::get("filament-actions::approval.errors.not_awaiting_review"),
            ));
        }
        Ok(())
    }

    pub(super) async fn check(
        &self,
        requester: &str,
        id: &str,
        snapshot: Option<&Snapshot>,
        lock: bool,
    ) -> laravel::Result<Option<String>> {
        let round = self.get(id, lock).await?;
        if round.origin != self.panel || round.requester != requester {
            return Err(laravel::abort(403));
        }
        if round.superseded_at.is_some() {
            return Err(conflict("filament-actions::approval.errors.superseded"));
        }
        let pending = match round.decision.as_deref() {
            Some("approved") => None,
            Some("rejected") => Some("filament-actions::approval.errors.rejected"),
            Some("changesRequested") => Some("filament-actions::approval.errors.changes_requested"),
            _ => Some("filament-actions::approval.errors.pending"),
        };
        if let Some(message) = pending {
            return Err(conflict(message));
        }
        if let Some(snapshot) = snapshot
            && round.snapshot != encode(snapshot)?
        {
            return Err(conflict("filament-actions::approval.errors.changed"));
        }
        Ok(round.target)
    }

    // A used round can't authorize a new attempt, so its claim stores nothing.
    async fn available(&self, id: &str) -> laravel::Result<()> {
        if self.get(id, false).await?.outcome.is_some() {
            return Err(conflict(UNAVAILABLE));
        }
        Ok(())
    }

    pub(super) async fn reserve(&self, requester: &str, id: &str) -> laravel::Result<()> {
        let changed = self
            .originating_rounds()
            .filter(
                col("id").eq(id)
                    & col("requester").eq(requester)
                    & col("superseded_at").is_null()
                    & col("decision").eq("approved")
                    & col("outcome").is_null(),
            )
            .update(values! { outcome: "unknown" })
            .await?;
        if changed != 1 {
            return Err(conflict(UNAVAILABLE));
        }
        Ok(())
    }

    pub(super) async fn finish(&self, id: &str, outcome: Option<&str>) -> laravel::Result<()> {
        self.rounds()
            .filter(col("id").eq(id) & col("outcome").eq("unknown"))
            .update(values! { outcome: outcome })
            .await?;
        Ok(())
    }
}

type RequestFn = Arc<dyn for<'a> Fn(&'a Context, Data) -> BoxFuture<'a, bool> + Send + Sync>;
type RunFn = Arc<
    dyn Fn(
            Context,
            Data,
            Option<String>,
            CallbackFuture<MethodResponse>,
        ) -> CallbackFuture<MethodResponse>
        + Send
        + Sync,
>;

// The page flow: a submit without `approvalId` records a request and cancels the action.
#[derive(Clone)]
pub(super) struct ApprovalBinding {
    direct: Prop<bool>,
    request: RequestFn,
    // A recordless action runs its approved write here. A record action's lock binding runs it.
    run: Option<RunFn>,
}

impl ApprovalBinding {
    fn page_direct<A: Authenticatable, M: Send + Sync + 'static>(
        required: &Arc<Required<A, M>>,
        key: Option<fn(&M) -> String>,
    ) -> Prop<bool> {
        if !required.has_direct_rule() {
            return false.into();
        }
        let required = Arc::clone(required);
        Prop::from(move |context: Context| {
            let required = Arc::clone(&required);
            async move {
                let Some(user) = context.request().user::<A>().await? else {
                    return Ok(false);
                };
                let Some(key) = key else {
                    return required.direct(&user, None, None).await;
                };
                let Some(record) = context.subject::<M>()? else {
                    return Ok(false);
                };
                required
                    .direct(&user, Some(&record), Some(&key(&record)))
                    .await
            }
        })
    }

    pub(super) fn submit_label(&self, default: &'static str) -> Prop<String> {
        let direct = self.direct.clone();
        Prop::from(move |context: Context| {
            let direct = direct.clone();
            async move {
                if context.arguments().contains_key("approvalId")
                    || direct.resolve(&context).await?
                {
                    Ok(crate::localization::get(default))
                } else {
                    Ok(crate::localization::get(
                        "filament-actions::approval.actions.request.label",
                    ))
                }
            }
        })
    }

    fn previous(context: &Context) -> laravel::Result<Option<String>> {
        match context.arguments().get("previousApprovalId") {
            None => Ok(None),
            Some(Value::String(id)) if is_uuid(id) => Ok(Some(id.clone())),
            Some(_) => Err(laravel::abort(422)),
        }
    }

    pub(super) fn new<A: Authenticatable, M: Model>(
        definition: Arc<Action>,
        resolve: impl Fn(&Context) -> laravel::Result<Arc<Resource<M, A>>> + Send + Sync + 'static,
        required: Arc<Required<A, M>>,
    ) -> Self {
        let direct = Self::page_direct(
            &required,
            Some(|record| M::META.key.get(record).to_string()),
        );
        let request: RequestFn = Arc::new(move |context, data| {
            let resource = resolve(context);
            let (definition, required) = (Arc::clone(&definition), Arc::clone(&required));
            Box::pin(async move {
                let resource = resource?;
                let user = context.request().user::<A>().await?.or_abort(401)?;
                let subject = context.subject::<M>()?.or_abort(404)?;
                let key = M::META.key.get(&subject).clone();
                let identifier = context
                    .arguments()
                    .get("readIdentifier")
                    .map(|value| value.as_str().unwrap_or_default());
                let required = required.for_parent(definition.parent(&resource, context, None)?);
                let review = required.review(resource.as_ref());
                if required.reviewer_applies() && identifier.is_some() {
                    return Err(laravel::abort(422));
                }
                if required
                    .can_submit_directly(&user, Some(&subject), Some(&key.to_string()), Some(&data))
                    .await?
                {
                    return Ok(true);
                }
                if context.record_action.is_some() {
                    let record = resource.resolve(&user, &key.to_string(), false).await?;
                    if record.__connection().name() != subject.__connection().name() {
                        return Err(laravel::abort(404));
                    }
                }
                // Submitting again replaces the requester's open request, so an earlier approval
                // stops being current.
                let previous = match Self::previous(context)? {
                    Some(previous) => Some(previous),
                    None => review.open_request(&user, &*subject).await?,
                };
                request_record(
                    &definition,
                    &review,
                    &resource,
                    &user,
                    key,
                    data,
                    previous.as_deref(),
                    identifier,
                )
                .await?;
                Ok(false)
            })
        });
        Self {
            direct,
            request,
            run: None,
        }
    }

    pub(super) fn recordless<A: Authenticatable>(
        definition: Arc<Action>,
        owner: Option<Arc<dyn Owner<A>>>,
        required: Arc<Required<A, ()>>,
    ) -> Self {
        let direct = Self::page_direct(&required, None);
        let scope = Arc::new((required, owner));
        let source = Arc::clone(&scope);
        let request: RequestFn = Arc::new(move |context, data| {
            let scope = Arc::clone(&source);
            Box::pin(async move {
                let user = context.request().user::<A>().await?.or_abort(401)?;
                let review = scope.0.recordless(scope.1.as_deref());
                if scope
                    .0
                    .can_submit_directly(&user, None, None, Some(&data))
                    .await?
                {
                    return Ok(true);
                }
                let previous = Self::previous(context)?;
                review
                    .request(&user, Snapshot::recordless(data), previous.as_deref())
                    .await?;
                Ok(false)
            })
        });
        let run: RunFn = Arc::new(move |context, data, id, execute| {
            let (scope, definition) = (Arc::clone(&scope), Arc::clone(&definition));
            Box::pin(async move {
                let user = context.request().user::<A>().await?.or_abort(401)?;
                let review = scope.0.recordless(scope.1.as_deref());
                let Some(id) = id else {
                    scope
                        .0
                        .require_direct(&user, None, None, Some(&data))
                        .await?;
                    return approved(&definition, execute).await;
                };
                let run = async {
                    // Feedback is a normal return, so the write and the round's outcome commit.
                    match execute.await {
                        Err(error)
                            if matches!(
                                error.downcast_ref::<ActionStop>(),
                                None | Some(ActionStop::Halt(_) | ActionStop::Cancel)
                            ) =>
                        {
                            Err(error)
                        }
                        result => Ok(result),
                    }
                };
                let snapshot = Snapshot::recordless(data);
                Box::pin(run_approved_recordless(
                    &definition,
                    &review,
                    &user,
                    &id,
                    snapshot,
                    run,
                    page_outcome,
                ))
                .await?
            })
        });
        Self {
            direct,
            request,
            run: Some(run),
        }
    }

    // Runs a recordless action's approved submit inside the checked write.
    pub(super) fn wrap_run(&self, method: &mut Method, validated: bool) {
        let Some(run) = self.run.clone() else {
            return;
        };
        let execute = Arc::clone(&method.function);
        method.function = Arc::new(move |context, arguments| {
            let mount = if validated {
                context.arguments()
            } else {
                &arguments
            };
            let id = mount
                .get("approvalId")
                .and_then(Value::as_str)
                .map(str::to_owned);
            let data = if validated {
                arguments.clone()
            } else {
                Data::new()
            };
            let future = execute(context.clone(), arguments);
            run(context, data, id, future)
        });
    }

    // Wraps every shared action, so one without an approval refuses `approvalId`.
    pub(super) fn wrap(
        method: &mut Method,
        binding: Option<Self>,
        validated: bool,
        registered: Arc<dyn Fn(&Actions) -> bool + Send + Sync>,
    ) {
        let execute = Arc::clone(&method.function);
        method.function = Arc::new(move |mut context, arguments| {
            let execute = Arc::clone(&execute);
            let binding = binding.clone();
            let registered = registered(&context.panel.shared_actions);
            Box::pin(async move {
                if !registered {
                    return Err(laravel::abort(404));
                }
                if !validated {
                    context = context.with_arguments(arguments.clone());
                }
                let approval = context.arguments().get("approvalId");
                let Some(binding) = binding else {
                    if approval.is_some() {
                        return Err(laravel::abort(409));
                    }
                    return execute(context, arguments).await;
                };
                // Round IDs are UUIDs, so anything else is invalid input rather than a missing round.
                match approval {
                    Some(Value::String(id)) if is_uuid(id) => {
                        return execute(context, arguments).await;
                    }
                    Some(_) => return Err(laravel::abort(422)),
                    None => {}
                }
                let data = if validated {
                    arguments.clone()
                } else {
                    Data::new()
                };
                if (binding.request)(&context, data).await? {
                    return execute(context, arguments).await;
                }
                Notification::new()
                    .id("filament:approval-requested")
                    .title(crate::localization::get(
                        "filament-actions::approval.notifications.requested.title",
                    ))
                    .success()
                    .send(context.request())
                    .await?;
                // The action hasn't run, so close the modal without its success feedback or redirect.
                Err(ActionStop::Cancel.into())
            })
        });
    }
}

// Accepted background work uses the approval, but its outcome is settled later.
pub(super) fn direct_outcome<R: 'static>(result: &R) -> &'static str {
    let receipt = (result as &dyn Any).downcast_ref::<ActionReceipt>();
    if receipt.is_some_and(|receipt| receipt.outcome == "accepted") {
        "accepted"
    } else {
        "success"
    }
}

pub(super) fn page_outcome<T>(result: &laravel::Result<T>) -> &'static str {
    match result {
        Ok(_) => "success",
        Err(error) => error
            .downcast_ref::<ActionStop>()
            .map_or("unknown", |stop| stop.feedback().0),
    }
}

impl fmt::Debug for ApprovalBinding {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ApprovalBinding")
            .finish_non_exhaustive()
    }
}

fn is_uuid(id: &str) -> bool {
    id.parse::<Uuid>().is_ok()
}

fn to_object<I: Serialize + ?Sized>(input: &I) -> laravel::Result<Data> {
    match serde_json::to_value(input)? {
        Value::Object(data) => Ok(data),
        _ => Err(laravel::abort(422)),
    }
}

fn encode(value: &impl Serialize) -> laravel::Result<String> {
    let mut value = serde_json::to_value(value)?;
    value.sort_all_objects();
    Ok(serde_json::to_string(&value)?)
}
