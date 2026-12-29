use std::any::type_name;
use std::sync::Arc;
use std::sync::atomic::AtomicUsize;

use laravel::auth::Authenticatable;
use laravel::http::Request;
use laravel::str::Ulid;
use serde::Serialize;
use serde_json::Value;

tokio::task_local! {
    static CURRENT: Change;
}

/// The identity of a user, agent or process, without the user's other attributes.
#[derive(Clone, Debug, Serialize)]
pub struct Actor {
    kind: &'static str,
    name: String,
    guard: Option<String>,
    #[serde(rename = "type")]
    user_type: Option<&'static str>,
}

impl Actor {
    /// Identifies a user of the web session guard.
    ///
    /// # Panics
    /// Panics unless the identifier serializes as a nonblank string or an integer.
    #[must_use]
    pub fn user<U: Authenticatable>(user: &U) -> Self {
        Self::try_user(user).expect("a user needs a string or integer identifier")
    }

    pub(crate) fn try_user<U: Authenticatable>(user: &U) -> Option<Self> {
        let name = match serde_json::to_value(user.auth_id()) {
            Ok(Value::String(id)) if !id.trim().is_empty() => id,
            Ok(Value::Number(id)) if id.is_i64() || id.is_u64() => id.to_string(),
            _ => return None,
        };
        Some(Self::user_id::<U>(name))
    }

    pub(super) fn user_id<U>(name: String) -> Self {
        Self {
            kind: "user",
            name,
            guard: Some("web".to_owned()),
            user_type: Some(type_name::<U>()),
        }
    }

    /// Identifies a user authenticated by another guard.
    #[must_use]
    pub fn guard(mut self, guard: impl Into<String>) -> Self {
        self.guard = Some(guard.into());
        self
    }

    pub(super) fn signed_in(request: &Request) -> Option<Self> {
        request
            .extension::<SignedIn>()
            .map(|SignedIn(actor)| actor.clone())
    }

    /// Identifies an automated process by a nonblank name.
    #[must_use]
    pub fn process(name: impl Into<String>) -> Self {
        Self::named("process", name.into())
    }

    /// Identifies an agent by a nonblank name.
    #[must_use]
    pub fn agent(name: impl Into<String>) -> Self {
        Self::named("agent", name.into())
    }

    fn named(kind: &'static str, name: String) -> Self {
        assert!(!name.trim().is_empty(), "an actor needs an identifier");
        Self {
            kind,
            name,
            guard: None,
            user_type: None,
        }
    }
}

impl<U: Authenticatable> From<&U> for Actor {
    fn from(user: &U) -> Self {
        Self::user(user)
    }
}

#[derive(Clone)]
struct SignedIn(Actor);

/// Remembers the panel's signed-in user for attributing its form saves.
pub(crate) fn identify(request: &mut Request, user: &impl Authenticatable) {
    if let Some(actor) = Actor::try_user(user) {
        request.extensions_mut().insert(SignedIn(actor));
    }
}

#[derive(Clone, Debug)]
pub(super) struct RecoveryEntry {
    pub id: Ulid,
    pub occurred_at: String,
    pub subject: String,
    pub reports: Arc<AtomicUsize>,
}

/// Attribution shared by writes within one operation.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Change {
    source: String,
    requested_by: Option<Actor>,
    #[serde(skip)]
    requested_by_guard: Option<String>,
    performed_by: Option<Actor>,
    group: Option<String>,
    reason: Option<String>,
    #[serde(skip)]
    pub(super) recovery: Option<RecoveryEntry>,
}

impl Change {
    /// Starts an operation without assuming a requester or actor.
    ///
    /// # Panics
    /// Panics if the source is blank.
    #[must_use]
    pub fn new(source: impl Into<String>) -> Self {
        let source = source.into();
        assert!(!source.trim().is_empty(), "a change needs a source");
        Self {
            source,
            requested_by: None,
            requested_by_guard: None,
            performed_by: None,
            group: None,
            reason: None,
            recovery: None,
        }
    }

    /// Records who requested the operation.
    #[must_use]
    pub fn requested_by(mut self, user: &impl Authenticatable) -> Self {
        self.requested_by = Some(Actor::user(user));
        self
    }

    pub(super) fn recovery(
        actor: Actor,
        requester: Option<Actor>,
        id: &str,
        entry: RecoveryEntry,
    ) -> Self {
        let mut change = Self::new("recovery").performed_by(actor).group(id);
        change.requested_by = requester;
        change.recovery = Some(entry);
        change
    }

    /// Records a non-default guard for the requester.
    #[must_use]
    pub fn requested_by_guard(mut self, guard: impl Into<String>) -> Self {
        self.requested_by_guard = Some(guard.into());
        self
    }

    /// Records who performed the write, independently of its requester.
    #[must_use]
    pub fn performed_by(mut self, actor: impl Into<Actor>) -> Self {
        self.performed_by = Some(actor.into());
        self
    }

    /// Groups related changes under an application identifier.
    #[must_use]
    pub fn group(mut self, id: impl Into<String>) -> Self {
        self.group = Some(id.into());
        self
    }

    /// Describes why the change was made.
    #[must_use]
    pub fn reason(mut self, reason: impl Into<String>) -> Self {
        self.reason = Some(reason.into());
        self
    }

    /// Attributes writes in this future, restoring any enclosing change when it finishes.
    pub async fn run<T>(mut self, callback: impl AsyncFnOnce() -> T) -> T {
        if let (Some(user), Some(guard)) = (&mut self.requested_by, self.requested_by_guard.take())
        {
            user.guard = Some(guard);
        }
        CURRENT.scope(self, callback()).await
    }

    /// Attributes a panel form save to the signed-in user, unless the application started a change.
    pub(crate) async fn panel<T>(request: &Request, callback: impl AsyncFnOnce() -> T) -> T {
        Self::from_request("panel", request, callback).await
    }

    pub(crate) async fn from_request<T>(
        source: &str,
        request: &Request,
        callback: impl AsyncFnOnce() -> T,
    ) -> T {
        if CURRENT.try_with(|_| ()).is_ok() {
            return callback().await;
        }
        let mut change = Self::new(source);
        change.performed_by = Actor::signed_in(request);
        change.run(callback).await
    }

    /// Attributes an approved run to its user and round, unless the application started a change.
    pub(crate) async fn approval<T>(
        performer: Option<Actor>,
        round: &str,
        callback: impl AsyncFnOnce() -> T,
    ) -> T {
        if CURRENT.try_with(|_| ()).is_ok() {
            return callback().await;
        }
        let mut change = Self::new("approval").group(round);
        change.performed_by = performer;
        change.run(callback).await
    }

    pub(super) fn current() -> Self {
        CURRENT
            .try_with(Clone::clone)
            .unwrap_or_else(|_| Self::new("model"))
    }
}
