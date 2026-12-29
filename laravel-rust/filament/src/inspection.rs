mod command;

use std::any::Any;
use std::fmt;
use std::future::{Future, IntoFuture};
use std::pin::Pin;
use std::sync::Arc;

use laravel::auth::Authenticatable;
use laravel::axum::http::Extensions;
use laravel::http::Request;
use laravel_http::auth::{AuthCache, RequestUser};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

pub(crate) use self::command::InspectCommand;
use crate::Context;
use crate::panel::Settings;
use crate::panel::inspection::InspectedPanel;
use crate::props::Prop;

/// Which interfaces expose a panel's reads and actions, and the restrictions each one applies,
/// from [`Panel::inspect`](crate::Panel::inspect). It serializes to nested facts, and a saved
/// inspection converts back from its JSON.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(transparent)]
pub struct Inspection(Map<String, Value>);

impl Inspection {
    /// The facts, by interface, resource and action.
    #[must_use]
    pub fn facts(&self) -> &Map<String, Value> {
        &self.0
    }

    /// Lists each fact or group of facts that differs in `after`, by its dotted path. A group
    /// that appears or disappears, such as an action's `api`, is one change.
    #[must_use]
    pub fn compare(&self, after: &Self) -> Vec<InspectionChange> {
        let mut changes = Vec::new();
        diff(&self.0, &after.0, "", &mut changes);
        changes
    }
}

/// A value other than a JSON object holds no facts.
impl From<Value> for Inspection {
    fn from(value: Value) -> Self {
        match value {
            Value::Object(facts) => Self(facts),
            _ => Self::default(),
        }
    }
}

/// A fact or group of facts that differs between two inspections, from
/// [`Inspection::compare`].
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct InspectionChange {
    /// The dotted path, such as `resources.projects.actions.rename.api`.
    pub path: String,
    /// The earlier fact, or `None` when it was absent.
    pub before: Option<Value>,
    /// The later fact, or `None` when it's absent now.
    pub after: Option<Value>,
}

/// A pending [`Inspection`] from [`Panel::inspect`](crate::Panel::inspect). Awaiting it inspects
/// the panel without running an action or reading a record.
#[must_use = "the inspection only runs when awaited"]
pub struct Inspect {
    panel: InspectedPanel,
    caller: Option<Caller>,
    state: Map<String, Value>,
}

impl Inspect {
    pub(crate) fn new(panel: InspectedPanel) -> Self {
        Self {
            panel,
            caller: None,
            state: Map::new(),
        }
    }

    /// Resolves dynamic settings for this user, adding a `resolved` value to each fact that
    /// doesn't need a record. Their callbacks and policies run and may query the database.
    pub fn as_user<U: Authenticatable>(self, user: &U) -> Self {
        self.caller(Caller::new(user.clone()))
    }

    pub(crate) fn caller(mut self, caller: Caller) -> Self {
        self.caller = Some(caller);
        self
    }

    /// Sets the form state that [`as_user()`](Self::as_user) resolves field settings with,
    /// such as `json!({"country": "GB"})`.
    ///
    /// # Panics
    /// Panics unless the state is a JSON object.
    pub fn state(mut self, state: Value) -> Self {
        let Value::Object(state) = state else {
            panic!("inspection state must be a JSON object");
        };
        self.state = state;
        self
    }
}

impl fmt::Debug for Inspect {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Inspect")
            .field("panel", &self.panel.settings.id)
            .field("resolved", &self.caller.is_some())
            .finish_non_exhaustive()
    }
}

impl IntoFuture for Inspect {
    type Output = laravel::Result<Inspection>;
    type IntoFuture = Pin<Box<dyn Future<Output = Self::Output> + Send>>;

    fn into_future(self) -> Self::IntoFuture {
        Box::pin(async move {
            let inspector = Inspector {
                panel: Arc::clone(&self.panel.settings),
                caller: self.caller,
                state: Arc::new(self.state),
            };
            Ok(Inspection(self.panel.facts(&inspector).await?))
        })
    }
}

/// The user that an inspection resolves settings for, without its type.
#[derive(Clone)]
pub(crate) struct Caller {
    pub(crate) user: Arc<dyn Any + Send + Sync>,
    act_as: fn(&(dyn Any + Send + Sync), &mut Extensions),
}

impl Caller {
    pub(crate) fn restore(&self, request: &mut Request) {
        request.extensions_mut().insert(AuthCache::default());
        (self.act_as)(&*self.user, request.extensions_mut());
    }

    pub(crate) fn new<U: Authenticatable>(user: U) -> Self {
        Self {
            user: Arc::new(user),
            act_as: |user, extensions| {
                if let Some(user) = user.downcast_ref::<U>() {
                    RequestUser::acting_as(extensions, user.clone());
                }
            },
        }
    }
}

/// What the parts of a panel describe themselves with: the caller and form state that dynamic
/// settings resolve for, if any.
pub(crate) struct Inspector {
    pub(crate) panel: Arc<Settings>,
    caller: Option<Caller>,
    state: Arc<Map<String, Value>>,
}

impl Inspector {
    /// The caller as `U`, or `None` when settings aren't resolved or the caller is another type.
    pub(crate) fn caller<U: 'static>(&self) -> Option<&U> {
        self.caller.as_ref()?.user.downcast_ref()
    }

    /// A context for the caller, with the form state and no record, or `None` when settings
    /// aren't resolved.
    pub(crate) fn context(&self) -> Option<Context> {
        let caller = self.caller.as_ref()?;
        #[expect(
            clippy::default_trait_access,
            reason = "Laravel doesn't re-export the underlying HTTP request type"
        )]
        let mut request = Request::from_http(Default::default());
        // Each inspection must use its own caller, not the surrounding request's cached user.
        caller.restore(&mut request);
        Some(Context::new(request, Arc::clone(&self.panel)).with_state(Arc::clone(&self.state)))
    }

    /// Describes an on/off setting that may be a callback or an expression, named by its setter.
    pub(crate) async fn setting(&self, setting: &Prop<bool>, name: &str) -> Value {
        match setting.value() {
            Some(true) => fixed(true),
            Some(false) => none(),
            None => self.dynamic_setting(setting, name).await,
        }
    }

    /// Describes a setting that a callback or an expression decides, resolved for the caller.
    pub(crate) async fn dynamic_setting(&self, setting: &Prop<bool>, name: &str) -> Value {
        let kind = if setting.is_expression() {
            "expression"
        } else {
            "callback"
        };
        let resolved = match self.context() {
            Some(context) => resolved(setting.resolve(&context).await),
            None => None,
        };
        dynamic(format!("{name}() {kind}"), resolved)
    }
}

pub(crate) fn none() -> Value {
    json!({"state": "none"})
}

pub(crate) fn fixed(value: impl Into<Value>) -> Value {
    json!({"state": "fixed", "value": value.into()})
}

pub(crate) fn unknown(reason: impl Into<String>) -> Value {
    json!({"state": "unknown", "reason": reason.into()})
}

/// A setting that a callback, expression or policy decides, named in `source`.
pub(crate) fn dynamic(source: impl Into<String>, resolved: Option<Value>) -> Value {
    let mut fact = json!({"state": "dynamic", "source": source.into()});
    if let Some(resolved) = resolved {
        fact["resolved"] = resolved;
    }
    fact
}

/// Keeps a resolved on/off or numeric value, which can't carry record data, and drops errors.
pub(crate) fn resolved<T: Into<Value>>(result: laravel::Result<T>) -> Option<Value> {
    let value = result.ok()?.into();
    (value.is_boolean() || value.is_number()).then_some(value)
}

/// Whether an object groups more facts, rather than being a fact.
fn is_group(value: &Map<String, Value>) -> bool {
    !value.is_empty() && !value.contains_key("state")
}

fn diff(
    before: &Map<String, Value>,
    after: &Map<String, Value>,
    path: &str,
    changes: &mut Vec<InspectionChange>,
) {
    let added = after.keys().filter(|key| !before.contains_key(*key));
    for key in before.keys().chain(added) {
        let path = if path.is_empty() {
            key.clone()
        } else {
            format!("{path}.{key}")
        };
        let (old, new) = (
            before.get(key).filter(|value| !value.is_null()),
            after.get(key).filter(|value| !value.is_null()),
        );
        if let (Some(Value::Object(old)), Some(Value::Object(new))) = (old, new)
            && is_group(old)
            && is_group(new)
        {
            diff(old, new, &path, changes);
        } else if old != new {
            changes.push(InspectionChange {
                path,
                before: old.cloned(),
                after: new.cloned(),
            });
        }
    }
}
