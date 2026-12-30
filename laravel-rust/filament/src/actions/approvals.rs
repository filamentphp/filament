mod recovery;

use std::collections::BTreeMap;
use std::fmt;
use std::pin::Pin;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::model::Model;
use laravel::str::{Str, Uuid};
use serde::Serialize;
use serde::de::IgnoredAny;
use serde_json::{Map, Value, json};

use super::approval::{Required, Review, Row, Snapshot, allowed};
use super::receipts::digest;
use super::reviewer::Edit;
use super::{Action, ActionFailed};
use crate::Context;
use crate::collaboration::audience::display_name;
use crate::forms::BoxFuture;
use crate::models;
use crate::notifications::Notification;
use crate::panel::tenancy::Verified;
use crate::props::Prop;
use crate::resources::Resource;
use crate::schemas::{Method, Modal, Schema, TimelineEntry, TimelinePage, TimelineSource};
pub(crate) use recovery::{RecoveryApprovals, RecoveryFields, RecoveryRound};

const PAGE_SIZE: usize = 20;

type Arguments = Map<String, Value>;
type Found<A, M> = (Arc<Action>, Arc<Required<A, M>>, Row);
type Subject<A, M> = (A, Arc<M>, String, String);
pub(super) type ParticipantName =
    for<'a> fn(&'a Context, &'a str) -> Pin<Box<dyn Future<Output = Option<String>> + Send + 'a>>;

/// Shows a record's approval requests in a timeline, where reviewers decide them and requesters
/// run them.
pub struct Approvals<M: Model, A> {
    resource: Arc<Resource<M, A>>,
}

impl<M: Model, A> Approvals<M, A> {
    /// Shows the requests for the timeline subject from this resource's actions.
    #[must_use]
    pub fn for_record(resource: &Arc<Resource<M, A>>) -> Self {
        Self {
            resource: Arc::clone(resource),
        }
    }
}

impl<M: Model, A> Clone for Approvals<M, A> {
    fn clone(&self) -> Self {
        Self {
            resource: Arc::clone(&self.resource),
        }
    }
}

impl<M: Model, A> fmt::Debug for Approvals<M, A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Approvals")
            .field("resource", &self.resource.slug)
            .finish()
    }
}

impl<M: Model + Serialize, A: Authenticatable + Model> Approvals<M, A> {
    // The signed-in user, and the subject's key and round target while they may view it.
    async fn subject(&self, context: &Context) -> laravel::Result<Option<Subject<A, M>>> {
        let Some(record) = context.subject::<M>()? else {
            return Ok(None);
        };
        let Some(user) = context.request().user::<A>().await? else {
            return Ok(None);
        };
        if !self.resource.can_view_any(&user).await? {
            return Ok(None);
        }
        // The page may have loaded its subject outside the resource's query, so reload it once.
        let key = M::META.key.get(&record);
        let Some(scoped) = self
            .resource
            .scoped(&user, Some(key))?
            .use_write_connection()
            .find(key.clone())
            .await?
        else {
            return Ok(None);
        };
        if models::connection(&*record)?.name() != models::connection(&scoped)?.name()
            || M::META.key.get(&scoped) != key
            || !self.resource.can_view(&user, &scoped).await?
        {
            return Ok(None);
        }
        let key = key.to_string();
        let target = crate::history::subject(&scoped)?;
        Ok(Some((user, Arc::new(scoped), key, target)))
    }

    fn actions(&self) -> impl Iterator<Item = (&Arc<Action>, Arc<Required<A, M>>)> {
        self.resource
            .actions
            .iter()
            .filter_map(|(_, action)| Some((action, action.approval::<A, M>().ok()??)))
    }

    fn scoped_actions<'a>(
        &'a self,
        context: &Context,
    ) -> impl Iterator<Item = (&'a Arc<Action>, Arc<Required<A, M>>)> {
        self.actions().filter_map(move |(action, required)| {
            let parent = action.parent(&self.resource, context, None).ok()?;
            Some((action, required.for_parent(parent)))
        })
    }

    async fn page(
        &self,
        context: &Context,
        cursor: Option<&str>,
        focus: Option<&str>,
    ) -> laravel::Result<Option<TimelinePage>> {
        let Some((user, record, key, target)) = self.subject(context).await? else {
            return Ok(None);
        };
        let timeline = ApprovalTimeline {
            context,
            user: &user,
            record: &*record,
            resource: &*self.resource,
            recovery: None,
        };
        let mut page = timeline
            .page(self.scoped_actions(context), &target, cursor, focus)
            .await?;
        let scope = digest((
            &context.panel.id,
            Verified::current().map(|tenant| tenant.identity.clone()),
            &self.resource.slug,
            &key,
            user.auth_id(),
        ))?;
        page.props.insert("scope".to_owned(), Value::from(scope));
        Ok(Some(page))
    }
}

struct ApprovalTimeline<'a, M: Model, A> {
    context: &'a Context,
    user: &'a A,
    record: &'a M,
    resource: &'a Resource<M, A>,
    recovery: Option<&'a RecoveryFields>,
}

impl<M: Model, A: Sync + 'static> ApprovalTimeline<'_, M, A> {
    fn review(&self, required: &Required<A, M>) -> Review<'_, A, M> {
        let mut review = required.review(self.resource);
        review.recovery = self.recovery.is_some();
        review
    }

    async fn page<'a>(
        &self,
        actions: impl IntoIterator<Item = (&'a Arc<Action>, Arc<Required<A, M>>)>,
        target: &str,
        cursor: Option<&str>,
        focus: Option<&str>,
    ) -> laravel::Result<TimelinePage> {
        let before = cursor.map(decode_cursor).transpose()?;
        let mut rows: Vec<Found<A, M>> = Vec::new();
        for (action, required) in actions {
            let review = self.review(&required);
            let found = match focus {
                None => self.visible_rounds(&review, target, before.clone()).await?,
                Some(id) => match review.rounds()?.row(id, false).await? {
                    Some(row)
                        if row.target.as_deref() == Some(target)
                            && self.is_visible(&review, &row).await? =>
                    {
                        vec![row]
                    }
                    _ => Vec::new(),
                },
            };
            for row in found {
                rows.push((Arc::clone(action), Arc::clone(&required), row));
            }
        }
        rows.sort_by(|left, right| {
            (right.2.requested_at, &right.2.id).cmp(&(left.2.requested_at, &left.2.id))
        });
        let more = focus.is_none() && rows.len() > PAGE_SIZE;
        rows.truncate(PAGE_SIZE);
        let next_cursor = match rows.last() {
            Some((_, _, row)) if more => Some(serde_json::to_string(&(
                timestamp(row.requested_at),
                &row.id,
            ))?),
            _ => None,
        };
        let mut entries = Vec::with_capacity(rows.len());
        for (action, required, row) in &rows {
            entries.push(self.entry(action, required, row).await?);
        }
        Ok(TimelinePage {
            entries,
            next_cursor,
            props: Map::new(),
        })
    }

    async fn entry(
        &self,
        action: &Action,
        required: &Required<A, M>,
        row: &Row,
    ) -> laravel::Result<TimelineEntry> {
        let (context, user, record) = (self.context, self.user, self.record);
        let review = self.review(required);
        let is_requester = row.requester == review.participant(user)?;
        let snapshot: Snapshot = serde_json::from_str(&row.snapshot)?;
        let status = row.decision.as_deref().unwrap_or("pending");
        let superseded = row.superseded_at.is_some();
        // The timeline already checked the record and who may see the request.
        let records = [(snapshot.target().map(str::to_owned), Some(record.clone()))];
        let labels = action.input_labels(context).await?;
        let label = |name: &str| labels.get(name).cloned().unwrap_or_else(|| name.headline());
        let input = if required.reviewer_applies() {
            Map::new()
        } else if self.recovery.is_some() {
            // History already checked every requested attribute, including renamed columns.
            snapshot.input.clone()
        } else {
            review
                .visible_input(user, snapshot.clone(), &records)
                .await?
        };
        let input: Vec<Value> = input
            .into_iter()
            .map(|(name, value)| json!({"name": name, "label": label(&name), "value": value}))
            .collect();
        let can_decide = status == "pending"
            && !superseded
            && !is_requester
            && review.can_decide(user, &snapshot, &records).await?;
        let can_run = !required.reviewer_applies()
            && status == "approved"
            && !superseded
            && row.outcome.is_none()
            && is_requester
            && row.origin.as_ref() == Some(&context.panel.id)
            && self.can_request(action, &review, &snapshot).await?;
        let action_label = action.resolve_label(context).await?;
        let Value::Object(mut data) = json!({
            "action": action_label,
            "requester": (required.participant_name)(context, &row.requester).await,
            "status": status,
            "superseded": superseded,
            "input": input,
            "reviewer": match &row.reviewer {
                Some(reviewer) => (required.participant_name)(context, reviewer).await,
                None => None,
            },
            "decidedAt": row.decided_at.map(timestamp),
            "explanation": row.explanation,
            "outcome": row.outcome,
            "canDecide": can_decide,
            "canApply": false,
            "canRun": can_run,
        }) else {
            unreachable!("an object literal");
        };
        if row.is_agent_request() {
            data.insert("agent".to_owned(), json!(true));
        }
        if let Some(id) = &snapshot.recovery_of {
            data.insert("recoveryOf".to_owned(), json!(id));
        } else if can_run {
            let confirmation = action
                .run_confirmation(context, &action_label, self.resource.get_model_label())
                .await?;
            data.insert("confirmation".to_owned(), confirmation);
        }
        if let Some(names) = action.review_fields() {
            let current = match self.recovery {
                Some(fields) => &fields.current,
                None => &review.values(user, record).await?,
            };
            let fields = changes(row, &snapshot, names, current, label)?;
            let can_apply = can_decide
                && snapshot.fits(names)
                && names.iter().all(|name| current.contains_key(name))
                && match self.recovery {
                    Some(fields) => fields.writable,
                    None => action.allows_review(context, record).await?,
                };
            data.insert(
                "hiddenFields".to_owned(),
                (snapshot.input.len() - fields.len()).into(),
            );
            data.insert("fields".to_owned(), fields.into());
            data.insert("canApply".to_owned(), can_apply.into());
        }
        Ok(TimelineEntry {
            id: row.id.clone(),
            occurred_at: timestamp(row.requested_at),
            data,
        })
    }

    async fn can_request(
        &self,
        action: &Action,
        review: &Review<'_, A, M>,
        snapshot: &Snapshot,
    ) -> laravel::Result<bool> {
        let (context, user, record) = (self.context, self.user, self.record);
        if let Some(fields) = self.recovery {
            Ok(fields.writable
                && fields
                    .can_request(review, user, record, &snapshot.input, false)
                    .await?)
        } else {
            let bound;
            let context = if let Some(owner) = action
                .page_parent(Some(self.resource), context, user, Some(record))
                .await?
            {
                bound = context
                    .for_action_parent(owner)
                    .for_record(Some(record.clone()));
                &bound
            } else {
                context
            };
            Ok(review.can_request(user, Some(record), snapshot).await?
                && action.allows_review(context, record).await?)
        }
    }
}

impl<M: Model + Serialize, A: Authenticatable + Model> Approvals<M, A> {
    async fn decide(&self, context: &Context, arguments: &Arguments) -> laravel::Result<()> {
        let decision = decision(arguments)?;
        let explanation = explanation(arguments.get("explanation"))?;
        let (user, _, required, row) = self.find(context, arguments).await?;
        required
            .review(&*self.resource)
            .decide(&user, &row.id, decision, explanation.as_deref(), None)
            .await
    }

    async fn run(
        &self,
        context: &Context,
        arguments: &Arguments,
    ) -> laravel::Result<Option<String>> {
        let (user, action, required, row) = self.find(context, arguments).await?;
        let runner = required.runner().or_abort(409)?;
        let snapshot: Snapshot = serde_json::from_str(&row.snapshot)?;
        let key = snapshot.target().or_abort(404)?.to_owned();
        let mut request = required.review(&*self.resource).find(row.id);
        request.timeline = Some(context);
        let run = runner(
            &action,
            &self.resource,
            &user,
            &key,
            snapshot.input,
            &request,
        );
        match Box::pin(run).await {
            Ok(()) => action.approved_run_feedback(context).await,
            // The decision stays approved. The timeline shows the failed outcome.
            Err(error) if error.is::<ActionFailed>() => Notification::new()
                .title(error.to_string())
                .danger()
                .send(context.request())
                .map(|()| None),
            Err(error) => Err(error),
        }
    }

    // The round with this ID for the subject, and the action whose approval it belongs to.
    async fn find(
        &self,
        context: &Context,
        arguments: &Arguments,
    ) -> laravel::Result<(A, Arc<Action>, Arc<Required<A, M>>, Row)> {
        let id = match arguments.get("id") {
            Some(Value::String(id)) if id.parse::<Uuid>().is_ok() => id,
            _ => return Err(laravel::abort(422)),
        };
        let (user, _, _, target) = self.subject(context).await?.or_abort(404)?;
        for (action, required) in self.scoped_actions(context) {
            let rounds = required.review(&*self.resource).rounds()?;
            if let Some(row) = rounds.row(id, false).await?
                && row.target.as_deref() == Some(target.as_str())
            {
                return Ok((user, Arc::clone(action), required, row));
            }
        }
        Err(laravel::abort(404))
    }
}

impl<M: Model + Serialize, A: Authenticatable + Model> TimelineSource for Approvals<M, A> {
    fn key(&self) -> &'static str {
        "approvals"
    }

    fn kind(&self) -> &'static str {
        "approvals"
    }

    fn surfaces(&self) -> BTreeMap<String, Modal> {
        if !self
            .actions()
            .any(|(_, required)| required.reviewer_applies())
        {
            return BTreeMap::new();
        }
        let source = self.clone();
        let modal = Modal::new()
            .heading(Prop::translated("filament-actions::approval.modal.heading"))
            .submit_action_label(Prop::translated(
                "filament-actions::approval.modal.actions.apply.label",
            ))
            .lazy(true)
            .apply_using("approval", |_, _: IgnoredAny| async { Ok(()) })
            .schema(move |context: Context| {
                let source = source.clone();
                async move {
                    let (user, action, required, row) =
                        source.find(&context, context.arguments()).await?;
                    let explanation = explanation(context.arguments().get("explanation"))?;
                    let edit = Edit {
                        resource: source.resource,
                        action,
                        required,
                        row,
                        explanation,
                    };
                    Ok(Schema::new([edit.form(&context, &user).await?]))
                }
            });
        BTreeMap::from([("applyApproval".to_owned(), modal)])
    }

    fn page<'a>(
        &'a self,
        context: &'a Context,
        cursor: Option<&'a str>,
        focus: Option<&'a str>,
    ) -> BoxFuture<'a, Option<TimelinePage>> {
        Box::pin(self.page(context, cursor, focus))
    }

    fn methods(&self) -> BTreeMap<String, Method> {
        let (decide, run) = (self.clone(), self.clone());
        BTreeMap::from([
            (
                "decide".to_owned(),
                Method::write(move |context: Context, arguments: Arguments| {
                    let source = decide.clone();
                    async move { source.decide(&context, &arguments).await }
                }),
            ),
            (
                "run".to_owned(),
                Method::write(move |context: Context, arguments: Arguments| {
                    let source = run.clone();
                    async move { source.run(&context, &arguments).await }
                }),
            ),
        ])
    }
}

fn changes(
    row: &Row,
    snapshot: &Snapshot,
    names: &[String],
    current: &Arguments,
    label: impl Fn(&str) -> String,
) -> laravel::Result<Vec<Value>> {
    let reviewed = row
        .reviewed
        .as_deref()
        .map(serde_json::from_str::<Arguments>)
        .transpose()?;
    let mut fields = Vec::new();
    for (name, original, suggested) in snapshot.changes() {
        if !names.contains(name) || !current.contains_key(name) {
            continue;
        }
        let mut field = json!({
            "name": name,
            "label": label(name),
            "original": original,
            "suggested": suggested,
            "current": current[name],
        });
        if let Some(value) = reviewed.as_ref().and_then(|values| values.get(name)) {
            field["reviewed"] = value.clone();
        }
        fields.push(field);
    }
    Ok(fields)
}

fn decision(arguments: &Arguments) -> laravel::Result<&'static str> {
    match arguments.get("decision").and_then(Value::as_str) {
        Some("approve") => Ok("approved"),
        Some("reject") => Ok("rejected"),
        Some("requestChanges") => Ok("changesRequested"),
        _ => Err(laravel::abort(422)),
    }
}

fn explanation(value: Option<&Value>) -> laravel::Result<Option<String>> {
    let explanation = match value {
        None | Some(Value::Null) => return Ok(None),
        Some(Value::String(explanation)) => explanation.trim(),
        Some(_) => return Err(laravel::abort(422)),
    };
    if explanation.chars().count() > 2000 {
        return Err(laravel::abort(422));
    }
    Ok((!explanation.is_empty()).then(|| explanation.to_owned()))
}

impl<M: Model, A: Sync + 'static> ApprovalTimeline<'_, M, A> {
    // Reads past rounds the viewer can't see, so the page and its cursor only contain visible ones.
    async fn visible_rounds(
        &self,
        review: &Review<'_, A, M>,
        target: &str,
        mut before: Option<(jiff::Timestamp, String)>,
    ) -> laravel::Result<Vec<Row>> {
        let rounds = review.rounds()?;
        let limit = u64::try_from(PAGE_SIZE + 1)?;
        let mut visible = Vec::new();
        loop {
            let batch = rounds.for_target(target, limit, before.as_ref()).await?;
            let more = batch.len() > PAGE_SIZE;
            before = batch.last().map(|row| (row.requested_at, row.id.clone()));
            for row in batch {
                if self.is_visible(review, &row).await? {
                    visible.push(row);
                }
            }
            if !more || visible.len() > PAGE_SIZE {
                break;
            }
        }
        visible.truncate(PAGE_SIZE + 1);
        Ok(visible)
    }

    async fn is_visible(&self, review: &Review<'_, A, M>, row: &Row) -> laravel::Result<bool> {
        let (user, record) = (self.user, self.record);
        let snapshot: Snapshot = serde_json::from_str(&row.snapshot)?;
        if let Some(fields) = self.recovery
            && (snapshot.recovery_of.is_none()
                || !snapshot
                    .input
                    .keys()
                    .all(|name| fields.retained.contains(name)))
        {
            return Ok(false);
        }
        if row.origin.as_ref() == Some(&self.context.panel.id)
            && row.requester == review.participant(user)?
        {
            return Ok(true);
        }
        let records = [(snapshot.target().map(str::to_owned), Some(record.clone()))];
        allowed(
            review.authorize_view(user, &snapshot, &records).await,
            &[401, 403, 404],
        )
    }
}

// The display name of a stored requester or reviewer, while they still exist.
pub(super) async fn participant_name<A: Authenticatable + Model>(
    context: &Context,
    identity: &str,
) -> Option<String> {
    participant::<A>(context, identity)
        .await
        .map(|user| display_name(&user))
}

pub(super) async fn participant<A: Authenticatable + Model>(
    context: &Context,
    participant: &str,
) -> Option<A> {
    let (table, id): (String, Value) = serde_json::from_str(participant).ok()?;
    if table != A::META.table {
        return None;
    }
    let key = serde_json::from_value::<A::Key>(id).ok()?;
    context.new_query::<A>().ok()?.find(key).await.ok()?
}

fn decode_cursor(cursor: &str) -> laravel::Result<(jiff::Timestamp, String)> {
    let (at, id): (String, String) =
        serde_json::from_str(cursor).map_err(|_| laravel::abort(422))?;
    Ok((at.parse().map_err(|_| laravel::abort(422))?, id))
}

fn timestamp(value: jiff::Timestamp) -> String {
    format!("{value:.6}")
}
