use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Ability, Access, Authenticatable};
use laravel::model::Model;
use laravel::str::Str;
use serde::Serialize;
use serde::de::IgnoredAny;

use super::bulk_action::{RecordSettings, bulk_action_methods, record_authorization};
use super::delete_action::{Callback, callback};
use super::handle::UiHandler;
use super::{Action, ActionGroupItem, ActionRecords, BulkResult, BulkStatus};
use super::{DeleteAction, Pending};
use crate::forms::{BoxFuture, CallbackFuture};
use crate::props::Prop;
use crate::resources::Resource;
use crate::schemas::{Component, Method, Modal};
use crate::tables::BulkSelection;
use crate::tree::lock;
use crate::{Color, Context, Heroicon, localization};

const TRANSLATIONS: &str = "filament-actions::delete.multiple";
const FAILURE: &str = "filament-actions::delete.single.failure";
/// Why a bulk delete without its own writes can't run a resource's registered `delete`.
const MISMATCHED: &str =
    "the registered action [delete] must be a DeleteAction for the bulk action to run it";

type SelectionCallback<M> = Arc<dyn Fn(Context, Vec<M>) -> BoxFuture<'static, ()> + Send + Sync>;
/// A resource and the delete action it registers.
type Registered<'b, M, A> = (&'b Resource<M, A>, &'b DeleteAction<M, A>);

/// Deletes the records selected in a table, checking each record's delete access.
pub struct DeleteBulkAction<M: Model, A> {
    action: Action,
    deselect: Prop<bool>,
    records: RecordSettings,
    before: Option<Callback<M, A>>,
    using: Option<Callback<M, A>>,
    after: Option<Callback<M, A>>,
    callback: Option<SelectionCallback<M>>,
    without_fetching_reason: Option<String>,
    failure_title: Option<FailureTitle>,
}

impl<M: Model + Serialize, A: Authenticatable> DeleteBulkAction<M, A> {
    /// Creates the `delete` bulk action with a confirmation dialog.
    #[must_use]
    pub fn new() -> Self {
        let modal = Modal::new()
            .icon(Heroicon::OutlinedTrash)
            .heading(Prop::from(heading::<M, A>))
            .submit_action_label(Prop::translated(
                "filament-actions::delete.multiple.modal.actions.delete.label",
            ));
        let action = Action::new("delete")
            .label(Prop::translated("filament-actions::delete.multiple.label"))
            .color(Color::Danger)
            .icon(|context: Context| async move {
                Ok(if context.in_menu {
                    Heroicon::Trash.as_str().to_owned()
                } else {
                    String::new()
                })
            })
            .requires_confirmation(true)
            .modal(modal)
            .success_notification_title(Prop::translated(
                "filament-actions::delete.multiple.notifications.deleted.title",
            ));
        Self {
            action,
            deselect: true.into(),
            records: RecordSettings::default(),
            before: None,
            using: None,
            after: None,
            callback: None,
            without_fetching_reason: None,
            failure_title: None,
        }
    }

    bulk_action_methods!();

    /// Replaces each record's delete access check. Denied records are reported as rejected.
    ///
    /// The check returns `bool` or [`Access`]. A query table without a resource requires it.
    #[must_use]
    pub fn authorize_individual_records<Marker: 'static>(
        mut self,
        ability: impl for<'a> Ability<A, &'a M, Marker> + 'static,
    ) -> Self {
        self.records.authorize = Some(record_authorization(ability));
        self
    }

    /// Runs before each record is deleted, inside its transaction.
    #[must_use]
    pub fn before(
        mut self,
        hook: impl for<'a> UiHandler<'a, A, (M,), (), IgnoredAny, ()> + Send + Sync + 'static,
    ) -> Self {
        self.before = Some(callback(hook));
        self
    }

    /// Replaces the model's delete operation for each record, inside its transaction.
    #[must_use]
    pub fn using(
        mut self,
        handler: impl for<'a> UiHandler<'a, A, (M,), (), IgnoredAny, ()> + Send + Sync + 'static,
    ) -> Self {
        self.using = Some(callback(handler));
        self
    }

    /// Runs after each record is deleted, inside its transaction.
    #[must_use]
    pub fn after(
        mut self,
        hook: impl for<'a> UiHandler<'a, A, (M,), (), IgnoredAny, ()> + Send + Sync + 'static,
    ) -> Self {
        self.after = Some(callback(hook));
        self
    }

    /// Processes the selected records that pass their delete access check yourself, once or
    /// once per chunk.
    #[must_use]
    pub fn action<Fut>(
        mut self,
        handler: impl Fn(Context, Vec<M>) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.callback = Some(Arc::new(move |context, records| {
            Box::pin(handler(context, records))
        }));
        self
    }

    /// Deletes the selected records that match the table's query with one query per chunk,
    /// without loading them. Explain why skipping the per-record checks, model events and hooks
    /// is safe.
    ///
    /// # Panics
    /// Panics for a blank reason.
    #[must_use]
    pub fn without_fetching_selected_records(mut self, reason: impl Into<String>) -> Self {
        let reason = reason.into();
        assert!(
            !reason.trim().is_empty(),
            "explain why skipping per-record checks and model events is safe"
        );
        self.without_fetching_reason = Some(reason);
        self
    }

    /// Replaces the title of the summary shown when some records weren't deleted, such as
    /// “Deleted 3 of 5.”
    #[must_use]
    pub fn failure_notification_title(mut self, title: impl Into<FailureTitle>) -> Self {
        self.failure_title = Some(title.into());
        self
    }

    fn run<'b, T: Send + Sync + 'static>(
        &'b self,
        context: &'b Context,
        selection: &'b BulkSelection<'b, M, T>,
        resource: Option<&'b Resource<M, A>>,
        access: &'b A,
    ) -> BoxFuture<'b, (Vec<BulkResult>, usize)> {
        Box::pin(async move {
            let chunk_size = self.records.chunk_size(context).await?;
            if self.without_fetching_reason.is_some() {
                return Ok((Self::delete_selected(selection, chunk_size).await?, 0));
            }
            if self.records.authorize.is_none() && resource.is_none() {
                return Err(laravel::Error::msg(
                    "a delete bulk action on a query table needs authorize_individual_records()",
                ));
            }
            let caller = &*selection.access;
            if let Some(handler) = &self.callback {
                return selection
                    .run_callback(
                        chunk_size,
                        |model| self.record_access(context, caller, resource, access, model),
                        |models| Box::pin(Pending::bulk(handler(context.clone(), models))),
                    )
                    .await;
            }

            if self.runs_registered()
                && let Some(resource) = resource
                && resource.delete_write.is_none()
                && resource.actions.definition("delete").is_some()
            {
                return Err(laravel::Error::msg(MISMATCHED));
            }
            selection.ensure_independent()?;
            let required = self
                .registered(resource)
                .is_some_and(|(_, delete)| delete.action.requires_read_identifier);
            let mut results = Vec::new();
            let mut denied = 0;
            let mut running = true;
            for name in selection.keys() {
                let status = if running {
                    let mut refused = false;
                    let outcome = selection
                        .run(name, required, async |model: M| {
                            self.delete_record(
                                context,
                                caller,
                                resource,
                                access,
                                model,
                                &mut refused,
                            )
                            .await
                        })
                        .await;
                    let forbidden = outcome
                        .as_ref()
                        .is_err_and(|error| error.status().as_u16() == 403);
                    let status = BulkStatus::from_result(outcome);
                    if status == BulkStatus::Rejected && (refused || forbidden) {
                        denied += 1;
                    }
                    // A record that couldn't be deleted doesn't affect the others.
                    running = status != BulkStatus::Unknown;
                    status
                } else {
                    BulkStatus::Unattempted
                };
                results.push(BulkResult {
                    key: name.clone(),
                    status,
                });
            }
            Ok((results, denied))
        })
    }

    /// Without its own writes, the bulk action runs the resource's registered delete, with its
    /// hooks and approval.
    fn registered<'b>(&self, resource: Option<&'b Resource<M, A>>) -> Option<Registered<'b, M, A>> {
        let resource = resource.filter(|_| self.runs_registered())?;
        Some((resource, resource.delete_write.as_deref()?))
    }

    /// Deletes one locked record of the selection. `refused` records a denied delete access.
    fn delete_record<'b, T: Send + Sync + 'static>(
        &'b self,
        context: &'b Context,
        caller: &'b T,
        resource: Option<&'b Resource<M, A>>,
        access: &'b A,
        model: M,
        refused: &'b mut bool,
    ) -> BoxFuture<'b, ()> {
        Box::pin(async move {
            let registered = self.registered(resource);
            let decision = match registered {
                Some((resource, _)) => {
                    resource
                        .delete_authorization_response(access, &model)
                        .await?
                }
                None => {
                    self.record_access(context, caller, resource, access, model.clone())
                        .await?
                }
            };
            if !decision.allowed() {
                *refused = true;
                return decision.authorize();
            }
            // A bulk run reports a database refusal as a failed record.
            let Some((resource, delete)) = registered else {
                let own = DeleteAction::for_bulk(
                    self.before.clone(),
                    self.using.clone(),
                    self.after.clone(),
                );
                let records = ActionRecords {
                    resource,
                    access,
                    context,
                };
                return Pending::bulk(own.process_record(&records, model, None, true)).await;
            };
            let record = Context::current().for_action_record(None, model.clone());
            if !delete.action.is_authorized(&record).await? {
                return Err(laravel::abort(403));
            }
            Pending::bulk(delete.execute_locked(resource, access, model, None, true, |_| Ok(())))
                .await
        })
    }

    /// Checks the record's delete access, or the check that replaces it.
    fn record_access<'b, T: Send + Sync + 'static>(
        &'b self,
        context: &'b Context,
        caller: &'b T,
        resource: Option<&'b Resource<M, A>>,
        access: &'b A,
        model: M,
    ) -> BoxFuture<'b, Access> {
        Box::pin(async move {
            match (&self.records.authorize, resource) {
                (Some(authorize), _) => authorize(context, caller, &model).await,
                (None, Some(resource)) => {
                    resource.delete_authorization_response(access, &model).await
                }
                (None, None) => Ok(Access::from(false)),
            }
        })
    }

    async fn delete_selected<T: Send + Sync + 'static>(
        selection: &BulkSelection<'_, M, T>,
        chunk_size: Option<usize>,
    ) -> laravel::Result<Vec<BulkResult>> {
        selection.ensure_independent()?;
        let names: Vec<&String> = selection.keys().collect();
        let mut results = Vec::with_capacity(names.len());
        let mut running = true;
        for chunk in names.chunks(chunk_size.unwrap_or(names.len()).max(1)) {
            if !running {
                results.extend(chunk.iter().map(|&name| BulkResult {
                    key: name.clone(),
                    status: BulkStatus::Unattempted,
                }));
                continue;
            }
            match selection.delete_keys(chunk, FAILURE).await {
                Ok(deleted) => results.extend(chunk.iter().map(|&name| BulkResult {
                    key: name.clone(),
                    status: if deleted.contains(name) {
                        BulkStatus::Completed
                    } else {
                        BulkStatus::Rejected
                    },
                })),
                Err(error) => {
                    // A commit error leaves the chunk's outcome unknown.
                    let status = BulkStatus::from_result(Err(error));
                    running = status != BulkStatus::Unknown;
                    results.extend(chunk.iter().map(|&name| BulkResult {
                        key: name.clone(),
                        status,
                    }));
                }
            }
        }
        Ok(results)
    }

    fn writes(&self) -> bool {
        self.using.is_some() || self.before.is_some() || self.after.is_some()
    }

    /// Whether the bulk action has none of its own write settings, so it runs the registered
    /// delete on a resource that has one.
    fn runs_registered(&self) -> bool {
        !self.writes()
            && self.records.authorize.is_none()
            && self.callback.is_none()
            && self.without_fetching_reason.is_none()
    }

    /// Why inspection can't tell what a placement attached to the registered delete writes.
    fn placement_handler(&self) -> Option<String> {
        if let Some(reason) = &self.without_fetching_reason {
            return Some(format!(
                "without_fetching_selected_records() deletes the selection with one query, without per-record checks or model events: {reason}"
            ));
        }
        (self.writes() || self.records.authorize.is_some()).then(|| {
            "The bulk action runs its own write with `using()`, `before()`, `after()` or `authorize_individual_records()`, without the registered action's hooks or approval.".to_owned()
        })
    }

    /// Summarizes a run in which some records weren't deleted, unless an outcome is unknown.
    async fn message(
        &self,
        context: &Context,
        results: &[BulkResult],
        denied: usize,
    ) -> Option<String> {
        let total = results.len();
        let completed = results
            .iter()
            .filter(|result| result.status == BulkStatus::Completed)
            .count();
        if completed == total
            || results
                .iter()
                .any(|result| result.status == BulkStatus::Unknown)
        {
            return None;
        }
        let variant = if completed == 0 { "none" } else { "partial" };
        let key = |line: &str| format!("{TRANSLATIONS}.notifications.deleted_{variant}.{line}");
        let default = || {
            if completed == 0 {
                localization::get(&key("title"))
            } else {
                localization::choice(&key("title"), completed, &[("total", total.to_string())])
            }
        };
        // The records are already written, so a failing title falls back to the default.
        let title = match &self.failure_title {
            Some(FailureTitle::Fixed(title)) => title.clone(),
            Some(FailureTitle::Using(title)) => title(context.clone(), completed, total)
                .await
                .unwrap_or_else(|error| {
                    laravel::report(error);
                    default()
                }),
            None => default(),
        };
        let other = total - completed - denied;
        let lines = [
            Some(title),
            (denied > 0).then(|| {
                localization::choice(&key("missing_authorization_failure_message"), denied, &[])
            }),
            (other > 0).then(|| {
                localization::choice(&key("missing_processing_failure_message"), other, &[])
            }),
        ];
        Some(
            lines
                .into_iter()
                .flatten()
                .filter(|line| !line.is_empty())
                .collect::<Vec<_>>()
                .join(" "),
        )
    }
}

impl<M: Model + Serialize, A: Authenticatable> Default for DeleteBulkAction<M, A> {
    fn default() -> Self {
        Self::new()
    }
}

impl<M: Model, A> Clone for DeleteBulkAction<M, A> {
    fn clone(&self) -> Self {
        Self {
            action: self.action.clone(),
            deselect: self.deselect.clone(),
            records: self.records.clone(),
            before: self.before.clone(),
            using: self.using.clone(),
            after: self.after.clone(),
            callback: self.callback.clone(),
            without_fetching_reason: self.without_fetching_reason.clone(),
            failure_title: self.failure_title.clone(),
        }
    }
}

impl<M: Model, A> fmt::Debug for DeleteBulkAction<M, A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("DeleteBulkAction")
            .field("action", &self.action)
            .finish_non_exhaustive()
    }
}

impl<M: Model + Serialize, A: Authenticatable> From<DeleteBulkAction<M, A>> for ActionGroupItem {
    /// # Panics
    /// Panics when `without_fetching_selected_records()` is combined with `action()`, `using()`,
    /// `before()`, `after()` or `authorize_individual_records()`.
    fn from(delete: DeleteBulkAction<M, A>) -> Self {
        assert!(
            delete.without_fetching_reason.is_none()
                || !(delete.writes()
                    || delete.callback.is_some()
                    || delete.records.authorize.is_some()),
            "without_fetching_selected_records() skips action(), using(), before(), after() and per-record checks"
        );
        let mut action = delete.action.clone();
        // An `action()` callback replaces the registered delete, so inspection doesn't attach it.
        action.runs_registered_delete = delete.callback.is_none();
        action.placement_handler = delete.placement_handler();
        let deselect = delete.deselect.clone();
        let delete = Arc::new(delete);
        let method = Method::write(move |context: Context, _: IgnoredAny| {
            let delete = Arc::clone(&delete);
            async move {
                let request = context.table.as_ref().or_abort(404)?;
                // A resource table's caller is the resource's access type, and a query table's
                // caller is the page context.
                let (results, denied) =
                    if let Some(selection) = request.bulk_selection::<M, A>().await? {
                        let access = &*selection.access;
                        delete
                            .run(&context, &selection, selection.resource, access)
                            .await?
                    } else {
                        let selection = request
                            .bulk_selection::<M, Context>()
                            .await?
                            .or_abort(404)?;
                        let user = context.request().user::<A>().await?.or_abort(401)?;
                        delete.run(&context, &selection, None, &user).await?
                    };
                if let Some(state) = &context.action {
                    let message = delete.message(&context, &results, denied).await;
                    lock(state).bulk_message = message;
                }
                Ok(results)
            }
        });
        action.bind_bulk(method, deselect).into()
    }
}

impl<M: Model + Serialize, A: Authenticatable> From<DeleteBulkAction<M, A>> for Component {
    fn from(action: DeleteBulkAction<M, A>) -> Self {
        ActionGroupItem::from(action).into_component()
    }
}

/// The title of a bulk delete's summary: fixed text, or an async callback receiving the context,
/// the number of deleted records and the number of selected records.
#[derive(Clone)]
pub enum FailureTitle {
    /// The same title for every run.
    Fixed(String),
    /// A callback receiving the context, the deleted count and the selected count.
    Using(Arc<dyn Fn(Context, usize, usize) -> CallbackFuture<String> + Send + Sync>),
}

impl From<&str> for FailureTitle {
    fn from(title: &str) -> Self {
        Self::Fixed(title.to_owned())
    }
}

impl From<String> for FailureTitle {
    fn from(title: String) -> Self {
        Self::Fixed(title)
    }
}

impl<F, Fut> From<F> for FailureTitle
where
    F: Fn(Context, usize, usize) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<String>> + Send + 'static,
{
    fn from(title: F) -> Self {
        Self::Using(Arc::new(move |context, deleted, total| {
            Box::pin(title(context, deleted, total))
        }))
    }
}

impl fmt::Debug for FailureTitle {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Fixed(title) => formatter.debug_tuple("Fixed").field(title).finish(),
            Self::Using(_) => formatter.write_str("Using(..)"),
        }
    }
}

async fn heading<M: Model, A: 'static>(context: Context) -> laravel::Result<String> {
    let label = match &context.slot_table {
        Some(table) => match table.resource_slug() {
            Some(slug) => context.resource::<M, A>(slug)?.title_case_plural_label(),
            None => M::META
                .name
                .kebab()
                .replace('-', " ")
                .plural()
                .split(' ')
                .map(Str::upper_first)
                .collect::<Vec<_>>()
                .join(" "),
        },
        None => localization::get("filament-tables::table.default_model_label"),
    };
    Ok(localization::replace(
        &format!("{TRANSLATIONS}.modal.heading"),
        &[("label", label)],
    ))
}
