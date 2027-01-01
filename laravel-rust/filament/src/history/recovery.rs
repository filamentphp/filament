use std::collections::{BTreeMap, HashSet};
use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};

use laravel::OrAbort;
use laravel::container;
use laravel::crypt::Encrypter;
use laravel::db::col;
use laravel::model::Model;
use laravel::str::Ulid;
use laravel::validation::InvalidInput;
use laravel_core::crypt::hmac;
use serde::Deserialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

use super::change::RecoveryEntry;
use super::{Actor, Change, History, entry_time, identity};
use crate::actions::{
    Action, ActionHandle, RecoveryApprovals, RecoveryFields, RecoveryRound, UiHandler,
};
use crate::forms::{BoxFuture, Field, Form};
use crate::models;
use crate::persistence::edit::{Merge, merge_field};
use crate::props::{MAX_SAFE_INTEGER, Prop};
use crate::resources::{ActionRecord, Resource, attribute_value};
use crate::schemas::{Inner, TimelineEntry};
use crate::tables::Caller;
use crate::{Attribute, Context};

pub(crate) type HistoryAttributes = BTreeMap<&'static str, (Value, Option<Arc<Attribute>>)>;
pub(super) type RecordAction<F, A, M, I, R> = ActionHandle<F, ((A, M), (I,), R)>;
type Run<M, A> = Box<
    dyn for<'a> Fn(&'a Review<'_, M, A>, Map<String, Value>, Option<String>) -> BoxFuture<'a, ()>
        + Send
        + Sync,
>;

#[derive(Clone, Deserialize)]
pub(super) struct Target {
    pub id: Ulid,
    pub scope: String,
    #[serde(rename = "approvalId", default, deserialize_with = "approval_id")]
    approval_id: Option<String>,
}

fn approval_id<'de, D: serde::Deserializer<'de>>(
    deserializer: D,
) -> Result<Option<String>, D::Error> {
    String::deserialize(deserializer).map(Some)
}

#[derive(Deserialize)]
pub(super) struct Confirmation {
    #[serde(flatten)]
    pub target: Target,
    token: String,
    restore: Vec<String>,
    explanation: Option<Value>,
}

pub(super) struct Recovery<M: Model, A> {
    pub action: Arc<Action>,
    fields: BTreeMap<&'static str, Arc<dyn Field>>,
    form: Form,
    accepts: fn(&Map<String, Value>) -> bool,
    run: Run<M, A>,
}

impl<M: Model, A: Send + Sync + 'static> Recovery<M, A> {
    pub fn new<F, I, R>(handle: &RecordAction<F, A, M, I, R>) -> Self
    where
        I: DeserializeOwned + Send + 'static,
        R: Send + 'static,
        F: for<'a> UiHandler<'a, A, (M,), (I,), I, R> + Send + Sync + 'static,
    {
        let action = Arc::clone(&handle.action);
        let schema = action
            .schema
            .as_ref()
            .and_then(Prop::value)
            .filter(|schema| !schema.components.is_empty() && schema.subject.is_none())
            .expect("recovery needs a fixed action schema");
        let mut fields = BTreeMap::new();
        let mut paths = HashSet::new();
        for component in schema.components.iter() {
            let Inner::Field(field) = &*component.0 else {
                panic!("recovery needs one direct field per attribute");
            };
            let base = field.base();
            // A typed field's state path uses the database column, history uses the Rust name.
            let column = M::META
                .columns
                .iter()
                .find(|column| match &base.attribute {
                    Some(binding) => {
                        binding.belongs_to::<M>()
                            && binding.name() == column.name
                            && field.name() == column.name
                    }
                    None => field.name() == column.field,
                })
                .expect("recovery needs one direct field per attribute");
            assert!(
                column.name != M::META.key.name()
                    && !field.name().contains('.')
                    && base.subject.is_none()
                    && base.association.is_none()
                    && base.relationship.is_none()
                    && field.item_schema().is_none()
                    && field.upload_policy().is_none()
                    && paths.insert(field.name())
                    && fields.insert(column.field, Arc::clone(field)).is_none(),
                "recovery needs one direct field per attribute"
            );
            component.validate().expect("invalid recovery field");
        }
        let form = Form::new("input")
            .schema(schema.clone())
            .submit_directly(true);
        let handle = handle.shared();
        let run: Run<M, A> = Box::new(move |review, data, approval| {
            let handle = Arc::clone(&handle);
            Box::pin(async move {
                let input = serde_json::from_value(Value::Object(data.clone()))
                    .map_err(|_| invalid_recovery())?;
                handle
                    .run_record(
                        review.resource,
                        &review.access,
                        // A nonlocking read may still see an older repeatable-read snapshot.
                        ActionRecord::Locked(review.record.clone(), approval),
                        review.identifier.as_deref(),
                        data,
                        async |record| {
                            handle
                                .handler
                                .invoke(&review.access, (record,), input)
                                .await
                        },
                    )
                    .await
                    .map(drop)
            })
        });
        Self {
            action,
            fields,
            form,
            accepts: |data| serde_json::from_value::<I>(Value::Object(data.clone())).is_ok(),
            run,
        }
    }

    pub async fn review<'a>(
        &'a self,
        resource: &'a Resource<M, A>,
        access: Caller<'a, A>,
        actor: Actor,
        record: M,
        readable: &HistoryAttributes,
        retained: impl Iterator<Item = &'static str>,
    ) -> laravel::Result<Option<Review<'a, M, A>>> {
        resource.actions.require(&self.action)?;
        let mut current = Map::new();
        let mut attributes = Vec::new();
        for (&name, field) in &self.fields {
            let Some((value, attribute)) = readable.get(name) else {
                continue;
            };
            if !can_preview(value) {
                continue;
            }
            if let Some(attribute) = attribute {
                attributes.push(Arc::clone(attribute));
            }
            current.insert(field.name().to_owned(), value.clone());
        }
        // Never use a surrounding form's draft, arguments or edit baseline as action input.
        let context = Context::current()
            .for_record(Some(record.clone()))
            .with_state(current.clone());
        // Reviewing a request needs only the selected fields. Writing needs every input.
        let writable = current.len() == self.fields.len()
            && self.available(&context, &record, &attributes).await?;
        if !writable && self.action.approval.is_none() {
            return Ok(None);
        }
        let direct = writable && self.action.can_run_directly(&*access, &record).await?;
        let retained = retained
            .filter_map(|name| {
                let path = self.fields.get(name)?.name();
                current.contains_key(path).then(|| path.to_owned())
            })
            .collect();
        let identifier = if writable && self.action.requires_read_identifier {
            Some(resource.read_identifier(&access, &record)?.ok_or_else(|| {
                laravel::Error::msg("recovery requires a resource read identifier")
            })?)
        } else {
            None
        };
        Ok(Some(Review {
            recovery: self,
            resource,
            access,
            actor,
            record,
            fields: RecoveryFields {
                current,
                retained,
                writable,
            },
            direct,
            attributes,
            context,
            identifier,
        }))
    }

    async fn available(
        &self,
        context: &Context,
        record: &M,
        attributes: &[Arc<Attribute>],
    ) -> laravel::Result<bool> {
        if !self.action.allows_review(context, record).await? {
            return Ok(false);
        }
        for attribute in attributes {
            if !attribute.view_access(context).await?.allowed()
                || !attribute.update_access(context).await?.allowed()
            {
                return Ok(false);
            }
        }
        for field in self.fields.values() {
            let base = field.base();
            if base.hidden.resolve(context).await?
                || base.disabled.resolve(context).await?
                || !base.submitted.resolve(context).await?
                || !field.can_preserve_value(context).await?
            {
                return Ok(false);
            }
            if let Some(attribute) = base.attribute_case()
                && (!attribute.view_access(context).await?.allowed()
                    || !attribute.update_access(context).await?.allowed())
            {
                return Ok(false);
            }
        }
        Ok(true)
    }
}

pub(super) struct Review<'a, M: Model, A> {
    recovery: &'a Recovery<M, A>,
    resource: &'a Resource<M, A>,
    access: Caller<'a, A>,
    actor: Actor,
    record: M,
    fields: RecoveryFields,
    direct: bool,
    attributes: Vec<Arc<Attribute>>,
    context: Context,
    identifier: Option<String>,
}

impl<M: Model, A: Send + Sync + 'static> Review<'_, M, A> {
    pub fn approvals(&self) -> laravel::Result<Option<RecoveryApprovals<'_, M, A>>> {
        RecoveryApprovals::new(
            &self.context,
            self.resource,
            &self.recovery.action,
            &self.access,
            &self.record,
            &self.fields,
        )
    }

    fn eligible<'a>(
        &'a self,
        entry: &'a TimelineEntry,
    ) -> impl Iterator<Item = (&'a str, &'a Value, &'a Value, Option<&'a Value>)> {
        entry.data["fields"]
            .as_array()
            .expect("history fields")
            .iter()
            .filter_map(|field| {
                let name = field["name"].as_str()?;
                let previous = field.get("before")?;
                let current = self
                    .fields
                    .current
                    .get(self.recovery.fields.get(name)?.name())?;
                (can_preview(previous) && previous != current).then_some((
                    name,
                    previous,
                    current,
                    field.get("after"),
                ))
            })
    }

    pub async fn can_recover(&self, entry: &TimelineEntry) -> laravel::Result<bool> {
        if !self.fields.writable || self.eligible(entry).next().is_none() {
            return Ok(false);
        }
        if self.direct {
            return Ok(true);
        }
        let Some(approvals) = self.approvals()? else {
            return Ok(false);
        };
        let changes = self
            .eligible(entry)
            .map(|(name, previous, _, _)| {
                (
                    self.recovery.fields[name].name().to_owned(),
                    previous.clone(),
                )
            })
            .collect();
        approvals.can_request(&changes).await
    }

    async fn preview_fields(
        &self,
        entry: &TimelineEntry,
        round: Option<&RecoveryRound>,
    ) -> laravel::Result<Vec<Value>> {
        let mut fields = Vec::new();
        for (name, previous, current, after) in self.eligible(entry) {
            let field = &self.recovery.fields[name];
            let mut conflict = after.is_none_or(|original| {
                matches!(
                    merge_field(original, previous, current, true, false),
                    Merge::Conflict
                )
            });
            if let Some(round) = round {
                let Some(requested) = round.input().get(field.name()) else {
                    continue;
                };
                let changed = round.original(field.name())? != current;
                if requested != previous || (round.requester.is_none() && changed) {
                    return Err(laravel::abort(409));
                }
                conflict = round.requester.is_some() && (changed || conflict);
            }
            let label = field.base().label.resolve(&self.context).await?;
            fields.push(json!({
                "name": name, "label": label, "previous": previous,
                "current": current, "conflict": conflict,
            }));
        }
        if round
            .is_some_and(|round| round.requester.is_none() && fields.len() != round.input().len())
        {
            return Err(laravel::abort(409));
        }
        Ok(fields)
    }

    pub async fn compare(
        &self,
        entry: &TimelineEntry,
        target: &Target,
        confirmation: Option<Confirmation>,
    ) -> laravel::Result<laravel::Result<Value>> {
        if !self.fields.writable {
            return Err(laravel::abort(404));
        }
        let round = match &target.approval_id {
            Some(id) => Some(
                self.approvals()?
                    .or_abort(404)?
                    .check(
                        id,
                        &entry.id,
                        self.identifier.as_deref(),
                        confirmation.is_some(),
                    )
                    .await?,
            ),
            None => None,
        };
        let mode = match &round {
            Some(round) if round.requester.is_some() => Some("apply"),
            Some(_) => Some("run"),
            None if self.direct => None,
            None if self.can_recover(entry).await? => Some("request"),
            None => return Err(laravel::abort(404)),
        };
        let fields = self.preview_fields(entry, round.as_ref()).await?;
        let binding = serde_json::to_vec(&(
            "history.recovery",
            &target.scope,
            &entry.id,
            &fields,
            &self.identifier,
            mode,
            &target.approval_id,
        ))?;
        let encrypter = Encrypter::from_config(&laravel::config().app)?;
        if confirmation
            .as_ref()
            .is_some_and(|input| input.restore.is_empty())
        {
            return Err(laravel::abort(422));
        }
        let Some(confirmation) =
            confirmation.filter(|input| hmac::verify(encrypter.key(), [&binding], &input.token))
        else {
            let mut preview = json!({
                "fields": fields,
                "token": hmac::sign(encrypter.key(), [binding]),
            });
            if let Some(mode) = mode {
                preview["approval"] = json!(mode);
            }
            return Ok(Ok(preview));
        };

        let mut values = self.fields.current.clone();
        let mut expected = BTreeMap::new();
        let mut changes = Map::new();
        for field in &fields {
            let name = field["name"].as_str().or_abort(422)?;
            if confirmation.restore.iter().any(|selected| name == selected) {
                let path = self.recovery.fields[name].name();
                values.insert(path.to_owned(), field["previous"].clone());
                changes.insert(path.to_owned(), field["previous"].clone());
                expected.insert(
                    name.to_owned(),
                    json!({"name": name, "before": field["current"], "after": field["previous"]}),
                );
            }
        }
        if expected.len() != confirmation.restore.len() {
            return Err(laravel::abort(422));
        }
        if mode == Some("run") && expected.len() != fields.len() {
            return Err(laravel::abort(409));
        }
        let data = self.validate(&values).await?;
        // Reject invalid handler input before requesting or consuming an approval.
        if mode.is_some() && !(self.recovery.accepts)(&data) {
            return Err(invalid_recovery());
        }
        if mode == Some("request") {
            self.approvals()?
                .or_abort(404)?
                .request(&entry.id, changes, &data, self.identifier.clone())
                .await?;
            return Ok(Ok(json!({"requested": true})));
        }
        if let Some(round) = &round {
            let write = self.apply(&entry.id, data.clone(), expected, Some(round));
            let result = self
                .approvals()?
                .or_abort(404)?
                .run(round, &data, confirmation.explanation.as_ref(), write)
                .await?;
            return Ok(result.map(|()| Value::Null));
        }
        self.apply(&entry.id, data, expected, None).await?;
        Ok(Ok(Value::Null))
    }

    async fn validate(&self, values: &Map<String, Value>) -> laravel::Result<Map<String, Value>> {
        let context = self.context.with_state(values.clone());
        if !self
            .recovery
            .available(&context, &self.record, &self.attributes)
            .await?
        {
            return Err(invalid_recovery());
        }
        let (data, _) = self.recovery.form.action_input(&context, values).await?;
        let Value::Object(data) = data else {
            return Err(invalid_recovery());
        };
        if &data != values {
            return Err(invalid_recovery());
        }
        Ok(data)
    }

    async fn apply(
        &self,
        id: &str,
        values: Map<String, Value>,
        mut expected: BTreeMap<String, Value>,
        round: Option<&RecoveryRound>,
    ) -> laravel::Result<()> {
        let connection = models::connection(&self.record)?;
        let subject = identity(&connection, &self.record)?;
        let (report_id, occurred_at) = entry_time()?;
        let reports = Arc::new(AtomicUsize::new(0));
        let report = RecoveryEntry {
            id: report_id,
            occurred_at,
            subject: subject.clone(),
            reports: Arc::clone(&reports),
        };
        let requester = round
            .and_then(|round| round.requester.clone())
            .map(Actor::user_id::<A>);
        Change::recovery(self.actor.clone(), requester, id, report)
            .run(async || {
                (self.recovery.run)(self, values.clone(), round.map(|round| round.id.clone())).await
            })
            .await?;

        // The handler may have caught a history error or rolled back a savepoint.
        if reports.load(Ordering::Relaxed) != 1 {
            return Err(invalid_recovery());
        }
        let payload = connection
            .table("filament_history")
            .filter(col("id").eq(report_id) & col("subject").eq(subject.clone()))
            .lock_for_update()
            .value::<String>("payload")
            .await?
            .ok_or_else(invalid_recovery)?;
        let report: Value = serde_json::from_str(&payload)?;
        let timestamp = M::META
            .updated_at
            .and_then(|stamp| {
                M::META
                    .columns
                    .iter()
                    .find(|column| column.name == stamp.name)
            })
            .map(|column| column.field)
            .filter(|name| !self.recovery.fields.contains_key(name));
        // The current tracking declaration may order the fields differently from this entry.
        for change in report["fields"].as_array().ok_or_else(invalid_recovery)? {
            let name = change["name"].as_str().ok_or_else(invalid_recovery)?;
            if timestamp != Some(name) && expected.remove(name).as_ref() != Some(change) {
                return Err(invalid_recovery());
            }
        }
        let key = M::META.key.get(&self.record);
        let saved = self
            .resource
            .scoped(&self.access, Some(key))?
            .use_write_connection()
            .lock_for_update()
            .find_or_fail(key.clone())
            .await?;
        let history = container::resolve::<History>().await?;
        if subject != identity(&models::connection(&saved)?, &saved)?
            || !expected.is_empty()
            || !history
                .tracking::<M>()
                .is_some_and(|tracking| tracking.should_track(&saved))
        {
            return Err(invalid_recovery());
        }
        for column in M::META.columns {
            let expected = if let Some(field) = self.recovery.fields.get(column.field) {
                values[field.name()].clone()
            } else if timestamp == Some(column.field) {
                continue;
            } else {
                attribute_value((column.value)(&self.record))?
            };
            if attribute_value((column.value)(&saved))? != expected {
                return Err(invalid_recovery());
            }
        }
        Ok(())
    }
}

fn invalid_recovery() -> laravel::Error {
    InvalidInput::new()
        .with(
            "recovery",
            crate::localization::get(
                "filament-schemas::components.history.recovery.validation.unavailable",
            ),
        )
        .into()
}

fn can_preview(value: &Value) -> bool {
    match value {
        Value::Null | Value::Bool(_) | Value::String(_) => true,
        Value::Number(number) => number
            .as_f64()
            .is_some_and(|value| value.abs() <= MAX_SAFE_INTEGER),
        Value::Array(_) | Value::Object(_) => false,
    }
}
