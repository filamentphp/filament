use std::collections::BTreeMap;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::model::Model;
use laravel::validation::InvalidInput;
use serde::de::{DeserializeOwned, IgnoredAny};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use super::approval::{Guarded, on_behalf_of, request_on_record};
use super::reviewer::can_request;
use super::{Action, ActionHandle, StaleRecord, UiHandler};
use crate::Context;
use crate::forms::{BoxFuture, Form};
use crate::resources::{RecordCheck, Resource};
use crate::schemas::Inner;

type Data = Map<String, Value>;
type Factory = Box<dyn Fn(&Arc<Action>) -> Box<dyn TaskAction> + Send + Sync>;

#[derive(Serialize, Deserialize, PartialEq)]
pub(crate) struct Confirmation {
    pub action: String,
    pub target: String,
    pub input: Data,
    source: Data,
    version: String,
    handler: String,
    identifier: Option<String>,
    /// Whether confirming stores the change for a reviewer to apply instead of running it.
    #[serde(default)]
    pub proposal: bool,
}

impl Confirmation {
    /// Each input's field label from `action`'s schema, or its name, and its value. Values other
    /// than strings keep their exact JSON so the browser doesn't round large integers.
    pub(crate) async fn display_input(
        &self,
        context: &Context,
        action: Option<&Action>,
    ) -> laravel::Result<Vec<Value>> {
        let labels = match action {
            Some(action) => {
                action
                    .input_labels(&context.with_state(self.source.clone()))
                    .await?
            }
            None => BTreeMap::new(),
        };
        Ok(self
            .input
            .iter()
            .map(|(name, value)| {
                let label = labels.get(name).unwrap_or(name);
                let value = value
                    .as_str()
                    .map_or_else(|| value.to_string(), str::to_owned);
                json!({"label":label, "value":value})
            })
            .collect())
    }
}

impl<F, A, M, Args, R> ActionHandle<F, ((A, M), Args, R)>
where
    A: Authenticatable + Model,
    M: Model + Serialize,
    Args: Input,
    R: Send + 'static,
    F: for<'u> UiHandler<'u, A, (M,), Args, Args::Value, R> + Send + Sync + 'static,
{
    /// Allows a retryable record action to be offered through `Agent::task_actions()`.
    #[must_use]
    pub fn agent_tasks(mut self, enabled: bool) -> Self {
        if !enabled {
            Arc::make_mut(&mut self.action).task = None;
            return self;
        }
        let handler = Arc::clone(&self.handler);
        // Capture only the handler. Use the final registered definition for every check.
        let factory: Factory = Box::new(move |action| {
            Box::new(Self::from_parts(Arc::clone(action), Arc::clone(&handler)))
        });
        Arc::make_mut(&mut self.action).task = Some(Arc::new(factory));
        self
    }
}

impl Action {
    pub(crate) fn task_handler(self: &Arc<Self>) -> laravel::Result<Box<dyn TaskAction>> {
        let factory = self
            .task
            .as_ref()
            .and_then(|task| task.downcast_ref::<Factory>())
            .or_abort(404)?;
        Ok(factory(self))
    }

    pub(crate) async fn task_available(
        self: &Arc<Self>,
        context: &Context,
    ) -> laravel::Result<bool> {
        if self.task.is_none() || !self.retryable {
            return Ok(false);
        }
        self.task_handler()?.available(context).await
    }

    async fn task_fields(&self, context: &Context) -> laravel::Result<bool> {
        let Some((properties, _)) = self.input_json_schema() else {
            return Ok(false);
        };
        let Some(schema) = &self.schema else {
            return Ok(true);
        };
        let schema = schema.value().or_abort(409)?;
        if schema.components.len() != properties.len() {
            return Ok(false);
        }
        for component in schema.components.iter() {
            let Inner::Field(field) = &*component.0 else {
                return Ok(false);
            };
            let base = field.base();
            if base.subject.is_some()
                || field.upload_policy().is_some()
                || field.agent_draft(context).await?.is_none()
                || base.hidden.resolve(context).await?
                || base.disabled.resolve(context).await?
                || !base.submitted.resolve(context).await?
            {
                return Ok(false);
            }
        }
        Ok(true)
    }
}

#[doc(hidden)]
pub trait Input: 'static {
    type Value: DeserializeOwned + Send + 'static;
    const HAS_FIELDS: bool;
    fn mapped(value: &Self::Value) -> laravel::Result<Data>;
}

impl Input for () {
    type Value = IgnoredAny;
    const HAS_FIELDS: bool = false;
    fn mapped(_: &IgnoredAny) -> laravel::Result<Data> {
        Ok(Data::new())
    }
}

impl<I: DeserializeOwned + Serialize + Send + 'static> Input for (I,) {
    type Value = I;
    const HAS_FIELDS: bool = true;
    fn mapped(value: &I) -> laravel::Result<Data> {
        Ok(serde_json::from_value(serde_json::to_value(value)?)?)
    }
}

pub(crate) trait TaskAction: Send + Sync {
    fn available<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, bool>;
    fn prepare<'a>(&'a self, context: &'a Context, source: Data) -> BoxFuture<'a, Confirmation>;
    fn confirm<'a>(
        &'a self,
        context: &'a Context,
        change: &'a Confirmation,
        agent: &'static str,
        recheck: BoxFuture<'a, Context>,
    ) -> BoxFuture<'a, Option<String>>;
    /// The decision, or for an applied proposal how applying it ended.
    fn review<'a>(&'a self, context: &'a Context, id: &'a str) -> BoxFuture<'a, Option<String>>;
    fn attempt<'a>(
        &'a self,
        context: &'a Context,
        change: &'a Confirmation,
        approval: Option<&'a str>,
        id: &'a str,
        recheck: BoxFuture<'a, Context>,
    ) -> BoxFuture<'a, String>;
    fn outcome<'a>(&'a self, context: &'a Context, id: &'a str) -> BoxFuture<'a, String>;

    fn verify<'a>(&'a self, context: &'a Context, change: &'a Confirmation) -> BoxFuture<'a, ()> {
        Box::pin(async move {
            match self.prepare(context, change.source.clone()).await {
                Ok(current) if current == *change => Ok(()),
                Err(error) if error.status().as_u16() != 422 => Err(error),
                _ => Err(laravel::Error::new(409, StaleRecord)),
            }
        })
    }
}

fn resource<M: Model, A: 'static>(context: &Context) -> laravel::Result<&Resource<M, A>> {
    context
        .panel
        .resource(context.resource_slug().or_abort(404)?)
}

impl<F, A, M, Args, R> TaskAction for ActionHandle<F, ((A, M), Args, R)>
where
    A: Authenticatable + Model,
    M: Model + Serialize,
    Args: Input,
    R: Send + 'static,
    F: for<'u> UiHandler<'u, A, (M,), Args, Args::Value, R> + Send + Sync + 'static,
{
    fn available<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, bool> {
        Box::pin(async move {
            let model = context.subject::<M>()?.or_abort(404)?;
            if self.action.schema.is_some() != Args::HAS_FIELDS
                || !self.action.allows_review(context, &*model).await?
                || !self.action.task_fields(context).await?
            {
                return Ok(false);
            }
            // As on the page, offering a proposal requires permission to request it.
            let Some(fields) = self.action.review_fields() else {
                return Ok(true);
            };
            let user = context.request().user::<A>().await?.or_abort(401)?;
            let key = M::META.key.get(&model).to_string();
            can_request(resource(context)?, &*self.required()?, fields, &user, &key).await
        })
    }

    fn prepare<'a>(&'a self, context: &'a Context, source: Data) -> BoxFuture<'a, Confirmation> {
        Box::pin(async move {
            let resource = resource::<M, A>(context)?;
            let user = context.request().user::<A>().await?.or_abort(401)?;
            let model = context.subject::<M>()?.or_abort(404)?;
            let key = M::META.key.get(&model).to_string();
            resource.authorize_view_any(&user).await?;
            resource.authorize_view(&user, &model).await?;
            let (properties, _) = self.action.input_json_schema().or_abort(404)?;
            if source.keys().any(|name| !properties.contains_key(name)) {
                return Err(laravel::abort(422));
            }
            if !self.available(&context.with_state(source.clone())).await? {
                return Err(laravel::abort(403));
            }
            let value = if let Some(schema) = &self.action.schema {
                Form::new("input")
                    .schema(schema.value().or_abort(409)?.clone())
                    .submit_directly(true)
                    .action_input(context, &source)
                    .await?
                    .0
            } else {
                Value::Object(Data::new())
            };
            let input = Args::mapped(&serde_json::from_value(value)?)?;
            let mut proposal = false;
            if let Some(required) = self.action.approval::<A, M>()?
                && !required
                    .can_submit_directly(&user, Some(&model), Some(&key), Some(&input))
                    .await?
            {
                required
                    .review(resource)
                    .authorize_request(&user, Some(&model), Some(&key), &input)
                    .await?;
                // A reviewer applies a proposal, so the task never runs it.
                proposal = required.reviewer_applies();
            }
            Ok(Confirmation {
                action: self.action.name().to_owned(),
                target: format!("{} #{key}", resource.get_record_title(&user, &model).await?),
                input,
                source,
                version: resource.task_version(&user, &model)?,
                handler: format!("{:?}", self.action.handler_kind),
                identifier: resource.read_identifier(&user, &model)?,
                proposal,
            })
        })
    }

    fn confirm<'a>(
        &'a self,
        context: &'a Context,
        change: &'a Confirmation,
        agent: &'static str,
        recheck: BoxFuture<'a, Context>,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            let resource = resource::<M, A>(context)?;
            let user = context.request().user::<A>().await?.or_abort(401)?;
            let key = context.page_record_key::<M>()?;
            resource
                .action_transaction(
                    &user,
                    key.clone(),
                    RecordCheck::LOCK_ONLY,
                    None,
                    async |model| {
                        let context = recheck.await?.with_fresh_record(model.clone());
                        self.verify(&context, change).await?;
                        let user = context.request().user::<A>().await?.or_abort(401)?;
                        let Some(required) = self.action.approval::<A, M>()? else {
                            return Ok(None);
                        };
                        if required
                            .can_submit_directly(
                                &user,
                                Some(&model),
                                Some(&key.to_string()),
                                Some(&change.input),
                            )
                            .await?
                        {
                            return Ok(None);
                        }
                        let mut request = request_on_record(
                            &self.action,
                            resource,
                            &user,
                            key,
                            Ok(change.input.clone()),
                            None,
                        );
                        // A reviewer compares a proposal with the record's current values instead
                        // of a read identifier.
                        if let Some(identifier) = &change.identifier
                            && !change.proposal
                        {
                            request = request.read_identifier(identifier);
                        }
                        // As when verifying, input the record no longer accepts, such as a
                        // proposal it already matches, is stale.
                        match on_behalf_of(agent, request).await {
                            Ok(request) => Ok(Some(request.id)),
                            Err(error) if error.is::<InvalidInput>() => {
                                Err(laravel::Error::new(409, StaleRecord))
                            }
                            Err(error) => Err(error),
                        }
                    },
                )
                .await
        })
    }

    fn review<'a>(&'a self, context: &'a Context, id: &'a str) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            let user = context.request().user::<A>().await?.or_abort(401)?;
            let required = self.required()?;
            let review = required.review(resource::<M, A>(context)?);
            let rounds = review.rounds()?;
            let row = rounds.row(id, false).await?.or_abort(404)?;
            if row.origin != rounds.panel || row.requester != review.participant(&user)? {
                return Err(laravel::abort(403));
            }
            if row.superseded_at.is_some() {
                return Err(laravel::Error::new(409, StaleRecord));
            }
            if row.decision.as_deref() == Some("approved") && required.reviewer_applies() {
                return Ok(Some(row.outcome.unwrap_or_else(|| "unknown".to_owned())));
            }
            Ok(row.decision)
        })
    }

    fn attempt<'a>(
        &'a self,
        context: &'a Context,
        change: &'a Confirmation,
        approval: Option<&'a str>,
        id: &'a str,
        recheck: BoxFuture<'a, Context>,
    ) -> BoxFuture<'a, String> {
        Box::pin(async move {
            let resource = resource::<M, A>(context)?;
            let user = context.request().user::<A>().await?.or_abort(401)?;
            let key = context.page_record_key::<M>()?;
            let request = self
                .request(resource, &user, id)?
                .with_identifier(change.identifier.as_deref())
                .with_approval(self.action.approval()?.map(Guarded::Record), approval, None);
            let input = Value::Object(change.input.clone());
            let data = serde_json::from_value(input.clone())?;
            if Args::mapped(&data)? != change.input {
                return Err(laravel::abort(409));
            }
            let receipt = self
                .execute_checked_record(
                    request,
                    key,
                    input,
                    true,
                    async |model: &M| {
                        let context = recheck.await?.with_fresh_record(model.clone());
                        self.verify(&context, change).await?;
                        Ok(Some(context.request().user::<A>().await?.or_abort(401)?))
                    },
                    async |user: &A, model| {
                        self.handler
                            .invoke(user, (model,), data)
                            .await
                            .map_err(|error| {
                                if error.is::<StaleRecord>() {
                                    laravel::abort(409)
                                } else {
                                    error
                                }
                            })
                    },
                )
                .await?;
            Ok(receipt.outcome)
        })
    }

    fn outcome<'a>(&'a self, context: &'a Context, id: &'a str) -> BoxFuture<'a, String> {
        Box::pin(async move {
            let user = context.request().user::<A>().await?.or_abort(401)?;
            Ok(self.result(resource(context)?, &user, id).await?.outcome)
        })
    }
}
