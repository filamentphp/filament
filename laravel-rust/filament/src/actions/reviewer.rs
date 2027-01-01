use std::str::FromStr;
use std::sync::Arc;

use bigdecimal::BigDecimal;
use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::db;
use laravel::model::Model;
use laravel::validation::InvalidInput;
use serde::Serialize;
#[cfg(test)]
use serde_json::json;
use serde_json::{Map, Value};

use super::approval::{Records, Required, Row, Snapshot, allowed, settled};
use super::approvals::participant;
use super::{Action, ActionFailed};
use crate::forms::{BoxFuture, Form};
use crate::history::Change;
use crate::notifications::Notification;
use crate::persistence::EditConflict;
use crate::props::Prop;
use crate::resources::{RecordCheck, Resource};
use crate::schemas::Inner;
use crate::{Context, Subject};

type Data = Map<String, Value>;
pub(super) type Apply<A, M> =
    dyn for<'a> Fn(&'a A, M, Data) -> BoxFuture<'a, &'static str> + Send + Sync;

#[derive(Debug)]
pub(super) struct Fields {
    pub(super) names: Vec<String>,
    numeric: Vec<String>,
}

pub(super) fn fields(action: &Action) -> Fields {
    let schema = action
        .schema
        .as_ref()
        .and_then(Prop::value)
        .expect("reviewer-applied approvals need a fixed schema");
    let mut names = Vec::new();
    let mut numeric = Vec::new();
    for component in schema.components.iter() {
        let Inner::Field(field) = &*component.0 else {
            panic!("reviewer-applied approvals require a flat list of fields")
        };
        let name = &field.base().name;
        assert!(
            !name.contains('.') && field.item_schema().is_none() && !names.contains(name),
            "reviewer-applied approvals require distinct attribute fields"
        );
        if matches!(
            field.json_schema(false)["type"].as_str(),
            Some("number" | "integer")
        ) {
            numeric.push(name.clone());
        }
        names.push(name.clone());
    }
    assert!(
        !names.is_empty(),
        "reviewer-applied approvals require fields"
    );
    Fields { names, numeric }
}

pub(super) fn published<M: Model + Serialize>(record: &M) -> laravel::Result<Value> {
    Ok(serde_json::to_value(record.__without_relations())?)
}

pub(super) fn select(fields: &[String], mut values: Data) -> laravel::Result<Data> {
    values.retain(|name, _| fields.contains(name));
    if fields.len() != values.len() {
        return Err(laravel::abort(403));
    }
    Ok(values)
}

impl Snapshot {
    pub(super) fn capture_changes(&mut self, fields: &Fields, values: Data) -> laravel::Result<()> {
        let original = select(&fields.names, values)?;
        if self.input.keys().any(|name| !original.contains_key(name)) {
            return Err(laravel::abort(422));
        }
        self.input.retain(|name, value| {
            !loosely_equal(value, &original[name], fields.numeric.contains(name))
        });
        if self.input.is_empty() {
            return Err(InvalidInput::new()
                .with(
                    &fields.names[0],
                    crate::localization::get("filament-actions::approval.validation.no_changes"),
                )
                .into());
        }
        self.original = Some(original);
        Ok(())
    }

    pub(super) fn fits(&self, fields: &[String]) -> bool {
        self.original.as_ref().is_some_and(|original| {
            self.input
                .keys()
                .all(|name| original.contains_key(name) && fields.contains(name))
        })
    }

    pub(super) fn changes(&self) -> impl Iterator<Item = (&String, &Value, &Value)> {
        self.input.iter().filter_map(|(name, value)| {
            let original = self.original.as_ref()?.get(name)?;
            Some((name, original, value))
        })
    }
}

fn edit_form<A: Authenticatable, M: Model + Serialize>(
    name: &str,
    resource: &Arc<Resource<M, A>>,
    fields: &[String],
) -> Form {
    let source = Arc::clone(resource);
    let subject = Subject::of::<M>().resolve_using(move |context: Context| {
        let resource = Arc::clone(&source);
        async move {
            let user = context.request().user::<A>().await?.or_abort(401)?;
            let record = context.mount_owner().subject::<M>()?.or_abort(404)?;
            resource
                .resolve(&user, &M::META.key.get(&record).to_string(), false)
                .await
        }
    });
    let source = Arc::clone(resource);
    let fields = fields.to_vec();
    Form::new(name)
        .subject(subject)
        .protect_against_conflicts(true)
        .submit_action(false)
        .fill_using(move |context: Context| {
            let (resource, fields) = (Arc::clone(&source), fields.clone());
            async move {
                let user = context.request().user::<A>().await?.or_abort(401)?;
                let model = context.subject::<M>()?.or_abort(404)?;
                select(
                    &fields,
                    resource.values(&user, &model, published(&*model)?).await?,
                )
            }
        })
}

pub(super) fn bind<A: Authenticatable, M: Model + Serialize>(
    action: &mut Action,
    definition: &Arc<Action>,
    resource: &Arc<Resource<M, A>>,
    required: &Arc<Required<A, M>>,
) {
    let Some(fields) = definition.review_fields() else {
        return;
    };
    let mut form = edit_form("form", resource, fields).subject_key(|context: Context| async move {
        crate::history::subject(&*context.subject::<M>()?.or_abort(404)?)
    });
    form.submits_to_action = true;
    let (resource, required, fields) =
        (Arc::clone(resource), Arc::clone(required), fields.to_vec());
    let readable = Prop::from(move |context: Context| {
        let (resource, required, fields) =
            (Arc::clone(&resource), Arc::clone(&required), fields.clone());
        async move {
            let Some(user) = context.request().user::<A>().await? else {
                return Ok(false);
            };
            let Some(subject) = context.subject::<M>()? else {
                return Ok(false);
            };
            let key = M::META.key.get(&subject).to_string();
            can_request(&resource, &required, &fields, &user, &key).await
        }
    });
    action.review_form(form, readable);
}

// Whether `user` may run the action on the record directly or request changes to it.
pub(super) async fn can_request<A: Authenticatable, M: Model + Serialize>(
    resource: &Resource<M, A>,
    required: &Required<A, M>,
    fields: &[String],
    user: &A,
    key: &str,
) -> laravel::Result<bool> {
    let check = async {
        let model = resource.resolve(user, key, false).await?;
        let review = required.review(resource);
        select(fields, review.values(user, &model).await?)?;
        if !required.direct(user, Some(&model), Some(key)).await? {
            review
                .authorize_request(user, Some(&model), Some(key), &Data::new())
                .await?;
        }
        Ok(())
    };
    allowed(check.await, &[401, 403, 404])
}

pub(super) struct Edit<M: Model, A> {
    pub(super) resource: Arc<Resource<M, A>>,
    pub(super) action: Arc<Action>,
    pub(super) required: Arc<Required<A, M>>,
    pub(super) row: Row,
    pub(super) explanation: Option<String>,
}

impl<M: Model + Serialize, A: Model + Authenticatable> Edit<M, A> {
    fn names(&self) -> laravel::Result<&[String]> {
        self.action.review_fields().or_abort(409)
    }

    async fn check(
        &self,
        context: &Context,
        user: &A,
        model: &M,
        snapshot: &Snapshot,
    ) -> laravel::Result<Data> {
        let review = self.required.review(&*self.resource);
        if self.row.requester == review.participant(user)? {
            return Err(laravel::abort(403));
        }
        if self.row.decision.is_some() || self.row.superseded_at.is_some() {
            return Err(laravel::abort(409));
        }
        if Some(crate::history::subject(model)?) != self.row.target {
            return Err(laravel::abort(404));
        }
        if !self.action.allows_review(context, model).await? {
            return Err(laravel::abort(403));
        }
        review
            .authorize_decision(
                user,
                snapshot,
                &[(snapshot.target().map(str::to_owned), Some(model.clone()))],
            )
            .await?;
        if !snapshot.fits(self.names()?) {
            return Err(laravel::abort(409));
        }
        select(self.names()?, review.values(user, model).await?)
    }

    pub(super) async fn form(self, context: &Context, user: &A) -> laravel::Result<Form> {
        let snapshot: Snapshot = serde_json::from_str(&self.row.snapshot)?;
        let record = self
            .resource
            .resolve(user, snapshot.target().or_abort(404)?, false)
            .await?;
        let mut draft = self.check(context, user, &record, &snapshot).await?;
        let mut baseline = draft.clone();
        // Only requested changes compare against the requester's original values.
        for (name, original, value) in snapshot.changes() {
            baseline.insert(name.clone(), original.clone());
            draft.insert(name.clone(), value.clone());
        }
        let schema = self
            .action
            .schema
            .as_ref()
            .and_then(Prop::value)
            .or_abort(409)?
            .clone();
        let form = edit_form("approval", &self.resource, self.names()?)
            .subject_key(format!("approval.{}", self.row.id))
            .open_from(baseline, draft)
            .schema(schema);
        let edit = Arc::new(self);
        Ok(form.submit_using(move |context: Context, data: Data| {
            let edit = Arc::clone(&edit);
            async move { Box::pin(edit.apply(&context, data)).await }
        }))
    }

    async fn apply(&self, context: &Context, data: Data) -> laravel::Result<()> {
        let subject = context.subject::<M>()?.or_abort(404)?;
        let user = context.request().user::<A>().await?.or_abort(401)?;
        let review = self.required.review(&*self.resource);
        let rounds = review.rounds()?;
        let apply = self.required.apply().or_abort(409)?;
        let key = M::META.key.get(&subject).clone();
        let check = RecordCheck {
            required: false,
            identifier: None,
            lock: true,
        };
        let result = self
            .resource
            .action_transaction(&user, key, check, None, async |locked| {
                if !db::default_connection()?.in_transaction() {
                    return Err(laravel::Error::msg(
                        "approved actions must write on the default database connection",
                    ));
                }
                let mut snapshot: Snapshot = serde_json::from_str(&self.row.snapshot)?;
                let current = self.check(context, &user, &locked, &snapshot).await?;
                if current != select(self.names()?, review.values(&user, &subject).await?)? {
                    return Err(EditConflict.into());
                }
                if data.keys().any(|name| !current.contains_key(name)) {
                    return Err(laravel::abort(422));
                }
                if data != snapshot.input {
                    snapshot.input.clone_from(&data);
                    review
                        .authorize_decision(
                            &user,
                            &snapshot,
                            &[(snapshot.target().map(str::to_owned), Some(locked.clone()))],
                        )
                        .await?;
                }
                let mut change = Change::new("approval")
                    .group(&self.row.id)
                    .performed_by(&user);
                if let Some(requester) = participant::<A>(context, &self.row.requester).await {
                    change = change.requested_by(&requester);
                }
                rounds
                    .decide(
                        &review.participant(&user)?,
                        &self.row.id,
                        "approved",
                        self.explanation.as_deref(),
                        Some(&data),
                    )
                    .await?;
                // Roll back a failed handler's writes to a savepoint, keeping the decision and outcome.
                let result = db::transaction(async |_| {
                    change.run(async || apply(&user, locked, data).await).await
                })
                .await;
                // The decision already records `unknown` until the outcome is confirmed.
                let outcome = match &result {
                    Ok(outcome) => Some(*outcome),
                    Err(error) => settled(error),
                };
                if let Some(outcome) = outcome {
                    rounds.finish(&self.row.id, Some(outcome)).await?;
                }
                Ok(result)
            })
            .await?;
        match result {
            Ok(_) => {
                Notification::new()
                    .title(crate::localization::get(
                        "filament-actions::approval.notifications.applied.title",
                    ))
                    .success()
                    .send(context.request())
                    .await
            }
            Err(error) if error.is::<ActionFailed>() => {
                Notification::new()
                    .title(error.to_string())
                    .danger()
                    .send(context.request())
                    .await
            }
            Err(error) => Err(error),
        }
    }
}

/// Decimals serialize as strings. Non-numeric text such as a product code must match exactly.
fn loosely_equal(submitted: &Value, saved: &Value, numeric: bool) -> bool {
    if submitted == saved {
        return true;
    }
    if (saved.is_number() || numeric)
        && let (Some(left), Some(right)) = (number(submitted), number(saved))
    {
        return left == right;
    }
    matches!(
        (submitted, saved),
        (Value::Null, Value::String(text)) | (Value::String(text), Value::Null) if text.is_empty()
    )
}

fn number(value: &Value) -> Option<BigDecimal> {
    match value {
        Value::Number(number) => BigDecimal::from_str(&number.to_string()).ok(),
        Value::String(text) => BigDecimal::from_str(text.trim()).ok(),
        _ => None,
    }
}

#[test]
fn suggestions_compare_numbers_and_numeric_strings_by_value() {
    use crate::forms::TextInput;
    use laravel::numeric::Decimal;

    let cases: Value = serde_json::from_str(include_str!(
        "../../../../conformance/reviewer-applied.json"
    ))
    .unwrap();
    for (group, expected) in [("equivalent", true), ("different", false)] {
        for case in cases[group].as_array().unwrap() {
            assert_eq!(
                loosely_equal(&case["submitted"], &case["saved"], case["numeric"] == true),
                expected,
                "{case}"
            );
        }
    }

    let action =
        Action::new("correct").schema([TextInput::new("price").numeric(), TextInput::new("code")]);
    let price = "89.00".parse::<Decimal>().unwrap();
    let mut snapshot = Snapshot::single(
        "1".to_owned(),
        Map::from_iter([("price".into(), json!("89")), ("code".into(), json!("89"))]),
        None,
    );
    snapshot
        .capture_changes(
            &fields(&action),
            Map::from_iter([
                ("price".into(), json!(price)),
                ("code".into(), json!("89.00")),
            ]),
        )
        .unwrap();
    assert_eq!(json!(snapshot.input), json!({ "code": "89" }));
}
