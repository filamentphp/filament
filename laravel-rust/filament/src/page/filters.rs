use std::fmt;
use std::sync::Arc;

use serde_json::{Map, Value, json};

use crate::actions::Action;
use crate::props::Prop;
use crate::resources::filters::{FilterForm, InitialFilters, sent_input};
use crate::schemas::{Breakpoint, Modal, Responsive};
use crate::support::state::sha256_hex;
use crate::tables::FiltersLayout;
use crate::{Color, Context, Schema, Width};

type CustomizeTrigger = Arc<dyn Fn(Action) -> Action + Send + Sync>;

/// A page's filters form, whose applied values the components that read them follow.
#[derive(Clone, Default)]
pub(crate) struct PageFilters {
    pub(crate) form: Schema,
    pub(crate) deferred: Option<Prop<bool>>,
    pub(crate) persists_in_session: Option<Prop<bool>>,
    pub(crate) layout: Option<FiltersLayout>,
    pub(crate) columns: Option<Responsive<usize>>,
    pub(crate) trigger_action: Option<CustomizeTrigger>,
}

impl PageFilters {
    fn filter_form(&self) -> Option<FilterForm> {
        (!self.form.components.is_empty())
            .then(|| FilterForm::new("pageFilters", self.form.clone()))
    }

    async fn persists_in_session(&self, context: &Context) -> laravel::Result<bool> {
        match &self.persists_in_session {
            Some(condition) => condition.resolve(context).await,
            None => Ok(true),
        }
    }

    fn layout(&self) -> FiltersLayout {
        self.layout.unwrap_or(FiltersLayout::AboveContent)
    }

    async fn session_key(&self, context: &Context, slug: &str) -> laravel::Result<String> {
        let scope = serde_json::to_vec(&(context.panel_id(), context.viewer_key().await?, slug))?;
        Ok(format!("filament.pages.{}.filters", sha256_hex(scope)))
    }

    /// The filters stored in the session that are still valid, otherwise the defaults.
    async fn initial(
        &self,
        context: &Context,
        form: &FilterForm,
        slug: &str,
    ) -> laravel::Result<InitialFilters> {
        let session = if self.persists_in_session(context).await? {
            context.request().session().ok()
        } else {
            None
        };
        let key = self.session_key(context, slug).await?;
        let stored = session.and_then(|session| session.get::<Map<String, Value>>(&key));
        let initial = form.resolve_initial_input(context, stored).await?;
        if initial.stale
            && let Some(session) = session
        {
            session.forget(&key);
        }
        Ok(initial)
    }

    /// The applied filters, validated: the ones the browser sent, otherwise the initial ones.
    pub(crate) async fn applied(
        &self,
        context: &Context,
        slug: &str,
        sent: Option<&Value>,
    ) -> laravel::Result<Map<String, Value>> {
        let Some(form) = self.filter_form() else {
            return Ok(Map::new());
        };
        match sent_input(sent)? {
            Some(input) => form.validated_applied_data(context, &input).await,
            None => Ok(self.initial(context, &form, slug).await?.values),
        }
    }

    /// Applies the filters a user chose, or their defaults, returning what the browser sends from
    /// now on.
    pub(crate) async fn apply(
        &self,
        context: &Context,
        slug: &str,
        method: &str,
        arguments: Option<&Map<String, Value>>,
    ) -> laravel::Result<Value> {
        let form = self.filter_form().ok_or_else(|| laravel::abort(404))?;
        let (input, drafts) = match method {
            "reset" => {
                let initial = form.resolve_initial_input(context, None).await?;
                (initial.input, initial.drafts)
            }
            "apply" => {
                let input = sent_input(arguments.and_then(|arguments| arguments.get("filters")))?
                    .ok_or_else(|| laravel::abort(422))?;
                form.validated_request_data(context, &input).await?;
                (input, Map::new())
            }
            _ => return Err(laravel::abort(422)),
        };

        if self.persists_in_session(context).await?
            && let Ok(session) = context.request().session()
        {
            session.put(&self.session_key(context, slug).await?, &input);
        }

        let mut result = json!({ "filters": input });
        if !drafts.is_empty() {
            result["drafts"] = Value::Object(drafts);
        }
        Ok(result)
    }

    /// The `filters` prop of the page, and the applied values for the components that read them.
    pub(crate) async fn props(
        &self,
        context: &Context,
        slug: &str,
    ) -> laravel::Result<Option<(Value, Map<String, Value>)>> {
        let Some(form) = self.filter_form() else {
            return Ok(None);
        };
        let initial = self.initial(context, &form, slug).await?;
        let (schema, _) = form.render(context).await?;
        let layout = self.layout();

        let mut props = json!({ "schema": schema, "applied": initial.input });
        if !initial.drafts.is_empty() {
            props["drafts"] = Value::Object(initial.drafts);
        }
        if let Some(deferred) = &self.deferred
            && deferred.resolve(context).await?
        {
            props["deferred"] = Value::Bool(true);
        }
        if layout != FiltersLayout::AboveContent {
            props["layout"] = json!(layout);
        }
        props["columns"] = match &self.columns {
            // A single column is an explicit override from `Lg` up.
            Some(columns) if columns.is_default() => json!({ "lg": 1 }),
            Some(columns) => json!(columns),
            None if layout != FiltersLayout::AboveContent => json!({ "lg": 1 }),
            None => json!(Responsive::from([
                (Breakpoint::Md, 2),
                (Breakpoint::Xl, 3),
                (Breakpoint::TwoXl, 4),
            ])),
        };
        if layout != FiltersLayout::AboveContent {
            props["triggerAction"] = self
                .trigger_action(layout)
                .trigger_presentation(context)
                .await?;
        }
        Ok(Some((props, initial.values)))
    }

    fn trigger_action(&self, layout: FiltersLayout) -> Action {
        let mut action = Action::new("openFilters")
            .label(Prop::translated(
                "filament-panels::pages/dashboard.actions.filter.label",
            ))
            .icon("panels::pages.dashboard.actions.filter")
            .color(Color::Gray);
        if layout == FiltersLayout::Modal {
            action = action.modal(
                Modal::new()
                    .heading(Prop::translated(
                        "filament-panels::pages/dashboard.actions.filter.modal.heading",
                    ))
                    .cancel_action_label(Prop::translated(
                        "filament-actions::modal.actions.cancel.label",
                    ))
                    .slide_over(true)
                    .width(Width::Medium),
            );
        }
        match &self.trigger_action {
            Some(customize) => customize(action),
            None => action,
        }
    }
}

impl fmt::Debug for PageFilters {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("PageFilters")
            .field("form", &self.form)
            .field("deferred", &self.deferred)
            .field("layout", &self.layout)
            .finish_non_exhaustive()
    }
}
