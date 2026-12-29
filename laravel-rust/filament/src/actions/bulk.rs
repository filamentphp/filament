use std::fmt;
use std::future::IntoFuture;

use laravel::auth::Authenticatable;
use laravel::db::{AfterCommitError, DatabaseError};
use laravel::model::Model;
use laravel::validation::InvalidInput;
use laravel_core::error::ErrorInternals;
use serde::Serialize;
use serde::de::IgnoredAny;
use serde_json::Value;

use super::approval::{
    ApprovalRequest, ensure_approved, finish_bulk, request_approval_first, run_approved_target,
};
use super::handle::UiHandler;
use super::receipts::Pending;
use super::{ActionHandle, StaleRecord};
use crate::forms::BoxFuture;
use crate::resources::{AttributeName, RecordSelection, Resource};

/// Return `Err(ActionFailed.into())` when the handler knows the operation failed.
#[derive(Debug)]
pub struct ActionFailed;

impl ActionFailed {
    // Only a refusal of the built-in statement confirms failure. Custom handlers,
    // hooks and commits may fail after an external effect.
    pub(crate) fn database_refusal(error: laravel::Error, failure: Option<&str>) -> laravel::Error {
        if let Some(failure) = failure
            && let Some(DatabaseError::Database(server)) = error.downcast_ref()
            && !server.is_lost_connection()
            && !error.status().is_client_error()
        {
            laravel::report(error);
            return laravel::Error::wrap(Self, crate::localization::get(failure));
        }
        error
    }
}

impl fmt::Display for ActionFailed {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str(&crate::localization::get(
            "filament-actions::feedback.failure",
        ))
    }
}

impl std::error::Error for ActionFailed {}

/// The outcome for one selected record.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
pub enum BulkStatus {
    /// The handler succeeded and the transaction committed.
    Completed,
    /// The record was missing, out of scope, stale, denied or invalid.
    Rejected,
    /// The handler reported a confirmed failure and the transaction rolled back.
    Failed,
    /// The outcome could not be confirmed.
    Unknown,
    /// Processing stopped before this record.
    Unattempted,
}

impl BulkStatus {
    fn from_result(result: laravel::Result<()>) -> Self {
        let Err(error) = result else {
            return Self::Completed;
        };
        if !error.is::<AfterCommitError>() {
            if error.is::<ActionFailed>() {
                return Self::Failed;
            }
            if error.is::<StaleRecord>()
                || error.is::<InvalidInput>()
                || matches!(error.status().as_u16(), 401 | 403 | 404 | 422)
            {
                return Self::Rejected;
            }
        }
        laravel::report(error);
        Self::Unknown
    }
}

/// The result of a bulk action for one original key.
#[derive(Debug, Serialize)]
pub struct BulkResult {
    /// The record's key as a string.
    pub key: String,
    /// The outcome after the transaction ended.
    pub status: BulkStatus,
}

type Continue<'a> = Box<dyn FnMut(&BulkResult) -> bool + Send + 'a>;
type Filters = Vec<(AttributeName<String>, Value)>;
type Execute<'a> = Box<
    dyn FnOnce(Continue<'a>, Option<Filters>, Option<String>) -> BoxFuture<'a, Vec<BulkResult>>
        + Send
        + 'a,
>;

/// A pending bulk operation on a server-side selection.
#[must_use = "the action only runs when awaited"]
pub struct RunBulk<'a> {
    execute: Execute<'a>,
    proceed: Continue<'a>,
    filters: Option<Filters>,
    approval: Option<String>,
}

impl<'a> RunBulk<'a> {
    /// Replaces the default decision to stop after a failed or unknown result.
    pub fn continue_using(mut self, decision: impl FnMut(&BulkResult) -> bool + Send + 'a) -> Self {
        self.proceed = Box::new(decision);
        self
    }

    /// Supplies a current filter to compare against the selection before writing.
    pub fn filter(
        mut self,
        name: impl Into<AttributeName<String>>,
        value: impl Into<Value>,
    ) -> Self {
        self.filters
            .get_or_insert_default()
            .push((name.into(), value.into()));
        self
    }

    /// Requires the selection to have no active filters.
    pub fn without_filters(mut self) -> Self {
        self.filters = Some(Vec::new());
        self
    }

    /// Runs with an approved request for exactly this selection and input.
    pub fn approval<A, M>(mut self, approval: &ApprovalRequest<'_, A, M>) -> Self {
        self.approval = Some(approval.id.clone());
        self
    }
}

impl fmt::Debug for RunBulk<'_> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("RunBulk").finish_non_exhaustive()
    }
}

impl<'a> IntoFuture for RunBulk<'a> {
    type Output = laravel::Result<Vec<BulkResult>>;
    type IntoFuture = BoxFuture<'a, Vec<BulkResult>>;

    fn into_future(self) -> Self::IntoFuture {
        (self.execute)(self.proceed, self.filters, self.approval)
    }
}

impl<F, A: Authenticatable, M: Model + Serialize, R: 'static> ActionHandle<F, ((A, M), (), R)>
where
    F: for<'u> UiHandler<'u, A, (M,), (), IgnoredAny, R> + Send + Sync,
{
    /// Runs this registered record handler once per selected key, without input.
    pub fn run_bulk<'a>(
        &'a self,
        resource: &'a Resource<M, A>,
        access: &'a A,
        selection: &'a RecordSelection<M, A>,
    ) -> RunBulk<'a> {
        self.bulk(resource, access, selection, IgnoredAny)
    }
}

impl<F, A: Authenticatable, M: Model + Serialize, I: Clone + Send + Sync + 'static, R: 'static>
    ActionHandle<F, ((A, M), (I,), R)>
where
    F: for<'u> UiHandler<'u, A, (M,), (I,), I, R> + Send + Sync,
{
    /// Runs this registered handler with a copy of the input for each selected key.
    pub fn run_bulk<'a>(
        &'a self,
        resource: &'a Resource<M, A>,
        access: &'a A,
        selection: &'a RecordSelection<M, A>,
        input: I,
    ) -> RunBulk<'a> {
        self.bulk(resource, access, selection, input)
    }
}

impl<F, A: Authenticatable, M: Model + Serialize, Args, R: 'static>
    ActionHandle<F, ((A, M), Args, R)>
{
    pub(super) fn bulk<'a, I: Clone + Send + Sync + 'static>(
        &'a self,
        resource: &'a Resource<M, A>,
        access: &'a A,
        selection: &'a RecordSelection<M, A>,
        input: I,
    ) -> RunBulk<'a>
    where
        F: for<'u> UiHandler<'u, A, (M,), Args, I, R> + Send + Sync,
    {
        RunBulk {
            filters: None,
            approval: None,
            proceed: Box::new(|result| {
                matches!(result.status, BulkStatus::Completed | BulkStatus::Rejected)
            }),
            execute: Box::new(move |mut proceed, filters, approval| {
                Box::pin(async move {
                    self.require(resource)?;
                    selection.verify(resource, access, filters.as_ref()).await?;
                    let rules = self.action.approval::<A, M>()?;
                    let approved = match (&rules, approval) {
                        (None, None) => None,
                        (None, Some(_)) => return Err(laravel::abort(409)),
                        (Some(rules), _) if rules.reviewer_applies() => {
                            return Err(laravel::abort(409));
                        }
                        (Some(rules), None) if rules.has_direct_rule() => None,
                        (Some(_), None) => return Err(request_approval_first()),
                        (Some(rules), Some(id)) => {
                            let review = rules.review(resource);
                            let input = rules.input(&input)?;
                            let (requester, snapshot) =
                                selection.approved(&review, access, &id, input).await?;
                            Some((review, requester, snapshot, id))
                        }
                    };
                    let required = self.action.requires_read_identifier;
                    let mut results = Vec::with_capacity(selection.targets.len());
                    let mut running = true;
                    let mut attempted = false;
                    for (name, (key, identifier)) in &selection.targets {
                        let mut result = BulkResult {
                            key: name.clone(),
                            status: BulkStatus::Unattempted,
                        };
                        if running {
                            let identifier = if required {
                                identifier.as_deref()
                            } else {
                                None
                            };
                            let mut invoke = async |model| {
                                ensure_approved(&self.action)?;
                                attempted = true;
                                Pending::bulk(async {
                                    self.handler.invoke(access, (model,), input.clone()).await
                                })
                                .await?;
                                Ok(())
                            };
                            let outcome = selection
                                .run(resource, access, key, required, identifier, async |model| {
                                    let Some((review, requester, snapshot, id)) = &approved else {
                                        if let Some(rules) = &rules {
                                            rules
                                                .direct_record(
                                                    &self.action,
                                                    resource,
                                                    access,
                                                    &model,
                                                    &rules.input(&input)?,
                                                )
                                                .await?;
                                            return super::approval::approved(
                                                &self.action,
                                                invoke(model),
                                            )
                                            .await;
                                        }
                                        return invoke(model).await;
                                    };
                                    let round = (requester.as_str(), snapshot, id.as_str());
                                    run_approved_target(
                                        &self.action,
                                        review,
                                        access,
                                        model,
                                        round,
                                        invoke,
                                    )
                                    .await
                                })
                                .await;
                            result.status = BulkStatus::from_result(outcome);
                            running = proceed(&result);
                        }
                        results.push(result);
                    }
                    if let Some((review, _, _, id)) = &approved {
                        finish_bulk(review, id, attempted, &results).await?;
                    }
                    Ok(results)
                })
            }),
        }
    }
}
