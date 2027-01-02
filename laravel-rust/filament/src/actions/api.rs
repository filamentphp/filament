mod writes;

use std::collections::{BTreeMap, BTreeSet};
use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::http::{IntoResponse, Json, Response, header};
use laravel::model::Model;
use laravel::str::Uuid;
use laravel::validation::InvalidInput;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

use super::PivotAttributes;
use super::approval::{
    ApprovalConflict, Guarded, Snapshot, conflict, direct_outcome, ensure_approved,
    request_approval_first, run_approved,
};
use super::handle::UiHandler;
use super::receipts::{Attempt, Claim, Pending, Target, settle, valid_id};
use super::{Action, ActionHandle, ActionReceipt, ActionReceipts};
use crate::context::ActionStop;
use crate::forms::{BoxFuture, CallbackFuture, Form};
use crate::models::TenantOwnership;
use crate::resources::{MEDIA_TYPE, RecordCheck, Resource, ResourceRecord, Write};
use crate::schemas::Inner;
use crate::tables::ResolveAccess;
use crate::tree::lock;
use crate::{Context, inspection};

/// The action requires a fresh read of the record.
#[derive(Debug)]
pub struct StaleRecord;

impl fmt::Display for StaleRecord {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.write_str(&crate::localization::get(
            "filament-actions::action.errors.stale_record",
        ))
    }
}

impl std::error::Error for StaleRecord {}

type Input<I> = Arc<dyn Fn(Context, Map<String, Value>) -> CallbackFuture<I> + Send + Sync>;
type Projection<R> = Arc<dyn Fn(&Context, &R) -> laravel::Result<Value> + Send + Sync>;
pub(crate) type Endpoint<M, A> = Box<
    dyn for<'a> Fn(
            &'a Resource<M, A>,
            &'a Context,
            ResolveAccess<A>,
            &'a Action,
        ) -> BoxFuture<'a, Response>
        + Send
        + Sync,
>;

/// The input and result of a shared record action over HTTP.
#[derive(Clone)]
pub struct ActionApi<I, R> {
    fields: Option<BTreeMap<String, String>>,
    input: Option<Input<I>>,
    pub(super) pivot_attributes: PivotAttributes,
    result: Option<Projection<R>>,
    input_schema: Option<Value>,
    result_schema: Option<Value>,
}

impl<I, R> ActionApi<I, R> {
    /// Infers input from the action schema and keeps the result private.
    #[must_use]
    pub fn new() -> Self {
        Self {
            fields: None,
            input: None,
            pivot_attributes: PivotAttributes::default(),
            result: None,
            input_schema: None,
            result_schema: None,
        }
    }

    /// Maps each public name to a field in the action schema.
    ///
    /// # Panics
    /// Panics for duplicate or blank public names.
    #[must_use]
    pub fn input(
        mut self,
        names: impl IntoIterator<Item = (impl Into<String>, impl Into<String>)>,
    ) -> Self {
        let mut fields = BTreeMap::new();
        for (name, field) in names {
            let name = name.into();
            assert!(
                !name.trim().is_empty() && fields.insert(name, field.into()).is_none(),
                "expected unique nonblank input names"
            );
        }
        self.fields = Some(fields);
        self.input = None;
        self
    }

    /// Validates public input and returns the handler's input without using the schema.
    #[must_use]
    pub fn input_using<Fut>(
        mut self,
        input: impl Fn(Context, Map<String, Value>) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<I>> + Send + 'static,
    {
        self.fields = None;
        self.input = Some(Arc::new(move |context, values| {
            Box::pin(input(context, values))
        }));
        self
    }

    /// Infers input from the action schema again, keeping the result projection.
    #[must_use]
    pub fn without_input(mut self) -> Self {
        self.fields = None;
        self.input = None;
        self
    }

    /// Projects the native handler result and optionally reports feedback on the context.
    #[must_use]
    pub fn result_using(
        mut self,
        result: impl Fn(&Context, &R) -> laravel::Result<Value> + Send + Sync + 'static,
    ) -> Self {
        self.result = Some(Arc::new(result));
        self
    }

    /// Keeps the native result private without changing input validation.
    #[must_use]
    pub fn without_result_using(mut self) -> Self {
        self.result = None;
        self
    }

    /// Describes `meta.input` in `OpenAPI` instead of inferring it, such as for input that
    /// [`input_using()`](Self::input_using) validates. It never validates or maps input.
    ///
    /// # Panics
    /// Panics if the JSON Schema isn't an object.
    #[must_use]
    pub fn input_schema(mut self, schema: Value) -> Self {
        assert!(schema.is_object(), "invalid input schema");
        self.input_schema = Some(schema);
        self
    }

    /// Restores the described input inferred from the action schema.
    #[must_use]
    pub fn without_input_schema(mut self) -> Self {
        self.input_schema = None;
        self
    }

    /// Describes what [`result_using()`](Self::result_using) returns in `OpenAPI`, for an action
    /// that isn't retryable. It never validates the result.
    ///
    /// # Panics
    /// Panics if the JSON Schema isn't an object or a boolean. [`api()`](ActionHandle::api)
    /// panics if the action is retryable or has no `result_using()`.
    #[must_use]
    pub fn result_schema(mut self, schema: Value) -> Self {
        assert!(
            schema.is_object() || schema.is_boolean(),
            "invalid result schema"
        );
        self.result_schema = Some(schema);
        self
    }

    /// Restores the default description of the result.
    #[must_use]
    pub fn without_result_schema(mut self) -> Self {
        self.result_schema = None;
        self
    }

    fn description(&self) -> Description {
        Description {
            fields: self.fields.clone(),
            input_schema: self.input_schema.clone(),
            result_schema: self.result_schema.clone(),
            has_result_using: self.result.is_some(),
        }
    }

    fn prepare(&mut self, action: &Action) -> Option<Form> {
        assert!(
            self.result_schema.is_none() || (self.result.is_some() && !action.retryable),
            "use `result_schema()` to describe `result_using()` on an action that isn't retryable"
        );
        if self.input.is_some() {
            return None;
        }
        let mut names = BTreeSet::new();
        let form = action.schema.as_ref().map(|schema| {
            let schema = schema
                .value()
                .expect("use input_using() for a dynamic schema");
            for component in schema.components.iter() {
                let Inner::Field(field) = &*component.0 else {
                    panic!("use input_using() unless the schema is a flat list of fields")
                };
                assert!(
                    field.base().kind != "hidden"
                        && !field.name().contains('.')
                        && field.upload_policy().is_none()
                        && field.item_schema().is_none()
                        && names.insert(field.name().to_owned()),
                    "use input_using() unless the schema contains distinct editable fields"
                );
                component.validate().expect("invalid action field");
            }
            Form::new("input")
                .schema(schema.clone())
                .submit_directly(true)
        });
        let fields = self.fields.get_or_insert_with(|| {
            names
                .iter()
                .map(|name| (name.clone(), name.clone()))
                .collect()
        });
        assert!(
            fields.len() == names.len() && fields.values().all(|field| names.remove(field)),
            "map each action field exactly once"
        );
        form
    }

    async fn validate(
        &self,
        context: Context,
        form: Option<&Form>,
        input: Map<String, Value>,
    ) -> laravel::Result<I>
    where
        I: DeserializeOwned,
    {
        if let Some(validate) = &self.input {
            return validate(context, input).await;
        }
        let fields = self.fields.as_ref().expect("prepared input");
        let mut mapped = Map::new();
        for (name, value) in input {
            let Some(field) = fields.get(&name) else {
                return Err(InvalidInput::new()
                    .with(
                        "",
                        crate::localization::get(
                            "filament-actions::action.validation.unexpected_input",
                        ),
                    )
                    .into());
            };
            mapped.insert(field.clone(), value);
        }
        // Reject forbidden pivot input before the form drops hidden fields.
        if !self.pivot_attributes.is_empty() {
            self.pivot_attributes
                .writable(&context, &mapped, "")
                .await?;
        }
        let data = match form {
            Some(form) => form.action_input(&context, &mapped).await?.0,
            None => Value::Object(mapped),
        };
        serde_json::from_value(data).map_err(|_| {
            InvalidInput::new()
                .with(
                    "",
                    crate::localization::get("filament-actions::action.validation.invalid_input"),
                )
                .into()
        })
    }

    fn respond(&self, result: laravel::Result<Value>) -> laravel::Result<Response> {
        match result {
            Ok(meta) => Ok(response(200, json!({"meta":meta}))),
            Err(error) => failure(error, "/meta/input", self.fields.as_ref(), false),
        }
    }

    fn project(
        &self,
        context: &Context,
        result: &R,
        mut feedback: Option<ActionStop>,
    ) -> laravel::Result<Value> {
        let mut meta = json!({"outcome":"success"});
        if let Some(project) = &self.result {
            let mut context = context.clone();
            let state = Arc::default();
            context.action = Some(Arc::clone(&state));
            lock(&state).feedback = feedback;
            let value = project(&context, result)?;
            if !value.is_null() {
                meta["result"] = value;
            }
            feedback = lock(&state).feedback.take();
        }
        if let Some(feedback) = feedback {
            feedback.write_to(&mut meta);
        }
        Ok(meta)
    }

    async fn settle_result(
        &self,
        meta: Value,
        action: &Action,
        id: &str,
        result: R,
    ) -> laravel::Result<()>
    where
        R: 'static,
    {
        // The API mapper can report feedback, but only the receipt projection may publish data.
        let outcome = meta["outcome"].as_str().expect("action outcome");
        if outcome != "unknown" {
            let data = action
                .projection::<R>()
                .map_or_else(Map::new, |project| project(&result));
            settle(id, "unknown", outcome, &data, None).await?;
        }
        Ok(())
    }
}

fn failure(
    error: laravel::Error,
    prefix: &str,
    fields: Option<&BTreeMap<String, String>>,
    related: bool,
) -> laravel::Result<Response> {
    if error.is::<StaleRecord>() {
        return Ok(response(
            409,
            json!({
                "meta": {"outcome": "rejected"},
                "errors": [{"status": "409", "code": "stale", "detail": StaleRecord.to_string()}]
            }),
        ));
    }
    if let Some(invalid) = error.downcast_ref::<InvalidInput>() {
        let mut errors = Vec::new();
        for (field, messages) in invalid.errors() {
            let name = match fields {
                Some(fields) => fields
                    .iter()
                    .find(|(_, target)| *target == field)
                    .map(|(name, _)| name),
                None => (!field.is_empty()).then_some(field),
            };
            for message in messages {
                let mut error = json!({"status":"422", "detail":message});
                if let Some(name) = name {
                    let escape = |name: &str| name.replace('~', "~0").replace('/', "~1");
                    // A related write sends values for the link to the parent in `data.meta.pivot`.
                    let pointer = match name.strip_prefix("pivot.").filter(|_| related) {
                        Some(name) => format!("/data/meta/pivot/{}", escape(name)),
                        None => format!("{prefix}/{}", escape(name)),
                    };
                    error["source"] = json!({"pointer":pointer});
                }
                errors.push(error);
            }
        }
        return Ok(response(
            422,
            json!({"meta":{"outcome":"rejected"},"errors":errors}),
        ));
    }
    if error.status().is_client_error() {
        return Err(error);
    }
    Ok(unknown(error))
}

/// What the `OpenAPI` document says about an exposed action, independent of its input and
/// result types. It never validates, maps or authorizes anything.
pub(crate) struct Description {
    fields: Option<BTreeMap<String, String>>,
    input_schema: Option<Value>,
    pub(crate) result_schema: Option<Value>,
    pub(crate) has_result_using: bool,
}

impl Description {
    /// The `input` fact of an exposed action: its described input, unless a callback validates
    /// it or its fields can't be described.
    pub(crate) fn input_fact(&self, action: &Action) -> Value {
        if self.fields.is_none() && self.input_schema.is_none() {
            return inspection::unknown("input_using() validates the input.");
        }
        let input = self.input(action);
        if input == json!({"type": "object"}) {
            return inspection::unknown(
                "Filament can't describe the fields of this action's form.",
            );
        }
        inspection::fixed(input)
    }

    /// Describes `meta.input` as `input_schema()` sets it, an object for `input_using()`, or the
    /// fields under their public names.
    pub(crate) fn input(&self, action: &Action) -> Value {
        if let Some(schema) = &self.input_schema {
            return schema.clone();
        }
        let (Some(fields), Some((inferred, required))) = (&self.fields, action.input_json_schema())
        else {
            return json!({"type": "object"});
        };

        let public = |field: String| {
            fields
                .iter()
                .find(|(_, target)| **target == field)
                .map_or(field, |(name, _)| name.clone())
        };
        let properties: Map<_, _> = inferred
            .into_iter()
            .map(|(field, schema)| (public(field), schema))
            .collect();
        let required: Vec<_> = required.into_iter().map(public).collect();
        let mut schema = json!({"type": "object", "properties": properties});
        if !required.is_empty() {
            schema["required"] = json!(required);
        }
        schema["additionalProperties"] = json!(false);
        schema
    }
}

pub(crate) struct Exposed<M: ResourceRecord, A> {
    pub(crate) endpoint: Endpoint<M, A>,
    pub(crate) description: Description,
}

impl<M: Model + Serialize, A: Send + Sync + 'static> Exposed<M, A> {
    pub(super) fn relationship(
        action: &Action,
        mut api: ActionApi<Map<String, Value>, bool>,
        process: impl Fn(
            Context,
            Map<String, Value>,
            Option<TenantOwnership<M>>,
        ) -> CallbackFuture<Option<ActionStop>>
        + Send
        + Sync
        + 'static,
    ) -> Self {
        let form = api.prepare(action);
        let description = api.description();
        let api = Arc::new(api);
        let process = Arc::new(process);
        let endpoint: Endpoint<M, A> = Box::new(move |resource, context, resolve, action| {
            let (api, form, process) = (Arc::clone(&api), form.clone(), Arc::clone(&process));
            Box::pin(async move {
                let user = resolve(context).await?;
                let key = context.request().route_as("key")?;
                let request = document(context, false, false, None)?;
                resource.authorize_view_any(&user).await?;
                let result = resource
                    .with_action_record(
                        &user,
                        key,
                        action,
                        request.identifier.as_deref(),
                        async |parent| {
                            resource.authorize_view(&user, &parent).await?;
                            resource.authorize_edit(&user, &parent).await?;
                            let bound = context.for_record(Some(parent));
                            if !action.is_authorized(&bound).await? {
                                return Err(laravel::abort(403));
                            }
                            let input = api
                                .validate(bound.clone(), form.as_ref(), request.input)
                                .await?;
                            let feedback =
                                process(bound.clone(), input, resource.tenant_ownership()?).await?;
                            Ok((bound, feedback))
                        },
                    )
                    .await;
                let (bound, feedback) = match result {
                    Ok(result) => result,
                    Err(error) => return api.respond(Err(error)),
                };
                match api.project(&bound, &feedback.is_none(), feedback) {
                    Ok(meta) => api.respond(Ok(meta)),
                    Err(error) => Ok(unknown(error)),
                }
            })
        });
        Self {
            endpoint,
            description,
        }
    }
}

impl<I, R> Default for ActionApi<I, R> {
    fn default() -> Self {
        Self::new()
    }
}

impl<I, R> fmt::Debug for ActionApi<I, R> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ActionApi")
            .field("fields", &self.fields)
            .finish_non_exhaustive()
    }
}

pub trait Configuration<I, R> {
    fn configure(self) -> Option<ActionApi<I, R>>;
}

impl<I, R> Configuration<I, R> for bool {
    fn configure(self) -> Option<ActionApi<I, R>> {
        self.then(ActionApi::new)
    }
}

impl<I, R> Configuration<I, R> for ActionApi<I, R> {
    fn configure(self) -> Option<Self> {
        Some(self)
    }
}

impl<I, R, F: FnOnce(ActionApi<I, R>) -> ActionApi<I, R>> Configuration<I, R> for F {
    fn configure(self) -> Option<ActionApi<I, R>> {
        Some(self(ActionApi::new()))
    }
}

impl<F, A: Send + Sync + 'static, M: Model + Serialize, Args, R: Send + 'static>
    ActionHandle<F, ((A, M), Args, R)>
{
    /// Publishes the handler on a resource with its API enabled. `false` removes all settings.
    ///
    /// # Panics
    /// Panics if inferred input isn't a complete mapping of a flat, editable schema, or if
    /// `result_schema()` doesn't describe `result_using()` on an action that isn't retryable.
    #[must_use]
    #[expect(
        clippy::too_many_lines,
        reason = "the endpoint keeps its receipt, approval and record phases in order"
    )]
    pub fn api<I: DeserializeOwned + Send + 'static>(
        mut self,
        configuration: impl Configuration<I, R>,
    ) -> Self
    where
        F: for<'a> UiHandler<'a, A, (M,), Args, I, R> + Send + Sync + 'static,
    {
        let action = Arc::make_mut(&mut self.action);
        action.api = configuration.configure().map(|mut api| {
            let form = api.prepare(action);
            let description = api.description();
            let api = Arc::new(api);
            let handler = Arc::clone(&self.handler);
            let endpoint: Endpoint<M, A> = Box::new(move |resource, context, resolve, action| {
                let (handler, form, api) = (Arc::clone(&handler), form.clone(), Arc::clone(&api));
                Box::pin(async move {
                    let request = context.request();
                    let access = resolve(context).await?;
                    let respond = |receipt| receipt_response(resource, context, receipt);
                    let required = action.approval::<A, M>()?;
                    if let Some(id) = request.route("requestId") {
                        if !valid_id(id) || request.uri().query().is_some() {
                            return Err(laravel::abort(400));
                        }
                        let attempt = api_attempt(resource, &access, action, id)?.with_approval(
                            required.map(Guarded::Record),
                            None,
                            None,
                        );
                        return respond(attempt.read(None).await?);
                    }
                    let key: M::Key = request.route_as("key")?;
                    let document = document(context, action.retryable, required.is_some(), None)?;
                    let mut started = false;
                    rejected(
                        async {
                            let Document {
                                input,
                                mut identifier,
                                request_id,
                                approval_id,
                                ..
                            } = document;
                            let approved = match (&required, &approval_id) {
                                (Some(_), None)
                                    if !action
                                        .approval
                                        .as_ref()
                                        .is_some_and(|config| config.direct) =>
                                {
                                    return Err(request_approval_first());
                                }
                                (Some(rules), Some(id)) => {
                                    let snapshot =
                                        rules.review(resource).rounds()?.snapshot(id).await?;
                                    identifier = identifier.or(snapshot.read_identifier);
                                    Some((Arc::clone(rules), snapshot.input))
                                }
                                _ => None,
                            };
                            let mut mapped_input = None;
                            let pending = if let Some(request_id) = &request_id {
                                let attempt = api_attempt(resource, &access, action, request_id)?
                                    .with_identifier(identifier.as_deref())
                                    .with_approval(
                                        required.clone().map(Guarded::Record),
                                        approval_id.as_deref(),
                                        approved.as_ref().map(|(_, input)| input.clone()),
                                    );
                                let map = async |record: Option<M>| {
                                    let Some(rules) = &required else {
                                        return Ok(None);
                                    };
                                    if !(rules.has_input_condition()
                                        || rules.reviewer_applies()
                                            && approved.is_none()
                                            && record.is_some())
                                    {
                                        return Ok(None);
                                    }
                                    let record = record.or_abort(404)?;
                                    let bound = context.for_record(Some(record.clone()));
                                    let mapped =
                                        api.validate(bound, form.as_ref(), input.clone()).await?;
                                    let data = rules.input(&mapped)?;
                                    if let Some((_, expected)) = &approved {
                                        if *expected != data {
                                            return Err(conflict(
                                                "filament-actions::approval.errors.changed",
                                            ));
                                        }
                                    } else {
                                        action.check_review_fields(Some(&data))?;
                                        if rules.requires_review(
                                            &access,
                                            Some(&record),
                                            Some(&key.to_string()),
                                            &data,
                                        ) {
                                            return Err(request_approval_first());
                                        }
                                    }
                                    if rules.has_input_condition() {
                                        mapped_input = Some(data);
                                    }
                                    Ok(mapped_input.clone())
                                };
                                let claim = attempt.claim_with_mapping(
                                    Some(key.clone()),
                                    Value::Object(input.clone()),
                                    map,
                                );
                                match claim.await {
                                    Err(error) if error.is::<InvalidInput>() => {
                                        return api.respond(Err(error));
                                    }
                                    Err(error) => return Err(error),
                                    Ok(Claim::Replay(receipt)) => return respond(receipt),
                                    Ok(Claim::New(pending)) => Some(pending),
                                }
                            } else if action.result_guard.is_some() {
                                let scope = (action.guard::<A, M>()?.deferred_scope)(&access);
                                Some(Pending::checking_freshness(
                                    &resource.slug,
                                    action.name(),
                                    &serde_json::to_value(&key)?,
                                    approval_id.as_deref(),
                                    scope,
                                ))
                            } else {
                                None
                            };
                            let mut run = async |model: M, input: I| {
                                ensure_approved(action)?;
                                started = true;
                                let run = handler.invoke(&access, (model,), input);
                                Pending::run(pending.as_ref(), run).await
                            };
                            let result = if let (Some((rules, approved)), Some(id)) =
                                (approved, &approval_id)
                            {
                                // Map and validate under the lock, then compare with the approved input.
                                let review = rules.review(resource);
                                let target = key.to_string();
                                let snapshot =
                                    Snapshot::single(target, approved, identifier.clone());
                                Box::pin(run_approved(
                                    action,
                                    &review,
                                    resource,
                                    &access,
                                    key,
                                    id,
                                    snapshot,
                                    async |model| {
                                        let bound = context.for_record(Some(model.clone()));
                                        let input =
                                            api.validate(bound, form.as_ref(), input).await?;
                                        Ok((rules.input(&input)?, input))
                                    },
                                    run,
                                    // The API mapper determines the final outcome after commit.
                                    |result| {
                                        if direct_outcome(result) == "accepted" {
                                            "accepted"
                                        } else {
                                            "unknown"
                                        }
                                    },
                                ))
                                .await
                            } else {
                                resource
                                    .action_transaction(
                                        &access,
                                        key,
                                        RecordCheck {
                                            required: action.requires_read_identifier,
                                            identifier: identifier.as_deref(),
                                            lock: action.requires_record_lock
                                                || required.as_ref().is_some_and(|rules| {
                                                    rules.has_input_condition()
                                                }),
                                        },
                                        None,
                                        async |model| {
                                            let bound = context.for_record(Some(model.clone()));
                                            let input =
                                                api.validate(bound, form.as_ref(), input).await?;
                                            if let Some(rules) = &required {
                                                let data = rules.input(&input)?;
                                                // A fresh write must use exactly the data that claimed its receipt.
                                                if rules.has_input_condition()
                                                    && mapped_input
                                                        .as_ref()
                                                        .is_some_and(|expected| *expected != data)
                                                {
                                                    return Err(conflict(
                                                        "filament-actions::approval.errors.changed",
                                                    ));
                                                }
                                                rules
                                                    .direct_record(
                                                        action,
                                                        resource,
                                                        &access,
                                                        &model,
                                                        Some(&data),
                                                    )
                                                    .await?;
                                                return super::approval::approved(
                                                    action,
                                                    run(model, input),
                                                )
                                                .await;
                                            }
                                            run(model, input).await
                                        },
                                    )
                                    .await
                            };
                            if let Some(pending) =
                                pending.as_ref().filter(|pending| pending.accepted())
                            {
                                if let Err(error) = result {
                                    ActionReceipts::unknown(pending.id()).await?;
                                    return Ok(unknown(error));
                                }
                            } else {
                                let result = match result {
                                    Err(error) if action.retryable && started => {
                                        return Ok(unknown(error));
                                    }
                                    Err(error) => {
                                        if let Some(pending) =
                                            pending.as_ref().filter(|_| action.retryable)
                                        {
                                            settle(
                                                pending.id(),
                                                "unknown",
                                                "failure",
                                                &Map::new(),
                                                None,
                                            )
                                            .await?;
                                        }
                                        return api.respond(Err(error));
                                    }
                                    Ok(result) => result,
                                };
                                // A mapper error after the write leaves the outcome unknown.
                                let meta = match api.project(context, &result, None) {
                                    Ok(meta) => meta,
                                    Err(error) => return Ok(unknown(error)),
                                };
                                let outcome = meta["outcome"].as_str().expect("action outcome");
                                if let (Some(rules), Some(id)) = (&required, &approval_id) {
                                    rules
                                        .review(resource)
                                        .rounds()?
                                        .finish(id, Some(outcome))
                                        .await?;
                                }
                                if !action.retryable {
                                    return api.respond(Ok(meta));
                                }
                                let id = pending.as_ref().or_abort(500)?.id();
                                if let Err(error) =
                                    api.settle_result(meta, action, id, result).await
                                {
                                    return Ok(unknown(error));
                                }
                            }
                            let pending = pending.or_abort(500)?;
                            let attempt =
                                api_attempt(resource, &access, action, pending.request_id())?;
                            respond(attempt.read(None).await?)
                        }
                        .await,
                        started,
                    )
                })
            });
            Arc::new(Exposed {
                endpoint,
                description,
            }) as crate::subject::Instance
        });
        self
    }
}

fn api_attempt<'a, A: Sync + 'static, M: Model + Serialize>(
    resource: &'a Resource<M, A>,
    access: &'a A,
    action: &'a Action,
    request_id: &'a str,
) -> laravel::Result<Attempt<'a, A, M>> {
    let mut attempt = Attempt::new(
        resource,
        access,
        Target::Record(action.guard()?),
        action.name(),
        request_id,
    )?;
    attempt.api = true;
    Ok(attempt)
}

pub(crate) struct Document {
    input: Map<String, Value>,
    /// Values for the link to the parent of a related write.
    pivot: Option<Map<String, Value>>,
    identifier: Option<String>,
    request_id: Option<String>,
    approval_id: Option<String>,
}

fn document(
    context: &Context,
    retryable: bool,
    approval: bool,
    write: Option<(Write, &str)>,
) -> laravel::Result<Document> {
    let request = context.request();
    let kind = request
        .headers()
        .get(header::CONTENT_TYPE)
        .and_then(|header| header.to_str().ok())
        .and_then(|kind| kind.split(';').next())
        .unwrap_or_default();
    let bytes = request.content().map_or_default(AsRef::as_ref);
    let mut body: Map<String, Value> =
        if matches!(write, Some((Write::Delete, _))) && bytes.is_empty() {
            Map::new()
        } else {
            if !kind.trim().eq_ignore_ascii_case(MEDIA_TYPE) {
                return Err(laravel::abort(415));
            }
            serde_json::from_slice(bytes).map_err(|_| laravel::abort(400))?
        };
    let mut meta = match body.remove("meta") {
        Some(Value::Object(meta)) => meta,
        None if write.is_some() => Map::new(),
        _ => return Err(laravel::abort(400)),
    };
    let mut pivot = None;
    let input = match write {
        None => match meta.remove("input") {
            Some(Value::Object(input)) => input,
            _ => return Err(laravel::abort(400)),
        },
        Some((Write::Delete, _)) => Map::new(),
        Some((operation, slug)) => {
            let Some(Value::Object(mut data)) = body.remove("data") else {
                return Err(laravel::abort(400));
            };
            let (Some(Value::String(kind)), Some(Value::Object(input))) =
                (data.remove("type"), data.remove("attributes"))
            else {
                return Err(laravel::abort(400));
            };
            if kind != slug {
                return Err(laravel::abort(409));
            }
            if operation == Write::Update {
                let Some(Value::String(id)) = data.remove("id") else {
                    return Err(laravel::abort(400));
                };
                if id != request.route("key").or_abort(404)? {
                    return Err(laravel::abort(409));
                }
            }
            // A related write may send values for the link to the parent in `data.meta.pivot`.
            if let Some(record) = data.remove("meta") {
                let Value::Object(mut record) = record else {
                    return Err(laravel::abort(400));
                };
                let (Some(values), true) = (record.remove("pivot"), record.is_empty()) else {
                    return Err(laravel::abort(400));
                };
                pivot = Some(link_values(values)?);
            }
            if !data.is_empty() || !valid_input_names(&input) {
                return Err(laravel::abort(400));
            }
            input
        }
    };
    if !body.is_empty() || request.uri().query().is_some() {
        return Err(laravel::abort(400));
    }
    let mut document = document_from(
        input,
        meta,
        retryable,
        approval,
        write.map(|(operation, _)| operation),
    )?;
    document.pivot = pivot;
    Ok(document)
}

/// The document of an agent tool's resource write, checked as the API checks a request body.
#[cfg(feature = "agents")]
pub(crate) fn tool_document(
    input: Map<String, Value>,
    mut meta: Map<String, Value>,
    retryable: bool,
    approval: bool,
    operation: Write,
) -> laravel::Result<Document> {
    // A related write's tool takes values for the link to the parent in `meta.pivot`.
    let pivot = meta.remove("pivot").map(link_values).transpose()?;
    if !valid_input_names(&input) {
        return Err(laravel::abort(400));
    }
    let mut document = document_from(input, meta, retryable, approval, Some(operation))?;
    document.pivot = pivot;
    Ok(document)
}

/// The values a related write sends for the link to the parent, which must be an object.
fn link_values(values: Value) -> laravel::Result<Map<String, Value>> {
    match values {
        Value::Object(values) if valid_input_names(&values) => Ok(values),
        _ => Err(laravel::abort(400)),
    }
}

fn valid_input_names(input: &Map<String, Value>) -> bool {
    !input
        .keys()
        .any(|name| name.trim().is_empty() || name.trim().parse::<f64>().is_ok())
}

fn document_from(
    input: Map<String, Value>,
    mut meta: Map<String, Value>,
    retryable: bool,
    approval: bool,
    write: Option<Write>,
) -> laravel::Result<Document> {
    let identifier = match meta.remove("readIdentifier") {
        Some(Value::String(value)) if write != Some(Write::Create) => Some(value),
        None => None,
        _ => return Err(laravel::abort(400)),
    };
    let request_id = match (retryable, meta.remove("requestId")) {
        (true, Some(Value::String(id))) if valid_id(&id) => Some(id),
        (false, None) => None,
        _ => return Err(laravel::abort(400)),
    };
    let approval_id = match meta.remove("approvalId") {
        Some(Value::String(id)) if approval && id.parse::<Uuid>().is_ok() => Some(id),
        None => None,
        _ => return Err(laravel::abort(400)),
    };
    if !meta.is_empty() {
        return Err(laravel::abort(400));
    }
    Ok(Document {
        input,
        pivot: None,
        identifier,
        request_id,
        approval_id,
    })
}

#[derive(Clone)]
pub(crate) struct ActionResponse;

fn receipt_response<M: Model + Serialize, A: Send + Sync + 'static>(
    resource: &Resource<M, A>,
    context: &Context,
    mut receipt: ActionReceipt,
) -> laravel::Result<Response> {
    if receipt.outcome == "accepted" && context.request().route("requestId").is_none() {
        return Ok(response(
            202,
            json!({"meta":{"outcome":"accepted", "requestId":receipt.id}}),
        ));
    }
    resource.filter_api_result(&mut receipt.data)?;
    let mut meta = json!({"outcome":receipt.outcome});
    if !receipt.data.is_empty() {
        meta["result"] = Value::Object(receipt.data);
    }
    Ok(response(200, json!({"meta":meta})))
}

fn response(status: u16, body: Value) -> Response {
    let mut response = Json(body)
        .into_response()
        .with_status(status)
        .with_header(header::CACHE_CONTROL, "private, no-store");
    response.extensions_mut().insert(ActionResponse);
    response
}

fn rejected(result: laravel::Result<Response>, started: bool) -> laravel::Result<Response> {
    match result {
        Err(ref error)
            if !started && let Some(conflict) = error.downcast_ref::<ApprovalConflict>() =>
        {
            Ok(response(
                409,
                json!({"meta":{"outcome":"rejected"},"errors":[{"status":"409","detail":conflict.to_string()}]}),
            ))
        }
        result => result,
    }
}

fn unknown(error: laravel::Error) -> Response {
    laravel::report(error);
    response(
        500,
        json!({"meta":{"outcome":"unknown"},"errors":[{"status":"500","title":crate::localization::get("filament-actions::action.errors.unknown")}]}),
    )
}
