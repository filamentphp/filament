//! Discussions on panel pages and saved records.

pub(crate) mod audience;
mod conversation;
pub(crate) mod directory;
mod store;

use std::collections::BTreeMap;
use std::fmt;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Access, Authenticatable};
use laravel::model::Model;
use serde_json::Value;

use self::audience::{Policy, Target, record_target};
use self::conversation::Conversation;
pub use self::store::{migrate_discussion_origins, migrate_discussions};
use crate::Context;
use crate::forms::{BoxFuture, CallbackFuture};
use crate::notifications::Notification;
use crate::schemas::{Method, TimelinePage, TimelineSource};

type Search<User> = Arc<dyn Fn(Context, User, String) -> CallbackFuture<Vec<User>> + Send + Sync>;

/// A flag or callback receiving the current context and participant.
pub trait Participation<User>: Send + Sync + 'static {
    /// Evaluates the setting for an authorized participant.
    fn evaluate(&self, context: Context, participant: User) -> BoxFuture<'static, bool>;
}

impl<User> Participation<User> for bool {
    fn evaluate(&self, _: Context, _: User) -> BoxFuture<'static, bool> {
        Box::pin(std::future::ready(Ok(*self)))
    }
}

impl<User, F, Fut> Participation<User> for F
where
    F: Fn(Context, User) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<bool>> + Send + 'static,
{
    fn evaluate(&self, context: Context, participant: User) -> BoxFuture<'static, bool> {
        Box::pin(self(context, participant))
    }
}

/// An interactive timeline source shared by authorized participants.
#[derive(Clone)]
pub struct Discussion<User> {
    record: Option<Target>,
    name: Option<String>,
    policy: Option<Policy<User>>,
    search: Option<Search<User>>,
    #[cfg(feature = "agents")]
    allow_agent_participation: Arc<dyn Participation<User>>,
    read_only: Arc<dyn Participation<User>>,
    replyable: Arc<dyn Participation<User>>,
    resolvable: Arc<dyn Participation<User>>,
}

impl<User> Discussion<User> {
    /// Shares messages across visits to the same page within a panel and tenant.
    #[must_use]
    pub fn for_page() -> Self {
        Self {
            record: None,
            name: None,
            policy: None,
            search: None,
            #[cfg(feature = "agents")]
            allow_agent_participation: Arc::new(false),
            read_only: Arc::new(false),
            replyable: Arc::new(true),
            resolvable: Arc::new(true),
        }
    }

    /// Follows the resolved model subject across pages in the same panel and tenant.
    #[must_use]
    pub fn for_record<M: Model>() -> Self {
        Self {
            record: Some(record_target::<M>),
            ..Self::for_page()
        }
    }

    /// Starts a separate discussion with this source key.
    #[must_use]
    pub fn name(mut self, name: impl Into<String>) -> Self {
        self.name = Some(name.into());
        self
    }

    /// Restores the unnamed discussion and its default source key.
    #[must_use]
    pub fn without_name(mut self) -> Self {
        self.name = None;
        self
    }

    /// Checks each participant's access, including authors and mention candidates.
    #[must_use]
    pub fn authorize_using<F, Fut, Decision>(mut self, policy: F) -> Self
    where
        F: Fn(Context, User) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Decision>> + Send + 'static,
        Decision: Into<Access>,
    {
        self.policy = Some(Arc::new(move |context, user| {
            let decision = policy(context, user);
            Box::pin(async move { decision.await.map(Into::into) })
        }));
        self
    }

    /// Finds mention candidates for the current participant and search string.
    #[must_use]
    pub fn mentionable_users_using<F, Fut>(mut self, search: F) -> Self
    where
        F: Fn(Context, User, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<User>>> + Send + 'static,
    {
        self.search = Some(Arc::new(move |context, user, term| {
            Box::pin(search(context, user, term))
        }));
        self
    }

    /// Disables a previously configured mention search.
    #[must_use]
    pub fn without_mentionable_users(mut self) -> Self {
        self.search = None;
        self
    }

    /// Lets participants ask the page's agent to reply in this discussion.
    #[cfg(feature = "agents")]
    #[must_use]
    pub fn allow_agent_participation(mut self, condition: impl Participation<User>) -> Self {
        self.allow_agent_participation = Arc::new(condition);
        self
    }

    /// Prevents posts, replies and resolution without disabling follows or read receipts.
    #[must_use]
    pub fn read_only(mut self, condition: impl Participation<User>) -> Self {
        self.read_only = Arc::new(condition);
        self
    }

    /// Whether participants can reply to earlier messages.
    #[must_use]
    pub fn replyable(mut self, condition: impl Participation<User>) -> Self {
        self.replyable = Arc::new(condition);
        self
    }

    /// Whether participants can resolve and reopen the discussion.
    #[must_use]
    pub fn resolvable(mut self, condition: impl Participation<User>) -> Self {
        self.resolvable = Arc::new(condition);
        self
    }
}

impl<User> fmt::Debug for Discussion<User> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Discussion")
            .field("name", &self.name)
            .finish_non_exhaustive()
    }
}

impl<User: Model + Authenticatable<Id = <User as Model>::Key>> TimelineSource for Discussion<User> {
    fn key(&self) -> &str {
        self.name.as_deref().unwrap_or("discussion")
    }

    fn kind(&self) -> &'static str {
        "discussion"
    }

    fn page<'a>(
        &'a self,
        context: &'a Context,
        cursor: Option<&'a str>,
        focus: Option<&'a str>,
    ) -> BoxFuture<'a, Option<TimelinePage>> {
        Box::pin(async move {
            let Some(conversation) = Conversation::open(self, context).await? else {
                return Ok(None);
            };
            conversation.page(cursor, focus).await.map(Some)
        })
    }

    fn resolve_database_notification<'a>(
        &'a self,
        context: &'a Context,
        reference: &'a Value,
    ) -> BoxFuture<'a, Option<Notification>> {
        Box::pin(async move {
            let Some(conversation) = Conversation::open(self, context).await? else {
                return Ok(None);
            };
            conversation.notification(reference).await
        })
    }

    fn discussion_destination<'a>(
        &'a self,
        context: &'a Context,
        scope: &'a str,
        title: &'a str,
        heading: BoxFuture<'a, Option<String>>,
    ) -> BoxFuture<'a, Option<(String, String)>> {
        Box::pin(async move {
            let Some(conversation) = Conversation::open(self, context).await? else {
                return Ok(None);
            };
            conversation.destination(scope, title, heading).await
        })
    }

    fn methods(&self) -> BTreeMap<String, Method> {
        [
            "searchMentions",
            "post",
            "follow",
            "resolve",
            "markRead",
            #[cfg(feature = "agents")]
            "askAgent",
        ]
        .into_iter()
        .map(|name| {
            let source = self.clone();
            let handler = move |context: Context, arguments: Value| {
                let source = source.clone();
                async move {
                    let conversation =
                        Conversation::open(&source, &context).await?.or_abort(404)?;
                    conversation.call(name, &arguments).await
                }
            };
            let method = if name == "searchMentions" {
                Method::new(handler)
            } else {
                Method::write(handler)
            };
            (name.to_owned(), method)
        })
        .collect()
    }
}
