use std::fmt;
use std::future::{IntoFuture, Ready, ready};
use std::marker::PhantomData;
use std::sync::Arc;

use laravel::auth::Authenticatable;
use laravel::db::{AfterCommitError, DatabaseError, ErrorKind};
use laravel::model::Model;
use laravel::validation::InvalidInput;
use laravel_core::error::ErrorInternals;
use serde::Serialize;
use serde::de::IgnoredAny;
use serde_json::Value;

use super::approval::{
    ApprovalConflict, ApprovalRequest, approved, check_approved_target, ensure_approved,
    finish_bulk, request_approval_first,
};
use super::handle::UiHandler;
use super::receipts::Pending;
use super::{Action, ActionHandle, StaleRecord};
use crate::Context;
use crate::context::ActionStop;
use crate::forms::BoxFuture;
use crate::resources::{AttributeName, RecordSelection, Resource, selection_limit};

const MAX_BULK_RECORDS: usize = 250;
type SelectionHandler<A, M, I> =
    dyn for<'a> Fn(&'a A, Vec<M>, I) -> BoxFuture<'a, ()> + Send + Sync;

// A selection-only handle has no single-record `run()` or `request_approval()`.
#[doc(hidden)]
#[derive(Debug)]
pub struct BulkOnly<I>(PhantomData<fn() -> I>);

impl<I> Default for BulkOnly<I> {
    fn default() -> Self {
        Self(PhantomData)
    }
}

impl<'a, A: 'a, M, Args, I> UiHandler<'a, A, (M,), Args, I, ()> for BulkOnly<I> {
    type Future = Ready<laravel::Result<()>>;

    fn invoke(&self, _: &'a A, _: (M,), _: I) -> Self::Future {
        ready(Err(laravel::Error::msg(
            "a bulk handler requires a selection",
        )))
    }
}

impl Action {
    pub(super) fn check_bulk_limit(&self, count: usize) -> laravel::Result<()> {
        if self.bulk_handler.is_some() && count > MAX_BULK_RECORDS {
            return Err(selection_limit(MAX_BULK_RECORDS));
        }
        Ok(())
    }
}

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

    /// Reports why a write failed and returns the `failure` message for the user. A deliberate
    /// `ActionFailed` isn't reported. In debug mode, an error that isn't a write refusal returns
    /// unchanged, so the request fails.
    pub(crate) fn fail_write(error: laravel::Error, failure: &str) -> laravel::Error {
        if Self::surfaces(&error) {
            return error;
        }
        if !error.is::<Self>() {
            laravel::report(error);
        }
        ActionStop::Failure(crate::localization::get(failure)).into()
    }

    /// Whether debug mode lets `error` fail the request: an unexpected server error, not a
    /// deliberate stop or a write refusal.
    pub(crate) fn surfaces(error: &laravel::Error) -> bool {
        laravel::config().app.debug
            && error.status().is_server_error()
            && !error.is::<Self>()
            && !error.is::<ActionStop>()
            && !is_write_refusal(error)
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

/// Whether the database refused the write because of its data, which the UI can explain.
fn is_write_refusal(error: &laravel::Error) -> bool {
    let Some(DatabaseError::Database(server)) = error.downcast_ref() else {
        return false;
    };
    matches!(
        server.kind,
        ErrorKind::UniqueViolation
            | ErrorKind::ForeignKeyViolation
            | ErrorKind::CheckViolation
            | ErrorKind::NotNullViolation
    ) || server.code.as_deref().is_some_and(|code| match code.len() {
        // SQLSTATE classes 22 and 23 are data and integrity constraint violations.
        5 => code.starts_with("22") || code.starts_with("23"),
        // SQLite's extended codes for `SQLITE_TOOBIG` and `SQLITE_CONSTRAINT`, such as a trigger's `RAISE()`.
        _ => code.parse::<i32>().is_ok_and(|code| matches!(code & 0xff, 18 | 19)),
    })
}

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
    pub(crate) fn from_result(result: laravel::Result<()>) -> Self {
        let Err(error) = result else {
            return Self::Completed;
        };
        if !error.is::<AfterCommitError>() {
            if error.is::<ActionFailed>() {
                return Self::Failed;
            }
            if error.is::<StaleRecord>()
                || error.is::<ApprovalConflict>()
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
    dyn FnOnce(
            Option<Continue<'a>>,
            Option<Filters>,
            Option<String>,
        ) -> BoxFuture<'a, Vec<BulkResult>>
        + Send
        + 'a,
>;

/// A pending bulk operation on a server-side selection.
#[must_use = "the action only runs when awaited"]
pub struct RunBulk<'a> {
    execute: Execute<'a>,
    proceed: Option<Continue<'a>>,
    filters: Option<Filters>,
    approval: Option<String>,
}

impl<'a> RunBulk<'a> {
    /// Replaces the default decision to stop after a failed or unknown result.
    pub fn continue_using(mut self, decision: impl FnMut(&BulkResult) -> bool + Send + 'a) -> Self {
        self.proceed = Some(Box::new(decision));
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
    /// Runs the registered action on the selection, without input.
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
    /// Runs the registered action on the selection with the supplied input.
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

impl<F, A: Authenticatable, M: Model + Serialize, Args: 'static, R: 'static>
    ActionHandle<F, ((A, M), Args, R)>
{
    /// Replaces per-record bulk execution without changing the single-record handler.
    #[must_use]
    pub fn bulk_handler<I: 'static>(
        mut self,
        handler: impl for<'a> UiHandler<'a, A, (Vec<M>,), Args, I, ()> + Send + Sync + 'static,
    ) -> Self {
        let invoke: Box<SelectionHandler<A, M, I>> = Box::new(move |access, records, input| {
            Box::pin(handler.invoke(access, (records,), input))
        });
        Arc::make_mut(&mut self.action).bulk_handler = Some(Arc::new(invoke));
        self
    }

    /// Restores per-record bulk execution before registration.
    #[must_use]
    pub fn without_bulk_handler(mut self) -> Self {
        Arc::make_mut(&mut self.action).bulk_handler = None;
        self
    }

    #[expect(
        clippy::too_many_lines,
        reason = "both execution modes share the same approval reservation and settlement"
    )]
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
            proceed: None,
            execute: Box::new(move |mut proceed, filters, approval| {
                Box::pin(async move {
                    self.require(resource)?;
                    selection.verify(resource, access, filters.as_ref()).await?;
                    self.action.check_bulk_limit(selection.targets.len())?;
                    let together = self
                        .action
                        .bulk_handler
                        .as_ref()
                        .map(|handler| {
                            handler
                                .downcast_ref::<Box<SelectionHandler<A, M, I>>>()
                                .ok_or_else(|| {
                                    laravel::Error::msg(
                                        "the bulk handler does not match this action",
                                    )
                                })
                        })
                        .transpose()?;
                    if together.is_some() && proceed.is_some() {
                        return Err(laravel::Error::msg(
                            "continue_using() requires per-record execution",
                        ));
                    }
                    let rules = self.action.approval::<A, M>()?;
                    let data = rules
                        .as_ref()
                        .map(|rules| rules.input(&input))
                        .transpose()?;
                    let round = match (&rules, approval) {
                        (None, None) => None,
                        (None, Some(_)) => return Err(laravel::abort(409)),
                        (Some(rules), _) if rules.reviewer_applies() => {
                            return Err(laravel::abort(409));
                        }
                        (Some(rules), None) if rules.has_direct_rule() => None,
                        (Some(_), None) => return Err(request_approval_first()),
                        (Some(rules), Some(id)) => {
                            let review = rules.review(resource);
                            let (requester, snapshot) = selection
                                .approved(&review, access, &id, data.clone().unwrap_or_default())
                                .await?;
                            Some((review, requester, snapshot, id))
                        }
                    };
                    let required = self.action.requires_read_identifier;
                    let mut results = Vec::with_capacity(selection.targets.len());
                    let mut running = true;
                    let mut attempted = false;
                    let check = async |model: &M| {
                        if let Some((review, requester, snapshot, id)) = &round {
                            check_approved_target(review, access, model, (requester, snapshot, id))
                                .await?;
                        } else if let Some(rules) = &rules {
                            rules
                                .direct_record(&self.action, resource, access, model, data.as_ref())
                                .await?;
                        }
                        Ok::<_, laravel::Error>(())
                    };
                    let mut invoke = async |records: Vec<M>| {
                        let run = approved(&self.action, async {
                            ensure_approved(&self.action)?;
                            attempted = true;
                            if let Some(handler) = together {
                                Pending::bulk(handler(access, records, input.clone())).await?;
                            } else {
                                for model in records {
                                    Pending::bulk(self.handler.invoke(
                                        access,
                                        (model,),
                                        input.clone(),
                                    ))
                                    .await?;
                                }
                            }
                            Ok(())
                        });
                        if let Some((review, _, _, id)) = &round {
                            return review.attribute(access, id, async || run.await).await?;
                        }
                        run.await
                    };
                    if together.is_some() && !selection.targets.is_empty() {
                        let outcome = selection
                            .run_together(resource, access, required, async |models| {
                                let context = Context::for_caller(access).await?;
                                for model in &models {
                                    check(model).await?;
                                    self.action.authorize_selected(&context, model).await?;
                                }
                                invoke(models).await
                            })
                            .await;
                        let status = BulkStatus::from_result(outcome);
                        results.extend(selection.targets.keys().map(|key| BulkResult {
                            key: key.clone(),
                            status,
                        }));
                    } else {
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
                                let outcome = selection
                                    .run(
                                        resource,
                                        access,
                                        key,
                                        required,
                                        identifier,
                                        async |model| {
                                            check(&model).await?;
                                            invoke(vec![model]).await
                                        },
                                    )
                                    .await;
                                result.status = BulkStatus::from_result(outcome);
                                running = proceed.as_mut().map_or(
                                    matches!(
                                        result.status,
                                        BulkStatus::Completed | BulkStatus::Rejected
                                    ),
                                    |decision| decision(&result),
                                );
                            }
                            results.push(result);
                        }
                    }
                    if let Some((review, _, _, id)) = &round {
                        finish_bulk(review, id, attempted, &results).await?;
                    }
                    Ok(results)
                })
            }),
        }
    }
}
