mod hooks;
mod local_items;
mod values;

use std::collections::{BTreeMap, HashMap, HashSet};
use std::fmt;
use std::future::Future;
use std::iter;
use std::mem;
use std::sync::Arc;

use laravel::validation::{InvalidInput, Rule, Rules, ValidationError};
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Map, Value, json};

use super::{
    CallbackFuture, Field, FormState, Limit, ResolvedField, get_path, item_keys, join, relative,
    set_path,
};
use crate::infolists::EntryScope;
use crate::panel::MethodRequest;
#[cfg(feature = "database")]
use crate::persistence::ModelPersistence;
use crate::persistence::PersistentForm;
use crate::props::Prop;
use crate::schemas::{Breakpoint, Component, Gap, Inner, Method, Node, Responsive, Span};
use crate::tree::{self, Mode, Tree};
use crate::{Context, Schema, Subject};
use hooks::{Changed, last_changes};
use values::{Input, inside};

pub(crate) use values::{RESOLVE_LIMIT, keyed_items};

type FillUsingFn = Arc<dyn Fn(Context) -> CallbackFuture<Value> + Send + Sync>;
type SubmitUsingFn = Arc<dyn Fn(Context, Map<String, Value>) -> CallbackFuture<()> + Send + Sync>;

/// The most items a form's fields with items hold together from a request, unless
/// [`Form::item_limit`] sets another.
pub const DEFAULT_FORM_ITEM_LIMIT: usize = 500;

/// The most fields with hooks, their own or those of the components around them, that one
/// request may say the user changed. A request with more fails with a `422` before any hook runs.
pub const MAX_HOOKED_CHANGES: usize = 100;

/// The name of a form's method that sends the server the user's changes: it runs the hooks of
/// the fields changed since the last request, and renders the form again.
const AFTER_STATE_UPDATED: &str = "afterStateUpdated";

/// The name of a form's method that sends the user's changes and submits it.
const SUBMIT: &str = "submit";

/// A form in a page's schema. Its `submit` method, which the browser calls when the user saves,
/// runs the hooks of the changes not yet sent, validates the fields' values and passes them to
/// [`Form::submit_using`].
#[derive(Clone)]
pub struct Form {
    pub(crate) key: String,
    pub(crate) schema: Schema,
    columns: Option<Responsive<usize>>,
    gap: Option<Gap>,
    column_span: Responsive<Span>,
    submit_action_label: Prop<String>,
    pub(crate) item_limit: Limit,
    fill_using: Option<FillUsingFn>,
    submit_using: Option<SubmitUsingFn>,
    subject: Option<Subject>,
    persistence: Option<PersistentForm>,
}

impl Form {
    /// Creates a form. `key` addresses it and, after it, the components inside it, such as
    /// `settings.city`. Its fields' state starts again from the form, which holds it.
    #[must_use]
    pub fn new(key: impl Into<String>) -> Self {
        Self {
            key: key.into(),
            schema: Schema::default(),
            columns: None,
            gap: None,
            column_span: Responsive::default(),
            submit_action_label: Prop::fixed("Save".to_owned()),
            item_limit: Limit::from(DEFAULT_FORM_ITEM_LIMIT),
            fill_using: None,
            submit_using: None,
            subject: None,
            persistence: None,
        }
    }

    /// Binds a trusted subject without filling or persisting values.
    /// Every form starts a fresh boundary, even inside a bound component.
    #[must_use]
    pub fn subject(mut self, subject: impl Into<Subject>) -> Self {
        self.subject = Some(subject.into());
        self
    }

    /// Loads and saves the mapped root and related records in one transaction.
    /// This form remains independent of sibling forms. Use this instead of
    /// `subject()`, `fill_using()` and `submit_using()`, which remain data-only/manual APIs.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn persistence<M: laravel::model::Model>(
        mut self,
        persistence: ModelPersistence<M>,
    ) -> Self {
        self.persistence = Some(persistence.into_form());
        self
    }

    async fn bound(&self, context: &Context, key: &str) -> laravel::Result<Context> {
        let context = context
            .with_subject(None)
            .with_entry_scope(&EntryScope::default());

        if let Some(persistence) = &self.persistence {
            if self.subject.is_some() || self.fill_using.is_some() || self.submit_using.is_some() {
                return Err(laravel::Error::msg(
                    "persistence cannot be combined with a form's subject, fill or submit handler",
                ));
            }

            (persistence.check)()?;
            let mut bound = persistence.subject.context(&context, key).await?;
            bound.persistent = true;
            return Ok(bound);
        }

        match &self.subject {
            Some(subject) => subject.context(&context, key).await,
            None => Ok(context),
        }
    }

    /// Sets the fields and other components inside the form. Components of different types need
    /// `.into()`.
    #[must_use]
    pub fn schema(mut self, schema: impl Into<Schema>) -> Self {
        self.schema = schema.into();
        self
    }

    /// Overrides the form schema's column counts, even when [`Self::schema`] is called later.
    /// Accepts the same values as [`Schema::columns`].
    ///
    /// # Panics
    ///
    /// Panics for a zero count or an empty array.
    #[must_use]
    pub fn columns(mut self, columns: impl Into<Responsive<usize>>) -> Self {
        self.columns = Some(columns.into());
        self
    }

    /// Overrides the spacing between the form schema's immediate children.
    #[must_use]
    pub fn gap(mut self, gap: Gap) -> Self {
        self.gap = Some(gap);
        self
    }

    /// Replaces the form's span in its parent schema with a number for [`Breakpoint::Lg`]
    /// or an array of `(Breakpoint, Span)` pairs.
    ///
    /// # Panics
    ///
    /// Panics for a zero count or an empty array.
    #[must_use]
    pub fn column_span(mut self, span: impl Into<Responsive<Span>>) -> Self {
        self.column_span = span.into();
        self
    }

    /// Spans the whole row at every width.
    #[must_use]
    pub fn column_span_full(self) -> Self {
        self.column_span([(Breakpoint::Default, Span::Full)])
    }

    /// Sets the most items the form's fields with items, such as nested repeaters, hold together
    /// from a request, [`DEFAULT_FORM_ITEM_LIMIT`] until it's set: a number, or a closure that
    /// works it out from the [`Context`] each time a request needs it, which gets the request but
    /// no form state, as a [`Limit`] says. A request with more fails with a `422`. Each field's
    /// own `item_limit()` applies too.
    #[must_use]
    pub fn item_limit(mut self, max: impl Into<Limit>) -> Self {
        self.item_limit = max.into();
        self
    }

    /// Sets the label of the submit button: text, or a closure that works it out from the
    /// [`Context`] and the form's initial state each time the page renders, such as "Create" or
    /// "Save" for a new or an existing record.
    #[must_use]
    pub fn submit_action_label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.submit_action_label = label.into();
        self
    }

    /// Loads the form's initial values each time the page renders, such as a record's
    /// attributes. `T` serializes to a JSON object, such as a struct with a field for each form
    /// field. Fields without a value here use their defaults. Filled numbers and booleans become
    /// the strings the browser sends back, such as a select's integer ID, and `null` stays `null`.
    /// Returning a value that isn't an object or `null` fails the request with a `500`.
    #[must_use]
    pub fn fill_using<T, F, Fut>(mut self, fill: F) -> Self
    where
        T: Serialize,
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    {
        self.fill_using = Some(Arc::new(move |context| {
            let future = fill(context);
            Box::pin(async move {
                let value = future.await?;
                serde_json::to_value(value).map_err(|error| {
                    laravel::Error::msg(format!(
                        "the form's state doesn't serialize to JSON: {error}"
                    ))
                })
            })
        }));
        self
    }

    /// Handles a valid submission. `T` receives the values of the form's enabled, visible
    /// fields, nested by state path, such as a struct with a field for each one, and so does
    /// [`Context::state`], without disabled and hidden fields. The form then shows the values
    /// that [`Form::fill_using`] loads.
    ///
    /// An empty text input and an empty select submit `null`, so their fields in `T` need an
    /// `Option` unless they're required. A disabled field isn't submitted, so its field in `T`
    /// needs `#[serde(default)]` or an `Option`, and so does a field that can be hidden.
    /// Otherwise the request fails with a `500`.
    ///
    /// An error the handler returns fails the request, such as `laravel::abort(409)`, except an
    /// [`InvalidInput`], whose messages show under the fields whose state paths it names, as
    /// validation messages do.
    #[must_use]
    pub fn submit_using<T, F, Fut>(mut self, submit: F) -> Self
    where
        T: DeserializeOwned,
        F: Fn(Context, T) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.submit_using = Some(Arc::new(move |context, values| {
            match serde_json::from_value(Value::Object(values)) {
                Ok(input) => Box::pin(submit(context, input)),
                // The handler's type doesn't match the fields: a bug in the app, not invalid input.
                Err(error) => Box::pin(async move {
                    Err(laravel::Error::msg(format!(
                        "the form's state doesn't fit its submit handler's type: {error}"
                    )))
                }),
            }
        }));
        self
    }

    /// The form's components resolved for `state`, the values of the form whose absolute key
    /// is `key`. Two components with the same key, which only a `schema()` callback can
    /// make once the app started, fail the request.
    pub(crate) async fn tree(
        &self,
        context: &Context,
        key: &str,
        state: &FormState,
    ) -> laravel::Result<Arc<Tree>> {
        if let Some(tree) = context.memo().tree(key, state) {
            return Ok(tree);
        }

        let tree = Arc::new(
            tree::resolve(
                &self.schema,
                &levels(key),
                &[],
                Mode::Live {
                    context,
                    state,
                    discover_hidden_schemas: false,
                    schemas_hidden: false,
                },
            )
            .await?,
        );

        context.memo().keep_tree(key, Arc::clone(&tree));

        Ok(tree)
    }

    /// The form as the frontend receives it, with its initial values.
    pub(crate) async fn render(&self, context: &Context, key: &str) -> laravel::Result<Node> {
        let bound = self.bound(context, key).await?;
        let context = &bound;
        let state = self.initial_state(context, key).await?;
        let tree = self.tree(context, key, &state).await?;

        let mut props = Map::from_iter([
            (
                "state".to_owned(),
                Value::Object(Self::browser_flat(&tree, context, &state).await?),
            ),
            (
                "submitActionLabel".to_owned(),
                Value::String(
                    self.submit_action_label
                        .resolve_in(&tree.root(context), &state)
                        .await?,
                ),
            ),
        ]);
        if tree.has_collections()
            && let Some(items) = self.local_items(context, key).await
        {
            props.insert("localItems".to_owned(), items);
        }

        Ok(Node {
            kind: "form".to_owned(),
            key: Some(key.to_owned()).filter(|key| !key.is_empty()),
            hidden: false,
            hidden_when: None,
            expressions: Map::new(),
            props,
            schema: tree.render_all(&tree.roots, context, &state).await?,
            schema_layout: self
                .schema
                .layout
                .with_overrides(self.columns.as_ref(), self.gap),
            column_span: self.column_span.clone(),
        })
    }

    /// Validates `state` and passes the values of the enabled, visible fields that are submitted,
    /// and of the hidden or disabled ones that opt in, to the submit handler, each after its
    /// `submit_using()` callback, and each repeater's as a list of its items.
    #[expect(
        clippy::too_many_lines,
        reason = "one pass over the fields decides, in order, what each validates and submits"
    )]
    async fn handle_submit(
        &self,
        context: &Context,
        key: &str,
        state: &FormState,
        input: &Map<String, Value>,
    ) -> laravel::Result<Submission> {
        let tree = self.tree(context, key, state).await?;
        let mut invalid = SubmissionErrors::default();
        let mut values = Map::new();
        let mut left_out = Vec::new();
        let mut skipped = Vec::new();
        let mut unvalidated = Vec::new();
        let mut repeaters = Vec::new();
        let mut scalars = Vec::new();
        let mut submitted = HashSet::new();
        // The fields whose rules run once their built-in validation passed, and the fields whose
        // values the rules read as submitted.
        let mut ruled = Vec::new();
        let mut converted = Vec::new();

        for (index, field, path) in tree.fields() {
            // The fields inside a hidden or disabled repeater that isn't submitted aren't
            // either, even when they opt in, since it doesn't submit their items.
            let ancestors = tree.ancestors(index);
            if skipped.iter().any(|outer| ancestors.contains(outer)) {
                continue;
            }

            // Filling a newly revealed collection is not permission to replace its rows.
            // Only a submitted list (including an explicit empty list) requests a write.
            if self.persistence.is_some()
                && field.base().has_relationship()
                && !input.get(path).is_some_and(Value::is_array)
            {
                skipped.push(index);
                continue;
            }

            let resolved = &tree.resolve_field(index, context, state).await?.field;

            if (resolved.disabled || resolved.hidden)
                && !submitted_anyway(&tree, index, resolved, context, state).await?
            {
                if field.item_schema().is_some() {
                    skipped.push(index);
                }

                continue;
            }

            // Each callback reads the form's state, in its own copy.
            let at = tree.at(&context.with_state(state.snapshot()), index);
            let value = state.get(path);

            // The fields inside a repeater that isn't submitted aren't either.
            let outer_left_out = left_out.iter().any(|outer| ancestors.contains(outer));
            let is_submitted = !outer_left_out && field.is_submitted(&at, state).await?;

            // A field left out of the submission may skip validation, with the fields inside
            // its items.
            let validated = !unvalidated.iter().any(|outer| ancestors.contains(outer))
                && (is_submitted || field.is_validated(&at, state).await?);

            if !validated && field.item_schema().is_some() {
                unvalidated.push(index);
            }

            // A path that a disabled field, or one hidden by a fixed value or a closure, holds
            // the server's value at, which the user can't change, has nothing to validate. One
            // that a field the user can change shares holds the browser's value, which is.
            if (resolved.disabled || resolved.hidden)
                && tree.path_from_server(path, context, state).await?
            {
                converted.push((index, field, path));
            } else if validated {
                let resolved = field.for_validation(&at, state, resolved).await?;

                if let Some(message) = field.validate(&at, &value, state, &resolved).await? {
                    invalid
                        .fields
                        .insert(path.to_owned(), Value::String(message));
                    continue;
                }

                converted.push((index, field, path));

                if field.has_rules() {
                    ruled.push((index, field, path, resolved));
                }
            }

            if outer_left_out {
                continue;
            }

            if !is_submitted {
                left_out.push(index);
                continue;
            }

            submitted.insert(index);

            if field.item_schema().is_some() {
                // Shared paths have one set of rows. Keep children placed by earlier fields
                // and collapse the list only once, after all its nested lists.
                if get_path(&values, path).is_none() {
                    set_path(&mut values, path, field.item_skeleton(&value));
                    repeaters.push((field, path));
                } else if field.base().has_relationship()
                    && let (Some(identity), Value::Object(rows)) = (field.item_identity(), &value)
                {
                    // A plain repeater may have placed the rows without their selectors.
                    for (key, row) in rows {
                        set_path(
                            &mut values,
                            &format!("{path}.{key}.{identity}"),
                            row[identity].clone(),
                        );
                    }
                }
            } else {
                set_path(&mut values, path, value);
                scalars.push((index, field, path));
            }
        }

        // The `submitted_state()` of each converted field without items, worked out once for its
        // rules and the submit handler.
        let mut submitted_states = HashMap::new();

        if !ruled.is_empty() {
            for (index, field, path) in &converted {
                if field.item_schema().is_none() {
                    let at = tree.at(&context.with_state(state.snapshot()), *index);
                    submitted_states
                        .insert(*index, field.submitted_state(&at, state.get(path)).await?);
                }
            }

            Self::validate_rules(
                &tree,
                context,
                state,
                &converted,
                &submitted_states,
                ruled,
                &mut invalid.fields,
            )
            .await?;
        }

        if !invalid.fields.is_empty() {
            return Ok(Submission::Invalid(invalid));
        }

        let conditions = HashMap::new();
        #[cfg(feature = "database")]
        let conditions = if self.persistence.is_some() {
            tree.relationship_conditions(context, state, &values, "", &submitted)
                .await?
        } else {
            conditions
        };

        for (index, field, path) in scalars {
            let at = tree.at(context, index);
            let value = match submitted_states.remove(&index) {
                Some(value) => value,
                None => {
                    field
                        .submitted_state(&at.with_state(state.snapshot()), state.get(path))
                        .await?
                }
            };
            let value = field.apply_submit(&at, state, value).await?;
            set_path(&mut values, path, value);
        }

        // Repeaters inside others become lists first, while the outer ones' items still have
        // their keys.
        let mut lists = HashMap::new();
        for (field, path) in repeaters.into_iter().rev() {
            // A simple repeater's items each become the value of the one field they hold.
            let simple = field.simple_item();
            let mut keys = Vec::new();
            let mut items = Vec::new();
            if let Some(Value::Object(rows)) = get_path(&values, path) {
                for (key, item) in rows {
                    keys.push(key.clone());
                    items.push(match simple {
                        Some(name) => item
                            .as_object()
                            .and_then(|values| get_path(values, name))
                            .cloned()
                            .unwrap_or(Value::Null),
                        None => item.clone(),
                    });
                }
            }

            let mut value = Value::Array(items);
            for (index, field) in tree.fields_at(path) {
                if !submitted.contains(&index) || field.item_schema().is_none() {
                    continue;
                }
                if field.simple_item() != simple {
                    keys.clear();
                }
                if field.base().submit_using.is_none() {
                    continue;
                }
                let transformed = field
                    .apply_submit(&tree.at(context, index), state, value.clone())
                    .await?;
                if transformed != value {
                    // A transform may reorder, remove or replace rows without retaining identity.
                    keys.clear();
                }
                value = transformed;
            }
            lists.insert(path, SubmittedList { keys, simple });
            set_path(&mut values, path, value);
        }

        let writing = context.with_state(values.clone()).writing();
        let result = match (&self.persistence, &self.submit_using) {
            (Some(persistence), _) => {
                (persistence.save)(writing.clone(), Arc::clone(&tree), submitted, conditions).await
            }
            (_, Some(submit)) => submit(writing.clone(), values).await.map(|()| None),
            _ => Ok(None),
        };

        if let Ok(Some(error)) = result {
            return Ok(Submission::AfterCommitFailed(error));
        }

        if let Err(error) = result {
            let Some(handler_invalid) = error
                .downcast_ref::<InvalidInput>()
                .filter(|input| !input.is_empty())
            else {
                return Err(error);
            };

            // Excluded lists have no submitted positions. A numeric browser key
            // there must never be mistaken for a handler's index.
            for (_, field, path) in tree.fields() {
                if field.item_schema().is_some() {
                    lists.entry(path).or_default();
                }
            }

            for (path, messages) in handler_invalid.errors() {
                if let Some(message) = messages.first() {
                    if let Some(path) = handler_path(path, &lists) {
                        invalid
                            .fields
                            .entry(path)
                            .or_insert_with(|| Value::String(message.clone()));
                    } else {
                        invalid.form.push(message.clone());
                    }
                }
            }

            return Ok(Submission::Invalid(invalid));
        }

        let _ = writing.publish_subject();
        Ok(Submission::Accepted)
    }

    /// Validates `fields` against their `rules()`, adding the first message of each
    /// that fails to `invalid` by its state path. Each field's rules run against its container,
    /// the object holding it, such as a repeater item or the form's root, keyed by its name
    /// within it, so a rule naming another field reads it as `Context::get` does. The fields in
    /// `converted` without items hold their submitted values there, their `submitted_state()` in
    /// `submitted_states`; others, and fields with items, which hold their items keyed, as the
    /// browser sent them.
    async fn validate_rules(
        tree: &Tree,
        context: &Context,
        state: &FormState,
        converted: &[(usize, &dyn Field, &str)],
        submitted_states: &HashMap<usize, Value>,
        fields: Vec<(usize, &dyn Field, &str, ResolvedField)>,
        invalid: &mut Map<String, Value>,
    ) -> laravel::Result<()> {
        let mut checked = (*state.snapshot()).clone();

        for (index, _, path) in converted {
            if let Some(value) = submitted_states.get(index) {
                set_path(&mut checked, path, value.clone());
            }
        }

        // One validation for each container, whose fields' rules all run.
        let mut containers: BTreeMap<String, Rules> = BTreeMap::new();

        for (index, field, path, resolved) in fields {
            let at = tree.at(&context.with_state(state.snapshot()), index);
            let rules = field.rules(&at, state).await?;

            if rules.is_empty() || invalid.contains_key(path) {
                continue;
            }

            let container = tree.entries[index].container.join(".");
            let name = if container.is_empty() {
                path
            } else {
                path.strip_prefix(&container)
                    .and_then(|name| name.strip_prefix('.'))
                    .unwrap_or(path)
            };
            let entry = containers.entry(container).or_default();
            *entry = mem::take(entry)
                .field(
                    name,
                    iter::once(Rule::bail()).chain(rules).collect::<Vec<_>>(),
                )
                .label(name, resolved.validation_label())
                .nullable(name);
        }

        for (container, rules) in containers {
            let input = if container.is_empty() {
                checked.clone()
            } else {
                match get_path(&checked, &container) {
                    Some(Value::Object(object)) => object.clone(),
                    _ => Map::new(),
                }
            };

            match rules.validate(&input).await {
                Ok(()) => {}
                Err(ValidationError::Invalid(errors)) => {
                    for (name, messages) in errors.errors() {
                        if let Some(message) = messages.first() {
                            invalid
                                .entry(join(&container, name))
                                .or_insert_with(|| Value::String(message.clone()));
                        }
                    }
                }
                Err(ValidationError::Failed(error)) => return Err(error),
            }
        }

        Ok(())
    }

    /// Runs a method of the form, whose absolute key is `key`, or of a component inside it, for
    /// `request`, with the values the browser sent, and returns the response, or `None` when
    /// the form has no such component or method, or the component is hidden.
    ///
    /// A reading method, such as a select's `search`, may run alongside the form's other
    /// requests, so its changes to the values are dropped, and the response holds only its
    /// `result`.
    ///
    /// The form's `afterStateUpdated` and `submit`, and the writing methods of the components
    /// inside it, such as a repeater's `add`, send the user's changes: the
    /// `after_state_updated()` hooks of the fields in `request.updated` run in order, then the
    /// writing method, then the hooks of the components around what changed, each once. The
    /// response holds the `state` they changed, by state path. The form renders again, as its
    /// `schema`, or as `nodes` by absolute key when everything that changed renders partially.
    /// `submit` then validates the values and returns `errors` by state path, or runs the
    /// form's submit handler and returns `submitted` with the form's state and schema as they load
    /// again. A disabled component's writing method, before or after the hooks, and the form's
    /// own methods when a component around the form disables it, fail with a `403`.
    pub(crate) async fn call(
        &self,
        context: &Context,
        key: &str,
        request: MethodRequest,
    ) -> laravel::Result<Option<Value>> {
        let bound = self.bound(context, key).await?;
        let context = &bound;
        let MethodRequest {
            component,
            method: name,
            arguments,
            state: input,
            updated,
            old,
        } = request;
        let input = input.unwrap_or_default();
        let arguments = arguments.unwrap_or_default();
        let state = self
            .submitted_state(context, key, Input::Flat(&input), true)
            .await?;
        let tree = self.tree(context, key, &state).await?;
        self.check_collection_keys(&tree, &input)?;

        let submitting = component == key && name == SUBMIT;
        let mut collection_write = updated.iter().flatten().any(|path| {
            tree.fields_at(path)
                .any(|(_, field)| field.item_schema().is_some())
        });
        let write = if component == key {
            if name != AFTER_STATE_UPDATED && name != SUBMIT {
                return Ok(None);
            }

            // A form inside a disabled component can't change, so it can't send changes or
            // save, which would pass its handler none of its fields.
            if context.disabled_outside() {
                return Err(disabled_component());
            }

            None
        } else {
            let Some(index) = tree.index_of(&component) else {
                return Ok(None);
            };
            let Some(method) = tree.entries[index].methods().remove(&name) else {
                return Ok(None);
            };

            // A hidden component can't be used. Its changes still reach the server through the
            // form, whose `run_hooks()` skips its hook, as it does a disabled one's.
            if !tree.usable(index, context, &state, method.writes).await? {
                return Ok(None);
            }

            if !method.writes {
                return Self::read(&tree, index, &method, context, &state, arguments)
                    .await
                    .map(Some);
            }

            collection_write |= tree.entries[index]
                .field()
                .and_then(Field::item_schema)
                .is_some();
            Some(Write {
                component,
                name,
                arguments,
            })
        };

        let called = context.with_state(state.snapshot());
        if self.persistence.is_some() {
            called.state().track_writes();
        }
        let ran = self
            .run_changes(
                &called,
                key,
                &tree,
                &updated.unwrap_or_default(),
                &old.unwrap_or_default(),
                write,
            )
            .await?;
        let Some((result, mut render)) = ran else {
            return Ok(None);
        };

        let after = self
            .state_after_changes(context, key, &tree, &input, called.state())
            .await?;
        let changes = self.changed_state(context, key, &input, &after).await?;
        let mut response = json!({ "result": result });

        if !changes.is_empty() {
            response["state"] = Value::Object(changes.clone());
        }

        if submitting
            && self
                .submit_into(&mut response, context, key, &after, &input)
                .await?
        {
            return Ok(Some(response));
        }

        // A hook can reveal rows the browser retained. They aren't in the old
        // tree or the response delta, which includes only changed values.
        let settled = self.tree(context, key, &after).await?;
        // A dynamic schema can remove or introduce a preview, so check both trees.
        if collection_write && (tree.has_display_items() || settled.has_display_items()) {
            render = Render::Form;
        }
        let mut held = Self::flat(&settled, &after);
        held.extend(changes);
        self.render_into(&mut response, render, context, key, &held)
            .await?;

        Ok(Some(response))
    }

    /// Runs the reading `method` of the component at `index` with the values `state`, and
    /// returns the response, which holds only its `result`.
    async fn read(
        tree: &Tree,
        index: usize,
        method: &Method,
        context: &Context,
        state: &FormState,
        arguments: Map<String, Value>,
    ) -> laravel::Result<Value> {
        let at = tree.at(context, index).with_state(state.snapshot());
        let result = method.call(at, arguments).await?;

        Ok(json!({ "result": result }))
    }

    /// Runs the changes of a request in the state of `called`, whose components for the values
    /// before them are `tree`: the hooks of the fields at the state paths in `updated`, with
    /// their values before the change in `old`, then the writing method `write`, if any, then
    /// the hooks of the components around what changed. Returns the method's result and what
    /// renders again, or `None` when the hooks removed or hid the method's component.
    async fn run_changes(
        &self,
        called: &Context,
        key: &str,
        tree: &Tree,
        updated: &[String],
        old: &Map<String, Value>,
        write: Option<Write>,
    ) -> laravel::Result<Option<(Value, Render)>> {
        // A field changed more than once counts in the place of its last change.
        let updated = last_changes(tree, updated);

        // Each hook may change which fields there are, so the form resolves again after each,
        // and the browser decides how many there are.
        let hooked = updated
            .iter()
            .filter(|path| tree.fields_at(path).any(|(index, _)| tree.has_hooks(index)))
            .count();

        if hooked > MAX_HOOKED_CHANGES {
            return Err(InvalidInput::new()
                .with("updated", "Too many fields changed at once.")
                .into());
        }

        self.run_hooks(called, key, &updated, old).await?;
        let mut bubbling: Vec<Changed> = updated.iter().cloned().map(Changed::Path).collect();
        let mut render = Render::after(tree, &updated, called).await?;
        let mut result = Value::Null;

        if let Some(write) = write {
            // A schema callback may have replaced the method without changing the key.
            let tree = self.tree(called, key, called.state()).await?;
            let Some(index) = tree.index_of(&write.component) else {
                return Ok(None);
            };
            let Some(method) = tree.entries[index].methods().remove(&write.name) else {
                return Ok(None);
            };

            if !method.writes || !tree.usable(index, called, called.state(), true).await? {
                return Ok(None);
            }

            let (before, write_count) = called.state().checkpoint();
            let writing = tree.at(called, index).writing();
            result = method.call(writing.clone(), write.arguments).await?;
            // Preserve the writing scope while the item check resolves the changed state.
            let rollback = writing.publish_subject();

            // Roll back additions past the form's limit or a sibling repeater's limit.
            let too_many = match self.holds_too_many_items(called, key, &before).await {
                Ok(too_many) => too_many,
                Err(error) => {
                    if let Some(rollback) = rollback {
                        rollback();
                    }
                    return Err(error);
                }
            };
            let subject_changed = if too_many {
                if let Some(rollback) = rollback {
                    rollback();
                }
                called.state().restore(before.clone(), write_count);
                result = Value::Null;
                false
            } else {
                rollback.is_some()
            };

            // A method that changed nothing, such as deleting an item another request already
            // deleted, runs no hooks.
            if !called.state().holds(&before) {
                bubbling.push(Changed::Component(write.component.clone()));
            }

            render = render.and(
                if !subject_changed
                    && tree.entries[index].field().is_some()
                    && !tree.has_hooks(index)
                {
                    Some(vec![write.component])
                } else {
                    None
                },
            );
        }

        self.run_bubbled(called, key, &bubbling).await?;

        Ok(Some((result, render)))
    }

    async fn holds_too_many_items(
        &self,
        context: &Context,
        key: &str,
        before: &Map<String, Value>,
    ) -> laravel::Result<bool> {
        let tree = self.tree(context, key, context.state()).await?;
        let mut total = 0;
        for (_, field, path) in tree.state_fields() {
            if field.item_schema().is_none() {
                continue;
            }
            let count = item_keys(&context.state().get(path)).count();
            total += count;
            if count > get_path(before, path).map_or(0, |value| item_keys(value).count())
                && count > tree.item_limit_at(context, path).await?
            {
                return Ok(true);
            }
        }

        Ok(total > self.item_limit.resolve(context).await?)
    }

    async fn state_after_changes(
        &self,
        context: &Context,
        key: &str,
        before: &Tree,
        input: &Map<String, Value>,
        written: &FormState,
    ) -> laravel::Result<FormState> {
        let (held, writes) = written.finish_writes();

        // Keep each write's source: a later sibling may change its conversion settings.
        let mut originals = HashMap::new();

        for _ in 0..RESOLVE_LIMIT {
            let source = Input::State {
                state: &held,
                writes: &writes,
                before,
                sent: input,
            };
            let after = self.submitted_state(context, key, source, false).await?;
            let tree = self.tree(context, key, &after).await?;
            let mut converted = false;
            let mut seen = HashSet::new();

            for (index, field, path) in tree.fields() {
                if field.item_schema().is_some() || !seen.insert(path) {
                    continue;
                }

                let value = originals
                    .get(path)
                    .cloned()
                    .or_else(|| get_path(&held.snapshot(), path).cloned());
                let Some(value) = value else {
                    continue;
                };

                if get_path(&before.values, path) == Some(&value)
                    || tree.path_from_server(path, context, &after).await?
                {
                    continue;
                }

                originals.insert(path.to_owned(), value.clone());
                let value = field
                    .to_browser(&tree.at(context, index), &after, value)
                    .await?;

                if value != after.get(path) {
                    held.set(path, value.clone());
                    after.set(path, value);
                    converted = true;
                }
            }

            if !converted {
                return Ok(after);
            }
        }

        Err(laravel::Error::msg(format!(
            "the values of the form `{key}` kept changing as they converted to browser representation"
        )))
    }

    /// Validates `after` and submits it as the browser holds it, adding the validation messages
    /// to `response` as `errors`, or, once the handler succeeded, the form's state and schema as
    /// they load again as `submitted`. Returns whether it submitted.
    async fn submit_into(
        &self,
        response: &mut Value,
        context: &Context,
        key: &str,
        after: &FormState,
        input: &Map<String, Value>,
    ) -> laravel::Result<bool> {
        let reloaded = match self.handle_submit(context, key, after, input).await? {
            Submission::Invalid(errors) => {
                if !errors.fields.is_empty() {
                    response["errors"] = Value::Object(errors.fields);
                }
                if !errors.form.is_empty() {
                    response["formErrors"] = json!(errors.form);
                }
                return Ok(false);
            }
            Submission::AfterCommitFailed(error) => Err(error),
            Submission::Accepted => self.reload(context, key).await,
        };

        match reloaded {
            Ok(submitted) => response["submitted"] = submitted,
            Err(error) if self.submit_using.is_some() || self.persistence.is_some() => {
                // A retry could repeat the write. Discard even the pending hooks' state.
                if error.status().is_client_error() {
                    // Laravel doesn't report expected outcomes such as a denied read.
                    tracing::warn!(form = key, status = %error.status(), "The saved form could not reload.");
                }
                laravel::report(error);
                *response = json!({ "result": null, "savedWithoutReload": true });
            }
            Err(error) => return Err(error),
        }

        Ok(true)
    }

    async fn reload(&self, context: &Context, key: &str) -> laravel::Result<Value> {
        context.memo().forget();
        let reloaded = self.initial_state(context, key).await?;
        let tree = self.tree(context, key, &reloaded).await?;

        Ok(json!({
            "state": Self::browser_flat(&tree, context, &reloaded).await?,
            "schema": tree.render_all(&tree.roots, context, &reloaded).await?,
        }))
    }

    /// Adds what `render` asks for to `response`: the form's `schema`, or its `nodes` by
    /// absolute key, with `held`, the values the browser holds once it sets the changes.
    async fn render_into(
        &self,
        response: &mut Value,
        render: Render,
        context: &Context,
        key: &str,
        held: &Map<String, Value>,
    ) -> laravel::Result<()> {
        if matches!(render, Render::Nothing) {
            return Ok(());
        }

        let rendered = self
            .submitted_state(context, key, Input::Flat(held), false)
            .await?;
        let tree = self.tree(context, key, &rendered).await?;

        if let Render::Keys(keys) = render
            && let Some(nodes) = tree.render_keys(&keys, context, &rendered).await?
        {
            response["nodes"] = Value::Object(nodes);
        } else {
            response["schema"] =
                serde_json::to_value(tree.render_all(&tree.roots, context, &rendered).await?)
                    .map_err(|error| {
                        laravel::Error::msg(format!("the form doesn't serialize to JSON: {error}"))
                    })?;
        }

        Ok(())
    }

    /// What's wrong with the setup of the form and its fields, each with its location, such as
    /// `field "owner": ...`. `key` is the form's absolute key. Components that only a
    /// `schema()` callback returns aren't checked, and a repeater's items show as `*`.
    pub(crate) async fn problems(&self, key: &str) -> laravel::Result<Vec<String>> {
        let tree = tree::resolve(&self.schema, &levels(key), &[], Mode::Static).await?;
        let keys: Vec<&str> = tree
            .entries
            .iter()
            .filter_map(|entry| entry.key.as_deref())
            .collect();
        let fields: Vec<_> = tree.fields().collect();
        let mut problems = Vec::new();

        for (index, field, path) in &fields {
            let entry = &tree.entries[*index];

            for problem in field.problems() {
                problems.push(format!("field \"{path}\": {problem}"));
            }

            for name in field.renders_only().value().into_iter().flatten() {
                let wanted = relative(&entry.keys, &tree.root_keys, name);

                if !keys.contains(&wanted.as_str()) && !tree.may_be_dynamic(&wanted) {
                    problems.push(format!(
                        "field \"{path}\": renders_only() names \"{name}\", which isn't a component in the form"
                    ));
                }
            }

            if field.item_schema().is_none() && field.base().item_limit.is_some() {
                problems.push(format!(
                    "field \"{path}\": item_limit() only applies to a field with items, such as a repeater"
                ));
            }

            // A value can't be both a field's and an object holding others', except a
            // repeater's, which holds its items'.
            if field.item_schema().is_none() {
                for (_, _, inner) in &fields {
                    if inside(inner, path) {
                        problems.push(format!(
                            "field \"{path}\": the field \"{inner}\" is inside its state path, so their values would replace each other"
                        ));
                    }
                }
            }
        }

        Ok(problems)
    }
}

impl fmt::Debug for Form {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Form")
            .field("key", &self.key)
            .field("schema", &self.schema)
            .field("columns", &self.columns)
            .field("gap", &self.gap)
            .field("column_span", &self.column_span)
            .field("submit_action_label", &self.submit_action_label)
            .finish_non_exhaustive()
    }
}

impl From<Form> for Component {
    fn from(form: Form) -> Self {
        Component(Arc::new(Inner::Form(form)))
    }
}

enum Submission {
    Invalid(SubmissionErrors),
    AfterCommitFailed(laravel::Error),
    Accepted,
}

#[derive(Default)]
struct SubmissionErrors {
    fields: Map<String, Value>,
    form: Vec<String>,
}

#[derive(Default)]
struct SubmittedList<'a> {
    keys: Vec<String>,
    simple: Option<&'a str>,
}

/// Only handler errors use submitted positions. Each enclosing list must be translated
/// before looking up the next one, whose path contains its parents' browser keys.
fn handler_path(path: &str, lists: &HashMap<&str, SubmittedList<'_>>) -> Option<String> {
    let mut browser = String::new();
    for part in path.split('.') {
        if let Some(list) = lists.get(browser.as_str()) {
            let position = part.parse::<usize>().ok()?;
            if part != position.to_string() {
                return None;
            }
            browser = join(&browser, list.keys.get(position)?);
            if let Some(name) = list.simple {
                browser = join(&browser, name);
            }
        } else {
            browser = join(&browser, part);
        }
    }
    Some(browser)
}

/// A writing method that a request calls: the absolute key of its component, the method and the
/// arguments the browser sent.
struct Write {
    component: String,
    name: String,
    arguments: Map<String, Value>,
}

/// What a request renders again of a form. Everything in the request that changes the form
/// asks for the whole form, or only some keys, and the requests combine: one that asks for the
/// whole form wins, and otherwise the keys add up.
enum Render {
    Nothing,
    Keys(Vec<String>),
    Form,
}

impl Render {
    /// What renders again once the fields at the state paths `updated` changed, for the state
    /// in `context` after the request's hooks: each asks for its form, or only some keys.
    async fn after(tree: &Tree, updated: &[String], context: &Context) -> laravel::Result<Self> {
        let mut render = Self::Nothing;

        for path in updated {
            for (index, field) in tree.fields_at(path) {
                let entry = &tree.entries[index];
                let here = tree.at(context, index);
                let renders_only = field.renders_only().resolve(&here).await?;
                let itself = field.base().renders_only_itself.resolve(&here).await?;
                // A deferred hook can replace the collection's rows outside the requested keys.
                if field.item_schema().is_some() && tree.has_hooks(index) {
                    render = Self::Form;
                    continue;
                }
                render = render.and(field.renders_only_keys(renders_only, itself).map(|names| {
                    names
                        .iter()
                        .map(|name| relative(&entry.keys, &tree.root_keys, name))
                        .collect()
                }));
            }
        }

        Ok(render)
    }

    /// This render combined with a request for `keys`, or the whole form for `None`.
    fn and(self, keys: Option<Vec<String>>) -> Self {
        match (self, keys) {
            (Render::Form, _) | (_, None) => Render::Form,
            (Render::Nothing, Some(keys)) => Render::Keys(keys),
            (Render::Keys(mut all), Some(keys)) => {
                for key in keys {
                    if !all.contains(&key) {
                        all.push(key);
                    }
                }
                Render::Keys(all)
            }
        }
    }
}

/// The `403` for a writing method, or a form's change or submission, that a disabled component
/// can't take.
pub(crate) fn disabled_component() -> laravel::Error {
    laravel::abort_with(403, "This component is disabled.")
}

/// The levels of a form's absolute key `key`, which the keys inside it start from: one level,
/// or none for a form without a key.
fn levels(key: &str) -> Vec<String> {
    if key.is_empty() {
        Vec::new()
    } else {
        vec![key.to_owned()]
    }
}

/// Whether the field at `index`, hidden or disabled as `resolved` says, is submitted anyway: for
/// each, whether it or a field around it, such as a repeater, opts in.
pub(crate) async fn submitted_anyway(
    tree: &Tree,
    index: usize,
    resolved: &ResolvedField,
    context: &Context,
    state: &FormState,
) -> laravel::Result<bool> {
    let (mut hidden, mut disabled) = (!resolved.hidden, !resolved.disabled);

    for at in iter::once(index).chain(tree.ancestors(index)) {
        let entry = &tree.entries[at];
        let Some(field) = entry.field() else {
            continue;
        };
        let here = tree.at(context, at);
        hidden = hidden
            || field
                .base()
                .submitted_when_hidden
                .resolve_in(&here, state)
                .await?;
        disabled = disabled
            || field
                .base()
                .submitted_when_disabled
                .resolve_in(&here, state)
                .await?;

        if hidden && disabled {
            return Ok(true);
        }
    }

    Ok(false)
}
