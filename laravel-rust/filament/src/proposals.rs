//! Suggested changes that someone else reviews and applies with a registered resource action.

mod record_proposals;
mod store;

use std::any::{Any, TypeId};
use std::fmt;
use std::str::FromStr;
use std::sync::Arc;

use bigdecimal::BigDecimal;
use laravel::OrAbort;
use laravel::auth::{Ability, Access, Authenticatable};
use laravel::model::Model;
use laravel::str::Str;
use laravel::validation::InvalidInput;
use serde::Serialize;
use serde::de::{DeserializeOwned, IgnoredAny};
use serde_json::{Map, Value};

pub use self::record_proposals::RecordProposals;
use self::store::Store;
pub use self::store::migrate_proposals;
use crate::actions::{Action, ActionHandle, UiHandler};
use crate::collaboration::audience::identify;
use crate::forms::{BoxFuture, Form};
use crate::notifications::Notification;
use crate::props::Prop;
use crate::resources::Resource;
use crate::schemas::{Inner, Modal};
use crate::{Attribute, Attributes, Context, Schema, Subject};

/// What someone does with a proposal, passed to [`Proposals::authorize_using`].
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize)]
#[serde(rename_all = "camelCase")]
pub enum Operation {
    /// Stores new values for review.
    Suggest,
    /// Shows a stored proposal in a timeline.
    View,
    /// Closes a proposal without changing the record.
    Dismiss,
    /// Runs the action with the reviewed values.
    Apply,
}

type Policy<M, A> =
    Arc<dyn for<'a> Fn(&'a A, Operation, &'a M) -> BoxFuture<'a, Access> + Send + Sync>;

/// The record attributes people may suggest changes to, and who may suggest and review them.
pub struct Proposals<M, A> {
    attributes: Arc<Vec<Attribute>>,
    policy: Option<Policy<M, A>>,
}

impl<M, A> Proposals<M, A> {
    /// Accepts the attribute variants people may suggest, such as
    /// `[ProductAttribute::Price, ProductAttribute::Stock]`.
    ///
    /// # Panics
    /// Panics without attributes or with two attributes for the same field.
    #[must_use]
    pub fn new<T: Attributes>(attributes: impl IntoIterator<Item = T>) -> Self {
        let mut list: Vec<Attribute> = Vec::new();
        for attribute in attributes {
            let attribute = attribute.attribute();
            assert!(
                list.iter().all(|other| other.name() != attribute.name()),
                "proposals require distinct attributes"
            );
            list.push(attribute);
        }
        assert!(!list.is_empty(), "proposals need at least one attribute");
        Self {
            attributes: Arc::new(list),
            policy: None,
        }
    }

    /// Shows a record's proposals in a timeline whose subject is the record.
    #[must_use]
    pub fn for_record(resource: &Arc<Resource<M, A>>) -> RecordProposals<M, A>
    where
        M: Model,
    {
        RecordProposals::new(Arc::clone(resource))
    }

    /// Decides each operation for a user and record. Required: without it, Filament fails
    /// every operation.
    #[must_use]
    pub fn authorize_using<Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, (Operation, &'a M), Marker> + 'static,
    ) -> Self
    where
        A: Sync,
        M: Sync,
    {
        self.policy = Some(Arc::new(move |user, operation, record| {
            Box::pin(authorize.check(Some(user), (operation, record)))
        }));
        self
    }

    /// Returns the decision for an operation without enforcing it.
    ///
    /// # Errors
    /// Returns the policy's error, or an error without [`Self::authorize_using`].
    pub async fn authorization_response(
        &self,
        user: &A,
        operation: Operation,
        record: &M,
    ) -> laravel::Result<Access> {
        let policy = self
            .policy
            .as_ref()
            .ok_or_else(|| laravel::Error::msg("proposals require authorize_using()"))?;
        policy(user, operation, record).await
    }

    async fn allows(&self, user: &A, operation: Operation, record: &M) -> laravel::Result<bool> {
        Ok(self
            .authorization_response(user, operation, record)
            .await?
            .allowed())
    }

    fn attribute(&self, name: &str) -> Option<&Attribute> {
        self.attributes
            .iter()
            .find(|attribute| attribute.name() == name)
    }

    async fn can_read(&self, record: &M, name: &str) -> laravel::Result<bool>
    where
        M: Clone + Send + Sync + 'static,
    {
        match self.attribute(name) {
            Some(attribute) => Ok(attribute
                .view_authorization_response(Some(record))
                .await?
                .allowed()),
            None => Ok(false),
        }
    }

    /// Whether the user may view every attribute people may suggest, which suggesting and
    /// applying show.
    async fn can_read_all(&self, record: &M) -> laravel::Result<bool>
    where
        M: Clone + Send + Sync + 'static,
    {
        for attribute in self.attributes.iter() {
            if !attribute
                .view_authorization_response(Some(record))
                .await?
                .allowed()
            {
                return Ok(false);
            }
        }
        Ok(true)
    }

    async fn label(&self, context: &Context, name: &str) -> laravel::Result<String> {
        if let Some(label) = self
            .attribute(name)
            .and_then(|attribute| attribute.label.as_ref())
        {
            let label = label.resolve(context).await?;
            if !label.trim().is_empty() {
                return Ok(label);
            }
        }
        Ok(name.headline())
    }
}

impl<M, A> Clone for Proposals<M, A> {
    fn clone(&self) -> Self {
        Self {
            attributes: Arc::clone(&self.attributes),
            policy: self.policy.clone(),
        }
    }
}

impl<M, A> fmt::Debug for Proposals<M, A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Proposals")
            .field("attributes", &self.attributes)
            .finish_non_exhaustive()
    }
}

type Run<M, A> = Arc<
    dyn for<'a> Fn(
            &'a Resource<M, A>,
            &'a Action,
            &'a A,
            <M as Model>::Key,
            Map<String, Value>,
        ) -> BoxFuture<'a, ()>
        + Send
        + Sync,
>;

type Suggest<M, A> = fn(Action, &Arc<Resource<M, A>>, &Arc<Binding<M, A>>) -> Action;

/// A registered action's proposal settings with its typed handler.
pub(crate) struct Binding<M: Model, A> {
    name: String,
    proposals: Proposals<M, A>,
    names: Vec<String>,
    fields: Schema,
    run: Run<M, A>,
    suggest: Suggest<M, A>,
}

/// A registered action's [`Binding`] for its own model and user types.
#[derive(Clone)]
pub(crate) struct Erased(Arc<dyn Any + Send + Sync>);

impl Erased {
    pub(crate) fn binding<M: Model, A: 'static>(&self) -> Option<Arc<Binding<M, A>>> {
        Arc::clone(&self.0).downcast().ok()
    }

    pub(crate) fn suggestion<M: Model, A: 'static>(
        &self,
        resource: &Arc<Resource<M, A>>,
    ) -> Option<Suggestion> {
        let binding = self.binding::<M, A>()?;
        let resource = Arc::clone(resource);
        Some(Suggestion(Arc::new(move |action| {
            (binding.suggest)(action, &resource, &binding)
        })))
    }
}

impl fmt::Debug for Erased {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str("Proposals")
    }
}

/// Turns a placed copy of a registered action into its suggestion copy.
#[derive(Clone)]
pub(crate) struct Suggestion(pub(crate) Arc<dyn Fn(Action) -> Action + Send + Sync>);

impl fmt::Debug for Suggestion {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str("Suggestion")
    }
}

impl<F, A, M, I, R> ActionHandle<F, ((A, M), (I,), R)>
where
    A: Model + Authenticatable<Id = <A as Model>::Key>,
    M: Model + Serialize,
    I: DeserializeOwned + Send + 'static,
    R: 'static,
    F: for<'a> UiHandler<'a, A, (M,), (I,), I, R> + Send + Sync + 'static,
{
    /// Lets people suggest values for the listed attributes, which someone else reviews and
    /// applies by running this handler. Call it after `handler()`. The action's `schema()` must
    /// hold one field for each attribute and nothing else, and it can't
    /// [require a read identifier](Self::requires_read_identifier).
    ///
    /// # Panics
    /// Panics without [`Proposals::authorize_using`] or when the schema doesn't match the
    /// attributes. Registering the action panics when it also requires a read identifier.
    #[must_use]
    pub fn proposals(mut self, proposals: Proposals<M, A>) -> Self {
        assert!(
            proposals.policy.is_some(),
            "proposals require authorize_using()"
        );
        let (names, fields) = proposal_fields(&self.action, &proposals);
        let handler = Arc::clone(&self.handler);
        let run: Run<M, A> = Arc::new(move |resource, definition, user, key, data| {
            let handler = Arc::clone(&handler);
            Box::pin(async move {
                let input: I = serde_json::from_value(Value::Object(data)).map_err(|error| {
                    laravel::Error::msg(format!(
                        "the proposal doesn't fit the action's input type: {error}"
                    ))
                })?;
                resource
                    .with_action_record(user, key, definition, None, async |model| {
                        handler.invoke(user, (model,), input).await.map(drop)
                    })
                    .await
            })
        });
        let binding = Binding {
            name: self.action.name().to_owned(),
            proposals,
            names,
            fields,
            run,
            suggest: suggest::<M, A>,
        };
        Arc::make_mut(&mut self.action).proposals = Some(Erased(Arc::new(binding)));
        self
    }
}

fn proposal_fields<M, A>(action: &Action, proposals: &Proposals<M, A>) -> (Vec<String>, Schema) {
    let schema = action
        .schema
        .as_ref()
        .and_then(Prop::value)
        .expect("an action with proposals needs a fixed schema()");
    let mut names: Vec<String> = Vec::new();
    for component in schema.components.iter() {
        let Inner::Field(field) = &*component.0 else {
            panic!(
                "an action with proposals needs one field for each proposal attribute and nothing else"
            );
        };
        let name = &field.base().name;
        assert!(
            proposals.attribute(name).is_some() && !names.contains(name),
            "an action with proposals needs one field for each proposal attribute and nothing else"
        );
        names.push(name.clone());
    }
    assert_eq!(
        names.len(),
        proposals.attributes.len(),
        "an action with proposals needs one field for each proposal attribute and nothing else"
    );
    (names, schema.clone())
}

fn suggest<M, A>(
    action: Action,
    resource: &Arc<Resource<M, A>>,
    binding: &Arc<Binding<M, A>>,
) -> Action
where
    A: Model + Authenticatable<Id = <A as Model>::Key>,
    M: Model + Serialize,
{
    let (source, proposals) = (Arc::clone(resource), Arc::clone(binding));
    let authorized = Prop::from(move |context: Context| {
        let (resource, binding) = (Arc::clone(&source), Arc::clone(&proposals));
        async move {
            let Some(user) = context.request().user::<A>().await? else {
                return Ok(false);
            };
            let Some(record) = viewable_subject(&resource, &context, &user).await? else {
                return Ok(false);
            };
            // The form shows every proposal attribute's saved value.
            Ok(binding.proposals.can_read_all(&record).await?
                && binding
                    .proposals
                    .allows(&user, Operation::Suggest, &record)
                    .await?)
        }
    });
    let (source, proposals) = (Arc::clone(resource), Arc::clone(binding));
    let modal = Modal::new()
        .submit_action_label("Send suggestion")
        .lazy(true)
        .apply_using("suggestion", |_, _: IgnoredAny| async { Ok(()) })
        .schema(move |context: Context| {
            let (resource, binding) = (Arc::clone(&source), Arc::clone(&proposals));
            async move {
                Ok(Schema::new([suggestion_form(
                    &resource, &binding, &context,
                )
                .await?]))
            }
        });
    // Reload the page so its timeline shows the new suggestion.
    let redirect =
        Prop::from(|context: Context| async move { Ok(context.request().path().to_owned()) });
    action.into_suggestion(authorized, modal, redirect)
}

/// The form that suggests changes. It protects against conflicts, so a suggestion can't revert a
/// save made while the form is open.
async fn suggestion_form<M, A>(
    resource: &Arc<Resource<M, A>>,
    binding: &Arc<Binding<M, A>>,
    context: &Context,
) -> laravel::Result<Form>
where
    A: Model + Authenticatable<Id = <A as Model>::Key>,
    M: Model + Serialize,
{
    let user = context.request().user::<A>().await?.or_abort(401)?;
    let record = viewable_subject(resource, context, &user)
        .await?
        .or_abort(404)?;
    if !binding.proposals.can_read_all(&record).await? {
        return Err(laravel::abort(404));
    }
    binding
        .proposals
        .authorization_response(&user, Operation::Suggest, &record)
        .await?
        .authorize()?;
    let store = Store::for_record(context, &resource.slug, &record)?.or_abort(404)?;
    let subject_key = format!("proposals.{}", store.scope);
    let names = binding.names.clone();
    let fill = move |context: Context| {
        let names = names.clone();
        async move { values(&*context.subject::<M>()?.or_abort(404)?, &names) }
    };
    let (source, proposals, store) = (Arc::clone(resource), Arc::clone(binding), Arc::new(store));
    let submit = move |context: Context, data: Map<String, Value>| {
        let (resource, binding, store) = (
            Arc::clone(&source),
            Arc::clone(&proposals),
            Arc::clone(&store),
        );
        async move { send_suggestion(&resource, &binding, &store, &context, &data).await }
    };
    let key = M::META.key.get(&record).clone();
    Ok(Form::new("suggestion")
        .subject(record_subject(resource, key))
        .subject_key(subject_key)
        .fill_using(fill)
        .protect_against_conflicts(true)
        .schema(binding.fields.clone())
        .submit_action(false)
        .submit_using(submit))
}

/// Stores the values that differ from the subject the form compared them with, which includes
/// any saves the user reviewed.
async fn send_suggestion<M, A>(
    resource: &Resource<M, A>,
    binding: &Binding<M, A>,
    store: &Store,
    context: &Context,
    data: &Map<String, Value>,
) -> laravel::Result<()>
where
    A: Model + Authenticatable<Id = <A as Model>::Key>,
    M: Model + Serialize,
{
    let subject = context.subject::<M>()?.or_abort(404)?;
    let user = context.request().user::<A>().await?.or_abort(401)?;
    if !resource.can_view_any(&user).await?
        || !resource.can_view(&user, &subject).await?
        || !binding.proposals.can_read_all(&subject).await?
    {
        return Err(laravel::abort(404));
    }
    binding
        .proposals
        .authorization_response(&user, Operation::Suggest, &subject)
        .await?
        .authorize()?;

    let original = values(&*subject, &binding.names)?;
    let mut changes = Map::new();
    for name in &binding.names {
        // Submitted values can differ in type from the model's, such as `"89"` and `89`.
        if let Some(value) = data.get(name)
            && !loosely_equal(value, &original[name])
        {
            changes.insert(name.clone(), value.clone());
        }
    }
    if changes.is_empty() {
        return Err(InvalidInput::new()
            .with(&binding.names[0], "Change at least one value to suggest.")
            .into());
    }

    store
        .create(&binding.name, &identify(&user)?, &original, &changes)
        .await?;
    Notification::new()
        .title("Suggestion sent")
        .success()
        .send(context.request())
}

/// The record with this key, freshly read through the resource for the signed-in user.
fn record_subject<M, A>(resource: &Arc<Resource<M, A>>, key: M::Key) -> Subject
where
    A: Model + Authenticatable<Id = <A as Model>::Key>,
    M: Model + Serialize,
{
    let resource = Arc::clone(resource);
    Subject::of::<M>().resolve_using(move |context: Context| {
        let (resource, key) = (Arc::clone(&resource), key.clone());
        async move {
            let user = context.request().user::<A>().await?.or_abort(401)?;
            resource
                .scoped(&user, Some(&key))?
                .find(key)
                .await?
                .or_abort(404)
        }
    })
}

/// The subject, freshly read through the resource, when the user may view it.
async fn viewable_subject<M: Model, A: 'static>(
    resource: &Resource<M, A>,
    context: &Context,
    user: &A,
) -> laravel::Result<Option<M>> {
    if context.subject_type() != Some(TypeId::of::<M>()) {
        return Ok(None);
    }
    let Some(subject) = context.subject::<M>()? else {
        return Ok(None);
    };
    if !resource.can_view_any(user).await? {
        return Ok(None);
    }
    let key = M::META.key.get(&subject).clone();
    let Some(record) = resource.scoped(user, Some(&key))?.find(key).await? else {
        return Ok(None);
    };
    Ok(resource.can_view(user, &record).await?.then_some(record))
}

/// The record's values for these attributes, as its serialization holds them.
fn values<M: Serialize>(record: &M, names: &[String]) -> laravel::Result<Map<String, Value>> {
    let Value::Object(mut serialized) = serde_json::to_value(record)? else {
        return Err(laravel::Error::msg(
            "a record with proposals must serialize to an object",
        ));
    };
    Ok(names
        .iter()
        .map(|name| (name.clone(), serialized.remove(name).unwrap_or(Value::Null)))
        .collect())
}

/// Whether a submitted value matches a saved one, treating numbers and numeric strings by value.
fn loosely_equal(left: &Value, right: &Value) -> bool {
    if left == right {
        return true;
    }
    match (number(left), number(right)) {
        (Some(left), Some(right)) => left == right,
        _ => matches!(
            (left, right),
            (Value::Null, Value::String(text)) | (Value::String(text), Value::Null) if text.is_empty()
        ),
    }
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
    use serde_json::json;

    assert!(loosely_equal(&json!("89"), &json!(89)));
    assert!(loosely_equal(&json!("89.00"), &json!("89")));
    assert!(loosely_equal(&json!(""), &json!(null)));
    assert!(!loosely_equal(&json!("79"), &json!(89)));
    assert!(!loosely_equal(&json!("Lamp"), &json!("lamp")));
}
