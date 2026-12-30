//! Private conversations and shared answers from Laravel AI agents.

mod conversations;
mod prompt;
mod resource_tools;
mod source;
mod store;
mod task;
mod view;
mod worker;

use std::any::type_name;
use std::collections::{BTreeMap, HashSet};
use std::fmt;
use std::sync::Arc;

use laravel::ai;
use laravel::auth::{Access, Authenticatable};
use laravel::model::Model;
use serde::Serialize;
use serde_json::Value;

pub(crate) use self::conversations::Conversations;
use self::prompt::{Answer, EDIT, Prompt, READ, SHOW, SUGGEST};
pub use self::resource_tools::{PanelScope, ResourceTools};
pub(crate) use self::source::{DiscussionAgent, ResolveSource, Source};
pub use self::store::migrate_agent_conversations;
pub use self::task::Tasks;
pub use self::view::View;
use self::worker::{ASK, REQUEST};
use crate::Context;
use crate::collaboration::audience::{Audience, Policy, display_name, identify};
use crate::forms::CallbackFuture;
use crate::panel::auth::RequesterCheck;
use crate::props::Prop;
use crate::resources::{AttributeName, IntoRequirements};
use crate::subject::Instance;

type Check = Arc<dyn Fn(Context, String) -> CallbackFuture<Option<Member>> + Send + Sync>;
type Members = Arc<dyn Fn(Context) -> CallbackFuture<Vec<String>> + Send + Sync>;
type SendPrompt = Box<dyn Fn(Prompt) -> CallbackFuture<Answer> + Send + Sync>;
type Discuss = Box<dyn FnOnce(String) -> CallbackFuture<String> + Send + Sync>;
type Bind = Arc<dyn Fn(Context) -> CallbackFuture<(Vec<ToolChoice>, SendPrompt)> + Send + Sync>;

pub(crate) struct Member {
    name: String,
    id: String,
    requester: RequesterCheck,
    pub(crate) user: Instance,
}

/// An application or resource tool that a user can select under Access.
struct ToolChoice {
    definition: ai::ToolDefinition,
    label: Option<String>,
    changes: bool,
}

#[derive(Clone, Debug)]
pub(crate) enum Registration {
    Inherit,
    Disabled,
    Page(RegisteredAgent),
    Resource(RegisteredAgent),
}

/// A text agent registered on a panel, resource or page.
#[derive(Clone)]
pub struct Agent<A> {
    sdk: A,
    tools: Prop<ai::Tools<A>>,
    resource_tools: Prop<ResourceTools>,
    views: Prop<Vec<View>>,
    check: Option<Check>,
    members: Option<Members>,
    tasks: Prop<bool>,
    task_actions: Prop<Vec<String>>,
    task_members: Option<Members>,
}

impl<A: ai::Agent<Output = String> + Clone> Agent<A> {
    /// Uses a fresh clone for each turn, replacing the agent's own tools.
    #[must_use]
    pub fn new(agent: A) -> Self {
        Self {
            sdk: agent,
            tools: Prop::fixed(ai::Tools::new()),
            resource_tools: Prop::fixed(ResourceTools::new()),
            views: Prop::fixed(Vec::new()),
            check: None,
            members: None,
            tasks: false.into(),
            task_actions: Prop::fixed(Vec::new()),
            task_members: None,
        }
    }

    /// Offers application tools for selection on the original page.
    #[must_use]
    pub fn tools(mut self, tools: impl Into<Prop<ai::Tools<A>>>) -> Self {
        self.tools = tools.into();
        self
    }

    /// Offers tools that read, list, create or update resource records for selection on the
    /// original page, using each resource's API settings.
    #[must_use]
    pub fn resource_tools(mut self, tools: impl Into<Prop<ResourceTools>>) -> Self {
        self.resource_tools = tools.into();
        self
    }

    /// Offers views from the original page in private conversations.
    #[must_use]
    pub fn views(mut self, views: impl Into<Prop<Vec<View>>>) -> Self {
        self.views = views.into();
        self
    }

    /// Checks the current account and every proposed reader against a fresh user model.
    #[must_use]
    pub fn authorize_using<User, F, Fut, Decision>(mut self, authorize: F) -> Self
    where
        User: Model + Authenticatable<Id = <User as Model>::Key>,
        F: Fn(Context, User) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Decision>> + Send + 'static,
        Decision: Into<Access>,
    {
        let policy: Policy<User> = Arc::new(move |context, user| {
            let result = authorize(context, user);
            Box::pin(async move { result.await.map(Into::into) })
        });
        self.check = Some(Arc::new(move |context, identity| {
            let policy = Arc::clone(&policy);
            Box::pin(async move {
                let Some(audience) = Audience::resolve(&context, None, Some(&policy), None)? else {
                    return Ok(None);
                };
                Ok(audience.participant(&identity).await?.map(|user| Member {
                    name: display_name(&user),
                    id: User::META.key.get(&user).to_string(),
                    requester: RequesterCheck::model::<User>(),
                    user: Arc::new(user),
                }))
            })
        }));
        self
    }

    /// Removes the participant check. Sharing requires a check.
    #[must_use]
    pub fn without_authorize_using(mut self) -> Self {
        self.check = None;
        self
    }

    /// Offers a separate conversation whose answers are visible to these users, including the author.
    #[must_use]
    pub fn audience_using<User, F, Fut>(mut self, members: F) -> Self
    where
        User: Model + Authenticatable<Id = <User as Model>::Key>,
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<User>>> + Send + 'static,
    {
        self.members = Some(identities(members));
        self
    }

    /// Offers only private conversations.
    #[must_use]
    pub fn without_audience_using(mut self) -> Self {
        self.members = None;
        self
    }

    /// Lets the user delegate a separate task, without granting any context or actions.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn tasks(mut self, enabled: impl Into<Prop<bool>>) -> Self {
        let enabled = enabled.into();
        assert!(
            !enabled.is_expression(),
            "tasks do not support form expressions"
        );
        self.tasks = enabled;
        self
    }

    /// Offers registered retryable actions on the original record for explicit selection.
    ///
    /// # Panics
    /// Panics for a form expression. Use fixed names or a context callback.
    #[must_use]
    pub fn task_actions(mut self, actions: impl Into<Prop<Vec<String>>>) -> Self {
        let actions = actions.into();
        assert!(
            !actions.is_expression(),
            "task actions do not support form expressions"
        );
        self.task_actions = actions;
        self
    }

    /// Offers a shared task to this complete audience, including the requester.
    #[must_use]
    pub fn task_audience_using<User, F, Fut>(mut self, members: F) -> Self
    where
        User: Model + Authenticatable<Id = <User as Model>::Key>,
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Vec<User>>> + Send + 'static,
    {
        self.task_members = Some(identities(members));
        self
    }

    /// Offers only private tasks.
    #[must_use]
    pub fn without_task_audience_using(mut self) -> Self {
        self.task_members = None;
        self
    }

    pub(crate) fn register(self) -> RegisteredAgent {
        let sdk = Arc::new(self.sdk);
        let settings = Arc::new(self.tools);
        let resource_tools = Arc::new(self.resource_tools);
        let resource_settings = Arc::clone(&resource_tools);
        // Resource tools act as the requester they were built for, as a `tools()` callback may.
        let contextual_tools = settings.value().is_none()
            || resource_tools.value().is_none_or(|tools| !tools.is_empty());
        let discussion = Arc::clone(&sdk);
        RegisteredAgent {
            name: type_name::<A>(),
            resource_tools,
            views: self.views,
            check: self.check,
            members: self.members,
            tasks: self.tasks,
            task_actions: self.task_actions,
            task_members: self.task_members,
            contextual_tools,
            discuss: Arc::new(move || {
                let agent = discussion.as_ref().clone();
                // Middleware can bypass the provider or replace its response with a cached answer.
                if !agent.middleware().is_empty() {
                    return None;
                }
                Some(Box::new(move |text| Box::pin(prompt::discuss(agent, text))))
            }),
            bind: Arc::new(move |context| {
                let settings = Arc::clone(&settings);
                let resource_settings = Arc::clone(&resource_settings);
                let sdk = Arc::clone(&sdk);
                Box::pin(async move {
                    let mut tools = settings.resolve(&context).await?;
                    let mut choices: Vec<_> = tools
                        .definitions()
                        .into_iter()
                        .map(|definition| ToolChoice {
                            definition,
                            label: None,
                            changes: false,
                        })
                        .collect();
                    let resources = resource_settings.resolve(&context).await?;
                    for (slug, spec) in resources.resolve(&context).await? {
                        let (label, changes) = (spec.label.clone(), spec.operation.makes_changes());
                        let tool = resource_tools::page_tool(&context, slug, spec);
                        choices.push(ToolChoice {
                            definition: tool.definition().clone(),
                            label: Some(label),
                            changes,
                        });
                        tools.push(tool);
                    }
                    let mut seen = HashSet::new();
                    for ToolChoice { definition, .. } in &choices {
                        let name = definition.name();
                        if name.trim().is_empty()
                            || matches!(name, READ | SUGGEST | EDIT | SHOW | ASK | REQUEST)
                            || !seen.insert(name)
                        {
                            return Err(laravel::Error::msg(format!(
                                "agent tool name [{name}] is empty, reserved or already in use"
                            )));
                        }
                        if matches!(definition, ai::ToolDefinition::Provider(_)) {
                            return Err(laravel::Error::msg(
                                "agent tools must be application functions",
                            ));
                        }
                    }
                    let prompt: SendPrompt = Box::new(move |prompt| {
                        let mut selected = ai::Tools::new();
                        for tool in tools.as_slice() {
                            if prompt.allows_tool(tool.name()) {
                                selected.push(tool.clone());
                            }
                        }
                        Box::pin(prompt.run(sdk.as_ref().clone(), selected, contextual_tools))
                    });
                    Ok((choices, prompt))
                })
            }),
        }
    }
}

impl<A> fmt::Debug for Agent<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Agent")
            .field("name", &type_name::<A>())
            .finish_non_exhaustive()
    }
}

impl<A: 'static> From<ai::Tools<A>> for Prop<ai::Tools<A>> {
    fn from(tools: ai::Tools<A>) -> Self {
        Self::fixed(tools)
    }
}

impl<A: 'static, const N: usize> From<[ai::Tool<A>; N]> for Prop<ai::Tools<A>> {
    fn from(tools: [ai::Tool<A>; N]) -> Self {
        Self::fixed(tools.into_iter().fold(ai::Tools::new(), ai::Tools::with))
    }
}

#[derive(Clone)]
pub(crate) struct RegisteredAgent {
    name: &'static str,
    pub(crate) resource_tools: Arc<Prop<ResourceTools>>,
    bind: Bind,
    discuss: Arc<dyn Fn() -> Option<Discuss> + Send + Sync>,
    views: Prop<Vec<View>>,
    check: Option<Check>,
    members: Option<Members>,
    tasks: Prop<bool>,
    task_actions: Prop<Vec<String>>,
    task_members: Option<Members>,
    /// Whether a `tools()` callback builds the tools for each context.
    contextual_tools: bool,
}

impl fmt::Debug for RegisteredAgent {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Agent")
            .field("name", &self.name)
            .finish_non_exhaustive()
    }
}

fn identities<User, F, Fut>(members: F) -> Members
where
    User: Authenticatable,
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Vec<User>>> + Send + 'static,
{
    Arc::new(move |context| {
        let result = members(context);
        Box::pin(async move { result.await?.iter().map(identify).collect() })
    })
}

/// Server-selected record keys or a callback returning them. `Kind` is inferred.
pub trait Selection<Kind> {
    #[doc(hidden)]
    fn keys(self) -> Prop<Value>;
}

impl<I: IntoIterator<Item: Serialize>> Selection<()> for I {
    fn keys(self) -> Prop<Value> {
        Prop::fixed(
            serde_json::to_value(self.into_iter().collect::<Vec<_>>())
                .expect("serializable record keys"),
        )
    }
}

impl<F, Fut, I> Selection<(Fut, I)> for F
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<I>> + Send + 'static,
    I: IntoIterator<Item: Serialize>,
{
    fn keys(self) -> Prop<Value> {
        Prop::from(move |context| {
            let result = self(context);
            async move {
                Ok(serde_json::to_value(
                    result.await?.into_iter().collect::<Vec<_>>(),
                )?)
            }
        })
    }
}

#[derive(Clone, Debug)]
pub(crate) struct ContextFields<T> {
    pub(crate) defaults: Prop<T>,
    pub(crate) optional: Prop<T>,
}

impl<T: Clone + Default + Send + 'static> Default for ContextFields<T> {
    fn default() -> Self {
        Self {
            defaults: Prop::fixed(T::default()),
            optional: Prop::fixed(T::default()),
        }
    }
}

#[derive(Clone, Debug)]
struct DraftFields {
    defaults: Prop<Vec<String>>,
    optional: Prop<Vec<String>>,
    editable: Prop<Vec<String>>,
}

impl Default for DraftFields {
    fn default() -> Self {
        Self {
            defaults: Prop::fixed(Vec::new()),
            optional: Prop::fixed(Vec::new()),
            editable: Prop::fixed(Vec::new()),
        }
    }
}

/// The context a user can let the agent read or edit on a turn.
#[derive(Clone, Debug, Default)]
pub struct AgentContext {
    page: ContextFields<BTreeMap<String, Value>>,
    pub(crate) record: ContextFields<Vec<AttributeName>>,
    pub(crate) selection: Option<(Prop<Value>, Prop<Vec<AttributeName>>)>,
    drafts: BTreeMap<String, DraftFields>,
    table: Option<(String, bool)>,
}

impl AgentContext {
    /// Starts without any choices.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }

    /// Offers named values from this page.
    #[must_use]
    pub fn page(mut self, values: impl Into<Prop<BTreeMap<String, Value>>>) -> Self {
        self.page.optional = values.into();
        self
    }

    /// Preselects named page values for a new private conversation, taking precedence over `page()`.
    #[must_use]
    pub fn default_page(mut self, values: impl Into<Prop<BTreeMap<String, Value>>>) -> Self {
        self.page.defaults = values.into();
        self
    }

    /// Offers readable attributes of the resource record in the route.
    #[must_use]
    pub fn record<Kind>(mut self, attributes: impl IntoRequirements<Kind>) -> Self {
        self.record.optional = attributes.requirements();
        self
    }

    /// Preselects readable record attributes for a new private conversation.
    #[must_use]
    pub fn default_record<Kind>(mut self, attributes: impl IntoRequirements<Kind>) -> Self {
        self.record.defaults = attributes.requirements();
        self
    }

    /// Offers the readable attributes of each permitted record as a separate choice.
    #[must_use]
    pub fn selection<Keys, Fields>(
        mut self,
        keys: impl Selection<Keys>,
        attributes: impl IntoRequirements<Fields>,
    ) -> Self {
        self.selection = Some((keys.keys(), attributes.requirements()));
        self
    }

    /// Offers individual unsaved fields from this form.
    #[must_use]
    pub fn draft(mut self, form: impl Into<String>, fields: impl Into<Prop<Vec<String>>>) -> Self {
        self.drafts.entry(form.into()).or_default().optional = fields.into();
        self
    }

    /// Offers unsaved fields and allows edits to selected text fields without saving the form.
    #[must_use]
    pub fn editable_draft(
        mut self,
        form: impl Into<String>,
        fields: impl Into<Prop<Vec<String>>>,
    ) -> Self {
        self.drafts.entry(form.into()).or_default().editable = fields.into();
        self
    }

    /// Preselects unsaved fields from this form for a new private conversation.
    #[must_use]
    pub fn default_draft(
        mut self,
        form: impl Into<String>,
        fields: impl Into<Prop<Vec<String>>>,
    ) -> Self {
        self.drafts.entry(form.into()).or_default().defaults = fields.into();
        self
    }

    /// Offers reads of applied filters and sorting, and suggestions for supported controls.
    #[must_use]
    pub fn table(mut self, key: impl Into<String>) -> Self {
        self.table = Some((key.into(), false));
        self
    }

    /// Preselects this table for reads and suggestions in a new private conversation.
    #[must_use]
    pub fn default_table(mut self, key: impl Into<String>) -> Self {
        self.table = Some((key.into(), true));
        self
    }

    /// Removes the table choice.
    #[must_use]
    pub fn without_table(mut self) -> Self {
        self.table = None;
        self
    }
}
