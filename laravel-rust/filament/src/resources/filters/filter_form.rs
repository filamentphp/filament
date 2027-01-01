use laravel::validation::InvalidInput;
use serde_json::{Map, Value};

use crate::forms::Form;
use crate::resources::InvalidSelection;
use crate::schemas::Node;
use crate::{Context, Schema};

/// A form whose applied values filter data, such as a page's or a chart's filters. The browser
/// sends the applied values with each read, and the server validates them every time.
pub(crate) struct FilterForm(Form);

/// The filters to show and apply before the browser sends any.
pub(crate) struct InitialFilters {
    /// The input, as the browser sends it.
    pub(crate) input: Map<String, Value>,
    /// The validated values of `input`.
    pub(crate) values: Map<String, Value>,
    /// Defaults that don't pass validation, shown in the form but not applied.
    pub(crate) drafts: Map<String, Value>,
    /// Whether the stored input no longer passed validation.
    pub(crate) stale: bool,
}

impl FilterForm {
    pub(crate) fn new(key: &str, schema: Schema) -> Self {
        Self(Form::new(key).submit_directly(true).schema(schema))
    }

    /// The form's components and its fields' defaults, evaluated now, in the shape the browser
    /// sends them.
    pub(crate) async fn render(
        &self,
        context: &Context,
    ) -> laravel::Result<(Vec<Node>, Map<String, Value>)> {
        let mut node = Box::pin(self.0.render(&context.for_filters(), &self.0.key)).await?;
        let defaults = match node.props.remove("state") {
            Some(Value::Object(state)) => state,
            _ => Map::new(),
        };
        Ok((node.schema, defaults))
    }

    async fn validated_data(
        &self,
        context: &Context,
        input: &Map<String, Value>,
    ) -> laravel::Result<Map<String, Value>> {
        match Box::pin(self.0.filter_input(&context.for_filters(), input)).await? {
            Value::Object(values) => Ok(values),
            _ => Ok(Map::new()),
        }
    }

    /// Validates filters the browser sent, reporting each field's errors under `filters.`.
    pub(crate) async fn validated_request_data(
        &self,
        context: &Context,
        input: &Map<String, Value>,
    ) -> laravel::Result<Map<String, Value>> {
        let error = match self.validated_data(context, input).await {
            Ok(values) => return Ok(values),
            Err(error) => error,
        };
        if error.downcast_ref::<InvalidSelection>().is_some() {
            return Err(laravel::abort(422));
        }
        let Some(invalid) = error.downcast_ref::<InvalidInput>() else {
            return Err(error);
        };
        let mut prefixed = InvalidInput::new();
        for (path, messages) in invalid.errors() {
            for message in messages {
                prefixed.add(format!("filters.{path}"), message.clone());
            }
        }
        Err(prefixed.into())
    }

    /// Stored input that is still valid, otherwise the defaults, which are drafts when they
    /// aren't valid.
    pub(crate) async fn resolve_initial_input(
        &self,
        context: &Context,
        stored: Option<Map<String, Value>>,
    ) -> laravel::Result<InitialFilters> {
        let stale = if let Some(stored) = stored {
            match self.validated_data(context, &stored).await {
                Ok(values) => {
                    return Ok(InitialFilters {
                        input: stored,
                        values,
                        drafts: Map::new(),
                        stale: false,
                    });
                }
                // The form changed since the user applied these filters.
                Err(error) if is_invalid(&error) => true,
                Err(error) => return Err(error),
            }
        } else {
            false
        };

        let (_, defaults) = self.render(context).await?;
        match self.validated_data(context, &defaults).await {
            Ok(values) => Ok(InitialFilters {
                input: defaults,
                values,
                drafts: Map::new(),
                stale,
            }),
            Err(error) if is_invalid(&error) => Ok(InitialFilters {
                input: Map::new(),
                values: Map::new(),
                drafts: defaults,
                stale,
            }),
            Err(error) => Err(error),
        }
    }

    /// The validated values of the applied `input`. An empty input applies nothing when the
    /// defaults don't pass validation, since they were shown without being applied.
    ///
    /// # Errors
    /// Fails with a `422` when `input` doesn't pass validation.
    pub(crate) async fn validated_applied_data(
        &self,
        context: &Context,
        input: &Map<String, Value>,
    ) -> laravel::Result<Map<String, Value>> {
        if input.is_empty() {
            let initial = self.resolve_initial_input(context, None).await?;
            if initial.input.is_empty() {
                return Ok(initial.values);
            }
        }
        self.validated_request_data(context, input).await
    }
}

/// Filters the browser sent as an object of field values, or `None` when it sent no object.
///
/// # Errors
/// Fails with a `422` for a non-empty list.
pub(crate) fn sent_input(value: Option<&Value>) -> laravel::Result<Option<Map<String, Value>>> {
    match value {
        Some(Value::Object(input)) => Ok(Some(input.clone())),
        Some(Value::Array(items)) if items.is_empty() => Ok(Some(Map::new())),
        Some(Value::Array(_)) => Err(laravel::abort(422)),
        _ => Ok(None),
    }
}

fn is_invalid(error: &laravel::Error) -> bool {
    error.downcast_ref::<InvalidSelection>().is_some()
        || error.downcast_ref::<InvalidInput>().is_some()
}
