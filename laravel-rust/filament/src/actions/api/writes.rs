use std::collections::BTreeMap;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::http::Response;
use laravel::model::Model;
use laravel::validation::InvalidInput;
use serde::Serialize;
use serde_json::{Map, Value, json};

use super::{
    Attempt, Document, Guarded, Pending, Snapshot, Target, direct_outcome, document, failure,
    receipt_response, rejected, response, run_approved, settle, unknown, valid_id,
};
use crate::Context;
use crate::actions::approval::Required;
use crate::actions::parent_relationship::Parent;
use crate::actions::receipts::Claim;
use crate::actions::{Action, ActionFailed, DeleteAction, RegisteredAction};
use crate::context::ActionStop;
use crate::history::Change;
use crate::models::TenantOwnership;
use crate::resources::{RecordCheck, Resource, Write};

impl crate::resources::source::SourceResource {
    pub(crate) async fn write_source_api(
        &self,
        context: &Context,
        operation: Write,
    ) -> laravel::Result<Response> {
        let input = document(context, false, false, Some((operation, &self.slug)))?;
        self.run_source_write(context, operation, context.request().route("key"), input)
            .await
    }

    /// Runs a source write with a document already read from a request or an agent tool.
    pub(crate) async fn run_source_write(
        &self,
        context: &Context,
        operation: Write,
        key: Option<&str>,
        input: Document,
    ) -> laravel::Result<Response> {
        // A data source has no link to a parent to send values for.
        if input.pivot.is_some() {
            return Err(laravel::abort(400));
        }
        let result = self
            .run_source_action(
                operation,
                context,
                key,
                input.input,
                input.identifier.as_deref(),
                crate::actions::source::SourceInput::Api,
            )
            .await;
        let mut body = json!({"meta":{"outcome":"success"}});
        match result {
            Ok(Some(saved)) => match self.source_result(context, saved).await {
                Ok(Some(record)) => body["data"] = record,
                Ok(None) => (),
                Err(error) => return Ok(unknown(error)),
            },
            Ok(None) => (),
            Err(error) => {
                let error = if let Some(message) = rejection(&error) {
                    InvalidInput::new().with("", message).into()
                } else {
                    error
                };
                return rejected(failure(error, "/data/attributes", None, false), false);
            }
        }
        Ok(response(
            if operation == Write::Create { 201 } else { 200 },
            body,
        ))
    }
}

impl<M: Model + Serialize, A: Send + Sync + 'static> Resource<M, A> {
    pub(crate) async fn write_for_api(
        &self,
        access: &A,
        context: &Context,
        operation: Write,
    ) -> laravel::Result<Response> {
        let action = self.actions.definition(operation.action()).or_abort(404)?;
        let request = context.request();
        self.authorize_view_any(access).await?;
        let parent = action.parent(self, context, None)?;
        let bound;
        let context = if let Some(parent) = &parent {
            bound = context.for_action_parent((parent.resolve)(access, false).await?.owner);
            &bound
        } else {
            context
        };
        let (action, required, attempt) = self.api_write(access, operation, parent)?;
        if let Some(id) = request.route("requestId") {
            if !valid_id(id) || request.uri().query().is_some() {
                return Err(laravel::abort(400));
            }
            let attempt = attempt(id)?.with_approval(required.map(Guarded::Record), None, None);
            return receipt_response(self, context, attempt.read(None).await?);
        }

        let key = match operation {
            Write::Create => None,
            _ => Some(request.route_as::<M::Key>("key")?),
        };
        let input = document(
            context,
            action.retryable,
            required.is_some(),
            Some((operation, &self.slug)),
        )?;
        self.run_api_write(access, context, operation, key, input)
            .await
    }

    /// The registered action for an API write, its approval rules, and a way to start a receipt
    /// attempt for a request ID.
    #[expect(
        clippy::type_complexity,
        reason = "a type alias can't name the returned closure"
    )]
    fn api_write<'a>(
        &'a self,
        access: &'a A,
        operation: Write,
        parent: Option<Parent<M>>,
    ) -> laravel::Result<(
        &'a Arc<Action>,
        Option<Arc<Required<A, M>>>,
        impl Fn(&'a str) -> laravel::Result<Attempt<'a, A, M>>,
    )> {
        let action = self.actions.definition(operation.action()).or_abort(404)?;
        let required = action
            .approval::<A, M>()?
            .map(|rules| rules.for_parent(parent.clone()));
        let attempt = move |id: &'a str| {
            let target = match operation {
                Write::Create => Target::Resource(action.guard()?),
                _ => Target::Record(action.guard()?),
            };
            let mut attempt = Attempt::new(self, access, target, action.name(), id)?
                .with_parent(parent.clone())?;
            attempt.api = true;
            Ok::<_, laravel::Error>(attempt)
        };
        Ok((action, required, attempt))
    }

    /// Runs a resource write with a document already read from a request or an agent tool.
    /// Callers authorize the resource first.
    pub(crate) async fn run_api_write(
        &self,
        access: &A,
        context: &Context,
        operation: Write,
        key: Option<M::Key>,
        mut input: Document,
    ) -> laravel::Result<Response> {
        // The attempt borrows the request ID for as long as the action, which outlives `input`.
        let request_id = input.request_id.clone();
        let request = context.request();
        let action = self.actions.definition(operation.action()).or_abort(404)?;
        let parent = action.parent(self, context, None)?;
        let related = parent.is_some();
        // Only a related write has a link to the parent to send values for.
        if !related && input.pivot.is_some() {
            return Err(laravel::abort(400));
        }
        let (action, required, attempt) = self.api_write(access, operation, parent)?;
        if input.identifier.is_none()
            && let (Some(rules), Some(id)) = (&required, &input.approval_id)
        {
            input.identifier = rules
                .review(self)
                .rounds()?
                .snapshot(id)
                .await?
                .read_identifier;
        }
        let pending = if let Some(id) = &request_id {
            let attempt = attempt(id)?
                .with_identifier(input.identifier.as_deref())
                .with_approval(
                    required.map(Guarded::Record),
                    input.approval_id.as_deref(),
                    None,
                );
            match attempt
                .claim(key.clone(), Value::Object(input.input.clone()))
                .await?
            {
                Claim::Replay(receipt) => return receipt_response(self, context, receipt),
                Claim::New(pending) => Some(pending),
            }
        } else {
            None
        };
        let run = self.run_write(access, context, action, key, input, operation);
        let result = Change::from_request("api", request, async || {
            Pending::run(pending.as_ref(), run).await
        })
        .await;
        self.write_response(
            access,
            context,
            operation,
            pending.as_deref(),
            result,
            related,
        )
        .await
    }

    async fn write_response(
        &self,
        access: &A,
        context: &Context,
        operation: Write,
        pending: Option<&Pending>,
        result: laravel::Result<Option<M>>,
        related: bool,
    ) -> laravel::Result<Response> {
        let result = match result {
            Err(error) => {
                if let Some(message) = rejection(&error) {
                    Err(InvalidInput::new().with("", message).into())
                } else if pending.is_some_and(Pending::write_started) {
                    // Even a validation error from `using()` or `after()` can follow an external effect.
                    return Ok(unknown(error));
                } else {
                    Err(error)
                }
            }
            Ok(saved) => Ok(saved),
        };
        if let Some(pending) = pending {
            let outcome = match &result {
                Ok(_) => "success",
                Err(error) if error.status().is_client_error() => "failure",
                Err(_) => "unknown",
            };
            if outcome != "unknown"
                && !settle(pending.id(), "unknown", outcome, &Map::new(), None).await?
            {
                return Ok(unknown(laravel::Error::msg(
                    "the write receipt could not be settled",
                )));
            }
        }
        let saved = match result {
            Ok(saved) => saved,
            Err(error) => {
                let fields = (operation == Write::Delete).then(BTreeMap::new);
                return rejected(
                    failure(error, "/data/attributes", fields.as_ref(), related),
                    false,
                );
            }
        };
        let mut body = json!({"meta":{"outcome":"success"}});
        if let Some(saved) = saved {
            // A failed read after commit must never invite a second write.
            match self
                .saved_for_api(access, context, M::META.key.get(&saved).clone())
                .await
            {
                Ok(Some(data)) => body["data"] = data,
                Ok(None) => (),
                Err(error) => return Ok(unknown(error)),
            }
        }
        Ok(response(
            if operation == Write::Create { 201 } else { 200 },
            body,
        ))
    }

    async fn run_write(
        &self,
        access: &A,
        context: &Context,
        action: &Action,
        key: Option<M::Key>,
        document: Document,
        operation: Write,
    ) -> laravel::Result<Option<M>> {
        let Document {
            input,
            pivot,
            identifier,
            approval_id,
            ..
        } = document;
        let parent = action.parent(self, context, None)?;
        // The action's own `authorize()` restricts every interface, not just its page.
        let authorize_action = async |context: &Context, record: Option<M>| {
            if action.is_authorized(&context.for_record(record)).await? {
                Ok(())
            } else {
                Err(laravel::abort(403))
            }
        };
        if operation == Write::Create {
            self.authorize_create(access).await?;
            authorize_action(context, None).await?;
            return self
                .save_api_attributes(access, context, action, None, input, pivot)
                .await
                .map(Some);
        }
        let key = key.or_abort(404)?;
        // Shared reads and resource overrides don't broaden the panel's write scope.
        let check_owner = async |model: &M| {
            if let Some(owner) = TenantOwnership::<M>::for_model(context)? {
                owner.check(model, true).await?;
            }
            if let Some(parent) = &parent {
                let membership = (parent.resolve)(access, true).await?;
                membership.check(model).await?;
                return Ok::<_, laravel::Error>(context.for_action_parent(membership.owner));
            }
            Ok(context.clone())
        };
        if let Some(id) = approval_id {
            let delete = self.delete_write.as_ref().or_abort(404)?;
            let required = action
                .approval::<A, M>()?
                .or_abort(409)?
                .for_parent(parent.clone());
            let mut review = required.review(self);
            review.prepare_before_read_check = true;
            let snapshot = Snapshot::single(key.to_string(), input, identifier);
            Box::pin(run_approved(
                action,
                &review,
                self,
                access,
                key,
                &id,
                snapshot,
                async |model| {
                    let context = check_owner(model).await?;
                    DeleteAction::authorize_model(self, access, model).await?;
                    authorize_action(&context, Some(model.clone())).await?;
                    Ok((Map::new(), ()))
                },
                async |model, ()| {
                    delete
                        .process(self, access, model, parent.clone(), true)
                        .await
                },
                direct_outcome,
            ))
            .await?;
            return Ok(None);
        }

        // Only disclose staleness after the policy allows this write on the locked record.
        self.action_transaction(access, key, RecordCheck::LOCK_ONLY, None, async |record| {
            let context = &check_owner(&record).await?;
            let check_read = |model: &M| {
                if action.requires_read_identifier || identifier.is_some() {
                    self.check_read_identifier(access, model, identifier.as_deref())?;
                }
                Ok(())
            };
            if operation == Write::Delete {
                let delete = self.delete_write.as_ref().or_abort(404)?;
                self.actions.require(&delete.definition())?;
                DeleteAction::authorize_model(self, access, &record).await?;
                authorize_action(context, Some(record.clone())).await?;
                delete
                    .execute_locked(self, access, record, parent.clone(), true, check_read)
                    .await?;
                return Ok(None);
            }

            if !self.can_view(access, &record).await? {
                return Err(laravel::abort(404));
            }
            self.authorize_edit(access, &record).await?;
            authorize_action(context, Some(record.clone())).await?;
            check_read(&record)?;
            self.save_api_attributes(access, context, action, Some(record), input, pivot.clone())
                .await
                .map(Some)
        })
        .await
    }
}

fn rejection(error: &laravel::Error) -> Option<String> {
    if error.is::<ActionFailed>() {
        return Some(error.to_string());
    }
    let stop = error
        .downcast_ref::<ActionStop>()
        .filter(|stop| !stop.is_terminal())?;
    let message = stop.feedback().1;
    Some(if message.is_empty() {
        ActionFailed.to_string()
    } else {
        message.into_owned()
    })
}
