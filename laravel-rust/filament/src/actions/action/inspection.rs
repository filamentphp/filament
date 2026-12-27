use std::sync::Arc;

use laravel::rate_limit::Limit;
use serde_json::{Map, Value, json};

use super::{Action, HandlerKind, ResourceAbility};
use crate::forms::Field;
use crate::inspection::{Inspector, dynamic, fixed, none, unknown};
use crate::schemas::{Component, Inner};

/// Where an exposed action's API routes are and what input they accept.
pub(crate) struct ActionExposure {
    pub(crate) route: Option<String>,
    /// The route that reads stored results, for an action with result authorization.
    pub(crate) results: Option<String>,
    pub(crate) input: Value,
}

impl Action {
    /// Describes the restrictions each interface applies to this registered action, without
    /// running it. `ui` holds the pages that place it, and `policy` the resource policy that a
    /// built-in action checks on every interface.
    pub(crate) async fn inspection_facts(
        &self,
        inspector: &Inspector,
        ui: Option<Value>,
        api: Option<ActionExposure>,
        policy: Option<Value>,
        has_read_identifier: bool,
    ) -> Map<String, Value> {
        let mut facts = Map::new();
        facts.insert("handler".to_owned(), self.handler_fact());
        let retries = if self.retryable { fixed(true) } else { none() };
        let approval = match &self.approval {
            None => none(),
            Some(rule) if rule.direct => dynamic("authorize_direct_run_using() callback", None),
            Some(_) => fixed(true),
        };
        if let Some(rule) = &self.approval
            && !rule.shared_panels.is_empty()
        {
            facts.insert("approvalPanels".to_owned(), json!(rule.shared_panels));
        }

        if let Some(Value::Object(mut ui)) = ui {
            ui.insert("authorize".to_owned(), self.authorize_fact(inspector).await);
            if let Some(policy) = &policy {
                ui.insert("policy".to_owned(), policy.clone());
            }
            ui.insert(
                "hidden".to_owned(),
                inspector.setting(&self.component.hidden, "hidden").await,
            );
            ui.insert(
                "disabled".to_owned(),
                inspector
                    .setting(&self.component.disabled, "disabled")
                    .await,
            );
            ui.insert(
                "confirmation".to_owned(),
                self.confirmation_fact(inspector).await,
            );
            ui.insert("approval".to_owned(), approval.clone());
            ui.insert(
                "rateLimit".to_owned(),
                self.lifecycle
                    .limit
                    .as_ref()
                    .map_or_else(none, |(_, limit)| match window(limit) {
                        Some(window) => fixed(window),
                        None => unknown("Filament can't tell what the rate limit allows."),
                    }),
            );
            ui.insert(
                "readIdentifier".to_owned(),
                if self.requires_read_identifier {
                    fixed("required")
                } else {
                    none()
                },
            );
            ui.insert("retries".to_owned(), retries.clone());
            let fields = self.field_facts(inspector).await;
            if !fields.is_empty() {
                ui.insert("fields".to_owned(), Value::Object(fields));
            }
            facts.insert("ui".to_owned(), Value::Object(ui));
        }

        if let Some(exposure) = api {
            let mut api = Map::new();
            if let Some(route) = exposure.route {
                api.insert("route".to_owned(), json!(route));
            }
            api.insert("input".to_owned(), exposure.input);
            api.insert("authorize".to_owned(), none());
            if let Some(policy) = policy {
                api.insert("policy".to_owned(), policy);
            }
            // The API runs the handler without checking the button's settings.
            api.insert("hidden".to_owned(), none());
            api.insert("disabled".to_owned(), none());
            api.insert("confirmation".to_owned(), none());
            api.insert("approval".to_owned(), approval);
            api.insert("rateLimit".to_owned(), none());
            api.insert(
                "readIdentifier".to_owned(),
                if self.requires_read_identifier {
                    fixed("required")
                } else if has_read_identifier {
                    fixed("optional")
                } else {
                    none()
                },
            );
            api.insert("retries".to_owned(), retries);
            if let Some(results) = exposure.results {
                api.insert(
                    "results".to_owned(),
                    json!({
                        "route": results,
                        "authorize": dynamic("authorize_result_using() callback", None),
                    }),
                );
            }
            facts.insert("api".to_owned(), Value::Object(api));
        }
        facts
    }

    fn handler_fact(&self) -> Value {
        match self.handler_kind {
            Some(HandlerKind::BuiltIn(name, _)) => fixed(name),
            Some(HandlerKind::Using(_)) => {
                unknown("The using() callback runs its own checks and writes.")
            }
            Some(HandlerKind::Function(name)) if !name.contains("{{closure}}") => {
                unknown(format!("[{name}] runs its own checks and writes."))
            }
            _ => unknown("The handler callback runs its own checks and writes."),
        }
    }

    async fn authorize_fact(&self, inspector: &Inspector) -> Value {
        let Some(authorized) = self.component.authorized.as_deref() else {
            return none();
        };
        match authorized.value() {
            Some(true) => none(),
            Some(false) => fixed(false),
            None => inspector.dynamic_setting(authorized, "authorize").await,
        }
    }

    async fn confirmation_fact(&self, inspector: &Inspector) -> Value {
        if self.schema.is_some()
            || matches!(
                self.handler_kind,
                Some(
                    HandlerKind::BuiltIn(_, ResourceAbility::Create | ResourceAbility::Edit)
                        | HandlerKind::Using(ResourceAbility::Create | ResourceAbility::Edit)
                )
            )
        {
            return fixed("form");
        }
        if self.component.surfaces.has_modal() {
            return fixed("dialog");
        }
        let Some(confirmation) = &self.requires_confirmation else {
            return none();
        };
        match confirmation.value() {
            Some(true) => fixed("dialog"),
            Some(false) => none(),
            None => {
                inspector
                    .dynamic_setting(confirmation, "requires_confirmation")
                    .await
            }
        }
    }

    /// The settings of the form's fields that a callback or an expression decides.
    async fn field_facts(&self, inspector: &Inspector) -> Map<String, Value> {
        let mut fields = Map::new();
        let Some(schema) = &self.schema else {
            return fields;
        };
        let Some(schema) = schema.value() else {
            fields.insert(
                "*".to_owned(),
                unknown("schema() builds the form in a callback."),
            );
            return fields;
        };
        let mut found = Vec::new();
        if !collect_fields(&schema.components, &mut found) {
            fields.insert(
                "*".to_owned(),
                unknown("A layout in the form builds its fields in a callback."),
            );
        }
        for field in found {
            let mut settings = Map::new();
            for (name, setting) in field.inspected_settings() {
                if setting.value().is_none() {
                    settings.insert(
                        name.to_owned(),
                        inspector.dynamic_setting(setting, name).await,
                    );
                }
            }
            if !settings.is_empty() {
                fields.insert(field.name().to_owned(), Value::Object(settings));
            }
        }
        fields
    }
}

/// Adds the fields among `components`, including inside layouts, which group fields without
/// changing their names. Returns `false` when a layout builds its schema in a callback.
fn collect_fields<'a>(components: &'a [Component], fields: &mut Vec<&'a Arc<dyn Field>>) -> bool {
    let mut is_fixed = true;
    for component in components {
        let children = match &*component.0 {
            Inner::Field(field) => {
                fields.push(field);
                continue;
            }
            Inner::Node(node) => node.schema.value(),
            Inner::Form(form) => Some(&form.schema),
        };
        match children {
            Some(schema) => is_fixed &= collect_fields(&schema.components, fields),
            None => is_fixed = false,
        }
    }
    is_fixed
}

/// How many attempts a rate limit allows and within how many seconds, such as
/// `{"attempts": 5, "seconds": 60}`. Laravel's `Limit` shows them only through `Debug`.
fn window(limit: &Limit) -> Option<Value> {
    let debug = format!("{limit:?}");
    let number = |name: &str| -> Option<u64> {
        let (_, rest) = debug.split_once(&format!("{name}: "))?;
        rest.split(|character: char| !character.is_ascii_digit())
            .next()?
            .parse()
            .ok()
    };
    let (attempts, millis) = (number("max")?, number("millis")?);
    let seconds = if millis % 1_000 == 0 {
        json!(millis / 1_000)
    } else {
        #[expect(
            clippy::cast_precision_loss,
            reason = "a rate limit's span is far below the precision limit"
        )]
        let seconds = millis as f64 / 1_000.0;
        json!(seconds)
    };
    Some(json!({"attempts": attempts, "seconds": seconds}))
}
