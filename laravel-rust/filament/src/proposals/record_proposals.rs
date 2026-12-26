use std::any::type_name;
use std::collections::BTreeMap;
use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::model::Model;
use laravel::validation::InvalidInput;
use serde::Serialize;
use serde::de::IgnoredAny;
use serde_json::{Map, Value, json};

use super::store::{Row, Store};
use super::{Binding, Operation, record_subject, values, viewable_subject};
use crate::Context;
use crate::actions::Action;
use crate::collaboration::audience::{display_name, identify};
use crate::forms::{BoxFuture, Form};
use crate::history::Change;
use crate::notifications::Notification;
use crate::persistence::EditConflict;
use crate::resources::{RecordCheck, Resource};
use crate::schemas::{Method, Modal, Schema, TimelineEntry, TimelinePage, TimelineSource};

const REVIEWED: &str = "Someone already reviewed this suggestion.";

/// A proposal's action and its proposal settings.
type Bound<M, A> = (Arc<Action>, Arc<Binding<M, A>>);

/// A timeline source showing the proposals for its subject, a saved record of the resource's
/// model. Each entry offers to dismiss the proposal or review and apply it.
pub struct RecordProposals<M: Model, A> {
    resource: Arc<Resource<M, A>>,
}

impl<M: Model, A> RecordProposals<M, A> {
    pub(super) fn new(resource: Arc<Resource<M, A>>) -> Self {
        Self { resource }
    }
}

impl<M: Model, A> Clone for RecordProposals<M, A> {
    fn clone(&self) -> Self {
        Self {
            resource: Arc::clone(&self.resource),
        }
    }
}

impl<M: Model, A> fmt::Debug for RecordProposals<M, A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("RecordProposals")
            .field("resource", &self.resource)
            .finish()
    }
}

/// The viewer, the record and its proposals for a request.
struct Target<M, A> {
    user: A,
    record: M,
    store: Store,
}

/// One open proposal the viewer may see, with its action.
struct Open<M: Model, A> {
    target: Target<M, A>,
    row: Row,
    definition: Arc<Action>,
    binding: Arc<Binding<M, A>>,
}

/// What applying one reviewed proposal needs on each submission.
struct Review<M: Model, A> {
    resource: Arc<Resource<M, A>>,
    definition: Arc<Action>,
    binding: Arc<Binding<M, A>>,
    store: Store,
    id: i64,
    proposer: String,
}

impl<M, A> RecordProposals<M, A>
where
    M: Model + Serialize,
    A: Model + Authenticatable<Id = <A as Model>::Key>,
{
    async fn target(&self, context: &Context) -> laravel::Result<Option<Target<M, A>>> {
        let Some(user) = context.request().user::<A>().await? else {
            return Ok(None);
        };
        let Some(record) = viewable_subject(&self.resource, context, &user).await? else {
            return Ok(None);
        };
        let Some(store) = Store::for_record(context, &self.resource.slug, &record)? else {
            return Ok(None);
        };
        Ok(Some(Target {
            user,
            record,
            store,
        }))
    }

    fn binding(&self, row: &Row) -> Option<Bound<M, A>> {
        let definition = self.resource.actions.definition(&row.action)?;
        let binding = definition.proposals.as_ref()?.binding::<M, A>()?;
        Some((Arc::clone(definition), binding))
    }

    async fn open(
        &self,
        context: &Context,
        arguments: &Map<String, Value>,
    ) -> laravel::Result<Open<M, A>> {
        let target = self.target(context).await?.or_abort(404)?;
        if arguments.get("scope").and_then(Value::as_str) != Some(target.store.scope.as_str()) {
            return Err(laravel::abort(404));
        }
        let row = target
            .store
            .find(arguments.get("proposal"))
            .await?
            .or_abort(404)?;
        let (definition, binding) = self.binding(&row).or_abort(404)?;
        if !binding
            .proposals
            .allows(&target.user, Operation::View, &target.record)
            .await?
        {
            return Err(laravel::abort(404));
        }
        if !row.is_open() {
            return Err(laravel::abort_with(409, REVIEWED));
        }
        Ok(Open {
            target,
            row,
            definition,
            binding,
        })
    }

    async fn entry(
        &self,
        context: &Context,
        target: &Target<M, A>,
        binding: &Binding<M, A>,
        row: &Row,
    ) -> laravel::Result<Map<String, Value>> {
        let original = row.original()?;
        let changes = row.changes()?;
        let current = values(&target.record, &changes.keys().cloned().collect::<Vec<_>>())?;
        let mut fields = Vec::new();
        let mut hidden = 0;
        for (name, value) in &changes {
            if !binding.proposals.can_read(&target.record, name).await? {
                hidden += 1;
                continue;
            }
            fields.push(json!({
                "name": name,
                "label": binding.proposals.label(context, name).await?,
                "original": original.get(name).cloned().unwrap_or(Value::Null),
                "suggested": value,
                "current": current[name],
            }));
        }

        let open = row.is_open();
        let proposals = &binding.proposals;
        let (user, record) = (&target.user, &target.record);
        let mut data = Map::from_iter([
            (
                "proposer".to_owned(),
                json!(name::<A>(context, Some(&row.proposer)).await?),
            ),
            ("status".to_owned(), json!(row.status)),
            ("fields".to_owned(), json!(fields)),
            ("hiddenFields".to_owned(), json!(hidden)),
        ]);
        if !open {
            data.insert(
                "decidedBy".to_owned(),
                json!(name::<A>(context, row.decided_by.as_deref()).await?),
            );
        }
        // A change to an attribute removed from the proposals can't be reviewed.
        let can_apply = open
            && hidden == 0
            && proposals.can_read_all(record).await?
            && proposals.allows(user, Operation::Apply, record).await?;
        let can_dismiss = open && proposals.allows(user, Operation::Dismiss, record).await?;
        data.insert("canApply".to_owned(), can_apply.into());
        data.insert("canDismiss".to_owned(), can_dismiss.into());
        Ok(data)
    }

    async fn dismiss(
        &self,
        context: &Context,
        arguments: &Map<String, Value>,
    ) -> laravel::Result<()> {
        let Open {
            target,
            row,
            binding,
            ..
        } = self.open(context, arguments).await?;
        binding
            .proposals
            .authorization_response(&target.user, Operation::Dismiss, &target.record)
            .await?
            .authorize()?;
        if !target
            .store
            .decide(row.id, "dismissed", &identify(&target.user)?)
            .await?
        {
            return Err(laravel::abort_with(409, REVIEWED));
        }
        Notification::new()
            .title("Suggestion dismissed")
            .success()
            .send(context.request())
    }

    async fn apply_form(&self, context: &Context) -> laravel::Result<Form> {
        let Open {
            target,
            row,
            definition,
            binding,
        } = self.open(context, context.arguments()).await?;
        binding
            .proposals
            .authorization_response(&target.user, Operation::Apply, &target.record)
            .await?
            .authorize()?;
        if !binding.proposals.can_read_all(&target.record).await? {
            return Err(laravel::abort(403));
        }

        let original = row.original()?;
        let changes = row.changes()?;
        let current = values(&target.record, &binding.names)?;
        // Compare suggested fields with what the proposer saw. Other fields start from their
        // latest values.
        let mut baseline = current.clone();
        let mut draft = current;
        for (name, value) in changes {
            baseline.insert(
                name.clone(),
                original.get(&name).cloned().unwrap_or(Value::Null),
            );
            draft.insert(name, value);
        }

        let key = M::META.key.get(&target.record).clone();
        let subject = record_subject(&self.resource, key);
        let names = binding.names.clone();
        let fill = move |context: Context| {
            let names = names.clone();
            async move { values(&*context.subject::<M>()?.or_abort(404)?, &names) }
        };
        let subject_key = format!("proposals.{}.{}", target.store.scope, row.id);
        let fields = binding.fields.clone();
        let review = Arc::new(Review {
            resource: Arc::clone(&self.resource),
            definition,
            binding,
            store: target.store,
            id: row.id,
            proposer: row.proposer.clone(),
        });
        let submit = move |context: Context, data: Map<String, Value>| {
            let review = Arc::clone(&review);
            async move { review.apply(&context, data).await }
        };

        Ok(Form::new("proposal")
            .subject(subject)
            .subject_key(subject_key)
            .fill_using(fill)
            .protect_against_conflicts(true)
            .open_from(baseline, draft)
            .schema(fields)
            .submit_action(false)
            .submit_using(submit))
    }
}

impl<M, A> Review<M, A>
where
    M: Model + Serialize,
    A: Model + Authenticatable<Id = <A as Model>::Key>,
{
    async fn apply(&self, context: &Context, data: Map<String, Value>) -> laravel::Result<()> {
        let subject = context.subject::<M>()?.or_abort(404)?;
        let user = context.request().user::<A>().await?.or_abort(401)?;
        let reviewer = identify(&user)?;
        let key = M::META.key.get(&subject).clone();
        let check = RecordCheck {
            required: false,
            identifier: None,
            lock: true,
        };
        let names = &self.binding.names;
        self.resource
            .action_transaction(&user, key.clone(), check, None, async |locked| {
                // Filament compared the draft with `subject`. Anything saved since then needs
                // another review.
                if values(&locked, names)? != values(&*subject, names)? {
                    return Err(laravel::Error::from(EditConflict));
                }
                self.binding
                    .proposals
                    .authorization_response(&user, Operation::Apply, &locked)
                    .await?
                    .authorize()?;
                if !self.store.decide(self.id, "applied", &reviewer).await? {
                    return Err(InvalidInput::new().with("proposal", REVIEWED).into());
                }
                let proposer = stored_user::<A>(context, Some(&self.proposer)).await?;
                // Record history credits the proposer for the request and the reviewer for the write.
                let mut change = Change::new("proposal").performed_by(&user);
                if let Some(proposer) = &proposer {
                    change = change.requested_by(proposer);
                }
                change
                    .run(async || {
                        (self.binding.run)(&self.resource, &self.definition, &user, key, data).await
                    })
                    .await
            })
            .await?;
        Notification::new()
            .title("Suggestion applied")
            .success()
            .send(context.request())
    }
}

impl<M, A> TimelineSource for RecordProposals<M, A>
where
    M: Model + Serialize,
    A: Model + Authenticatable<Id = <A as Model>::Key>,
{
    fn key(&self) -> &'static str {
        "proposals"
    }

    fn kind(&self) -> &'static str {
        "proposals"
    }

    fn page<'a>(
        &'a self,
        context: &'a Context,
        cursor: Option<&'a str>,
        focus: Option<&'a str>,
    ) -> BoxFuture<'a, Option<TimelinePage>> {
        Box::pin(async move {
            let Some(target) = self.target(context).await? else {
                return Ok(None);
            };
            let mut rows = target.store.page(cursor, focus, 26).await?;
            let mut next_cursor = None;
            if focus.is_none() && rows.len() > 25 {
                rows.pop();
                next_cursor = rows.last().map(|row| row.id.to_string());
            }

            let mut entries = Vec::new();
            for row in &rows {
                let Some((_, binding)) = self.binding(row) else {
                    continue;
                };
                if !binding
                    .proposals
                    .allows(&target.user, Operation::View, &target.record)
                    .await?
                {
                    continue;
                }
                entries.push(TimelineEntry {
                    id: row.id.to_string(),
                    occurred_at: row.created_at.clone(),
                    data: self.entry(context, &target, &binding, row).await?,
                });
            }
            Ok(Some(TimelinePage {
                entries,
                next_cursor,
                props: Map::from_iter([("scope".to_owned(), target.store.scope.clone().into())]),
            }))
        })
    }

    fn methods(&self) -> BTreeMap<String, Method> {
        let source = self.clone();
        BTreeMap::from([(
            "dismiss".to_owned(),
            Method::write(move |context: Context, arguments: Map<String, Value>| {
                let source = source.clone();
                async move { source.dismiss(&context, &arguments).await }
            }),
        )])
    }

    fn surfaces(&self) -> BTreeMap<String, Modal> {
        let source = self.clone();
        let modal = Modal::new()
            .heading("Review suggestion")
            .submit_action_label("Apply")
            .lazy(true)
            .apply_using("proposal", |_, _: IgnoredAny| async { Ok(()) })
            .schema(move |context: Context| {
                let source = source.clone();
                async move { Ok(Schema::new([source.apply_form(&context).await?])) }
            });
        BTreeMap::from([("applyProposal".to_owned(), modal)])
    }
}

/// The display name of a stored user identity, while that user still exists.
async fn name<A>(context: &Context, identity: Option<&str>) -> laravel::Result<Option<String>>
where
    A: Model + Authenticatable<Id = <A as Model>::Key>,
{
    Ok(stored_user::<A>(context, identity)
        .await?
        .map(|user| display_name(&user)))
}

/// The user a stored identity names, while that user still exists.
async fn stored_user<A>(context: &Context, identity: Option<&str>) -> laravel::Result<Option<A>>
where
    A: Model + Authenticatable<Id = <A as Model>::Key>,
{
    let Some(identity) = identity else {
        return Ok(None);
    };
    let Ok((kind, id)) = serde_json::from_str::<(String, A::Key)>(identity) else {
        return Ok(None);
    };
    if kind != type_name::<A>() {
        return Ok(None);
    }
    let Some(user) = context.new_query::<A>()?.find(id).await? else {
        return Ok(None);
    };
    Ok((identify(&user)? == identity).then_some(user))
}
