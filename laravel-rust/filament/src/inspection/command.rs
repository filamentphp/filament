use std::fs;

use laravel::console::{Console, clap};
use serde_json::{Map, Value};

use super::{Inspection, is_group};
use crate::panel::inspection::InspectedPanels;

/// Show which interfaces expose a panel's reads and actions, and their restrictions.
#[derive(clap::Parser)]
#[command(name = "filament:inspect")]
pub(crate) struct InspectCommand {
    /// The panel ID.
    panel: String,
    /// Resolve dynamic settings for the user with this ID.
    #[arg(long)]
    user: Option<String>,
    /// Form state as JSON, used with --user.
    #[arg(long)]
    state: Option<String>,
    /// Print the inspection as JSON.
    #[arg(long)]
    json: bool,
    /// List the changes since a saved JSON inspection.
    #[arg(long)]
    compare: Option<String>,
}

#[laravel::console::command]
impl InspectCommand {
    async fn handle(self, console: &mut Console) -> laravel::Result<u8> {
        // tenantquery:allow find: Look up a registered panel by its ID, not a model.
        let Some(panel) = InspectedPanels::find(&self.panel).await? else {
            console.error("There is no panel with that ID.");
            return Ok(1);
        };
        if self.state.is_some() && self.user.as_deref().is_none_or(str::is_empty) {
            console.error("Pass --user with --state.");
            return Ok(1);
        }
        let state = match &self.state {
            Some(state) => {
                let Ok(state @ Value::Object(_)) = serde_json::from_str::<Value>(state) else {
                    console.error("The form state must be a JSON object.");
                    return Ok(1);
                };
                Some(state)
            }
            None => None,
        };
        let mut inspect = panel.inspect();
        if let Some(id) = self.user.filter(|id| !id.is_empty()) {
            let Some(find_user) = panel.find_user else {
                console.error("This panel can't look up users by ID.");
                return Ok(1);
            };
            let Some(caller) = find_user(id.clone()).await? else {
                console.error(format!("There is no user with the ID [{id}]."));
                return Ok(1);
            };
            inspect = inspect.caller(caller);
            if let Some(state) = state {
                inspect = inspect.state(state);
            }
        }
        let inspection = inspect.await?;

        if let Some(path) = self.compare.filter(|path| !path.is_empty()) {
            let Ok(saved) = fs::read_to_string(&path) else {
                console.error(format!("There is no inspection at [{path}]."));
                return Ok(1);
            };
            let before: Inspection = serde_json::from_str(&saved)?;
            let changes = before.compare(&inspection);
            if changes.is_empty() {
                console.line("Nothing changed.");
            }
            for change in changes {
                console.line(format!(
                    "{}  {} → {}",
                    change.path,
                    describe(change.before.as_ref()),
                    describe(change.after.as_ref())
                ));
            }
            return Ok(0);
        }

        if self.json {
            console.line(serde_json::to_string_pretty(&inspection)?);
            return Ok(0);
        }
        list(console, inspection.facts(), "");
        Ok(0)
    }
}

/// Prints one line for each fact, by its dotted path.
fn list(console: &mut Console, facts: &Map<String, Value>, prefix: &str) {
    for (key, value) in facts {
        match value {
            Value::Object(group) if is_group(group) => {
                list(console, group, &format!("{prefix}{key}."));
            }
            fact => console.line(format!("{prefix}{key}  {}", describe(Some(fact)))),
        }
    }
}

fn describe(fact: Option<&Value>) -> String {
    let Some(fact) = fact else {
        return "absent".to_owned();
    };
    let detail = |key: &str| text(fact.get(key).unwrap_or(&Value::Null));
    match fact.get("state").and_then(Value::as_str) {
        None => text(fact),
        Some("none") => "none".to_owned(),
        Some("fixed") => detail("value"),
        Some("dynamic") => match fact.get("resolved") {
            Some(resolved) => format!(
                "dynamic: {}, resolves to {}",
                detail("source"),
                text(resolved)
            ),
            None => format!("dynamic: {}", detail("source")),
        },
        Some(_) => format!("unknown: {}", detail("reason")),
    }
}

fn text(value: &Value) -> String {
    match value {
        Value::String(text) => text.clone(),
        value => value.to_string(),
    }
}
