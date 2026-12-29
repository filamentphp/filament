use std::time::Duration;

use laravel::OrAbort;
use laravel::http::{IntoResponse, Json, Response};
use serde_json::{Value, json};

use super::{MethodRequest, Panel};
use crate::props::Prop;
use crate::resources::global_search::Group;
use crate::{Context, Page};

const DEFAULT_DEBOUNCE: Duration = Duration::from_millis(500);

#[derive(Clone, Debug)]
pub(super) struct Settings {
    enabled: bool,
    key_bindings: Vec<String>,
    debounce: Prop<Duration>,
}

impl Settings {
    pub(super) async fn props(&self, context: &Context) -> laravel::Result<Value> {
        if self.debounce.is_expression() {
            return Err(laravel::Error::msg(
                "global_search_debounce() takes a duration or a closure, not an expression",
            ));
        }
        let delay = self.debounce.resolve(context).await?;
        let milliseconds = u64::try_from(delay.as_millis())
            .ok()
            .filter(|&value| Duration::from_millis(value) == delay)
            .ok_or_else(|| laravel::Error::msg("search debounce must be whole milliseconds"))?;
        Ok(json!({"keyBindings": self.key_bindings, "debounce": milliseconds}))
    }
}

impl Default for Settings {
    fn default() -> Self {
        Self {
            enabled: true,
            key_bindings: Vec::new(),
            debounce: DEFAULT_DEBOUNCE.into(),
        }
    }
}

impl<User, Tenant> Panel<User, Tenant> {
    /// Enables or disables the panel's global search field and method.
    #[must_use]
    pub fn global_search(mut self, condition: bool) -> Self {
        self.settings.global_search.enabled = condition;
        self
    }

    /// Replaces the shortcuts that focus the global search field.
    #[must_use]
    pub fn global_search_key_bindings(
        mut self,
        bindings: impl IntoIterator<Item = impl Into<String>>,
    ) -> Self {
        self.settings.global_search.key_bindings = bindings.into_iter().map(Into::into).collect();
        self
    }

    /// Sets the delay after typing in whole milliseconds, including zero.
    #[must_use]
    pub fn global_search_debounce(mut self, delay: impl Into<Prop<Duration>>) -> Self {
        self.settings.global_search.debounce = delay.into();
        self
    }

    /// Restores the default 500 millisecond delay.
    #[must_use]
    pub fn without_global_search_debounce(self) -> Self {
        self.global_search_debounce(DEFAULT_DEBOUNCE)
    }
}

impl Context {
    pub(super) async fn has_global_search(&self, page: &Page) -> laravel::Result<bool> {
        if !self.panel.global_search.enabled
            || page.is_simple
            || !self
                .panel
                .pages
                .iter()
                .any(|registered| std::ptr::eq(registered.as_ref(), page))
        {
            return Ok(false);
        }
        for resource in &self.panel.resources {
            if let Some(search) = resource.global_search
                && search(self, &resource.slug, None).await?.is_some()
            {
                return Ok(true);
            }
        }
        Ok(false)
    }

    pub(crate) async fn global_search_results(&self, term: &str) -> laravel::Result<Vec<Group>> {
        let mut groups = Vec::new();
        if !self.panel.global_search.enabled {
            return Ok(groups);
        }
        for resource in &self.panel.resources {
            if let Some(search) = resource.global_search
                && let Some(group) = search(self, &resource.slug, Some(term)).await?
                && !group.results.is_empty()
            {
                groups.push(group);
            }
        }
        groups.sort_by_key(|group| group.sort);
        Ok(groups)
    }
}

pub(super) async fn respond(
    context: &Context,
    page: &Page,
    input: MethodRequest,
) -> laravel::Result<Response> {
    if input.method != "getResults" || !context.has_global_search(page).await? {
        return Err(laravel::abort(404));
    }
    let arguments = input.arguments.or_abort(422)?;
    let term = arguments
        .get("search")
        .and_then(Value::as_str)
        .or_abort(422)?;
    Ok(Json(json!({"result": context.global_search_results(term).await?})).into_response())
}
